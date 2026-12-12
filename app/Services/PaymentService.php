<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Models\CashClose;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\PaymentGatewayManager;
use App\Support\Money;
use App\Support\DocumentNumber;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payment recording. Offline collection by the service agent (cash / UPI / cheque /
 * bank transfer) is the primary flow; online gateway payment is optional.
 */
class PaymentService
{
    public function __construct(
        private PaymentGatewayManager $gateways,
        private NotificationService $notifications,
    ) {}

    public function recordOffline(Invoice $invoice, int $amount, string $method, array $meta = []): Payment
    {
        if (! in_array($method, PaymentMethod::offline(), true)) {
            throw ValidationException::withMessages(['method' => 'Invalid offline payment method.']);
        }
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }
        // UPI reference is optional: the customer's app shows it, but technicians can't always note it down.
        if (in_array($method, ['cheque', 'bank_transfer'], true) && empty($meta['reference_no'])) {
            $label = ['cheque' => 'Cheque number', 'bank_transfer' => 'Bank reference / UTR'][$method];
            throw ValidationException::withMessages(['reference_no' => "$label is required."]);
        }

        $payment = DB::transaction(function () use ($invoice, $amount, $method, $meta) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($amount > $invoice->balance_amount) {
                throw ValidationException::withMessages([
                    'amount' => 'Amount exceeds the balance due ('.Money::format($invoice->balance_amount, $this->currency($invoice)).').',
                ]);
            }

            $tenant = Tenant::cached($invoice->tenant_id);
            $payment = Payment::create([
                'invoice_id' => $invoice->id,
                'job_visit_id' => $meta['job_visit_id'] ?? null,
                'amount' => $amount,
                'method' => $method,
                'receipt_number' => DocumentNumber::next($tenant, 'receipt'),
                'reference_no' => $meta['reference_no'] ?? null,
                'status' => 'success',
                'collected_by' => $meta['collected_by'] ?? auth()->id(),
                'remarks' => $meta['remarks'] ?? null,
                'paid_at' => $meta['paid_at'] ?? now(),
            ]);
            $invoice->refreshPaymentTotals();

            return $payment;
        });

        // A split payment (part cash, part UPI) sends the customer one message for both parts: see notifyReceived().
        if ($meta['notify'] ?? true) {
            $this->notifyReceived($invoice->fresh(), [$payment]);
        }

        return $payment;
    }

    /**
     * Accounts correct a receipt that was recorded wrongly: the method (cash taken as UPI), the amount, who collected
     * it, its date or reference. The receipt keeps its number; the change and the reason are on it and in the audit log.
     * A receipt already taken into a technician's cash close can't change until that close is reverted.
     *
     * @param  array{amount?: int, method?: string, collected_by?: int|null, paid_on?: string, reference_no?: string|null, reason: string}  $data
     */
    public function correct(Payment $payment, array $data, User $by): Payment
    {
        $tenant = Tenant::cached($payment->tenant_id);
        $tz = $tenant->timezone;

        $payment = DB::transaction(function () use ($payment, $data, $by, $tz) {
            $invoice = Invoice::whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== 'success' || ! in_array($payment->method, PaymentMethod::offline(), true)) {
                throw ValidationException::withMessages(['payment' => 'Only a cash, UPI, cheque or bank transfer receipt can be corrected.']);
            }
            if ($payment->cash_close_id) {
                $close = CashClose::with('technician:id,name')->find($payment->cash_close_id);
                $whose = $close ? "{$close->technician?->name}'s cash close of ".CarbonImmutable::parse($close->close_date)->format('j M') : 'a cash close';
                throw ValidationException::withMessages(['payment' => "This receipt is in {$whose}. Revert that close first, then correct the receipt."]);
            }

            $method = $data['method'] ?? $payment->method;
            $amount = (int) ($data['amount'] ?? $payment->amount);
            $collector = array_key_exists('collected_by', $data) ? $data['collected_by'] : $payment->collected_by;
            $reference = array_key_exists('reference_no', $data) ? ($data['reference_no'] ?: null) : $payment->reference_no;
            if ($method === 'cash') {
                $reference = null; // a cash receipt has no reference
            }

            $oldLocal = $payment->paid_at->timezone($tz);
            $paidAt = $payment->paid_at;
            if (! empty($data['paid_on']) && $data['paid_on'] !== $oldLocal->toDateString()) {
                // Same time of day on the new date, never in the future.
                $moved = CarbonImmutable::parse($data['paid_on'].' '.$oldLocal->format('H:i:s'), $tz);
                $paidAt = $moved->isFuture() ? CarbonImmutable::now() : $moved->utc();
            }
            $newLocalDate = CarbonImmutable::parse($paidAt)->timezone($tz)->toDateString();

            $changes = array_filter([
                'amount' => $amount !== $payment->amount,
                'method' => $method !== $payment->method,
                'collected_by' => (int) $collector !== (int) $payment->collected_by,
                'paid_at' => $newLocalDate !== $oldLocal->toDateString(),
                'reference_no' => $reference !== $payment->reference_no,
            ]);
            if (! $changes) {
                throw ValidationException::withMessages(['payment' => 'Nothing changed. Change the method, amount, collector, date or reference.']);
            }

            if (in_array($method, ['cheque', 'bank_transfer'], true) && blank($reference)) {
                $label = ['cheque' => 'Cheque number', 'bank_transfer' => 'Bank reference / UTR'][$method];
                throw ValidationException::withMessages(['reference_no' => "$label is required."]);
            }
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
            }
            $others = (int) $invoice->payments()->where('status', 'success')->whereKeyNot($payment->id)->sum('amount');
            if ($others + $amount > $invoice->total_amount) {
                throw ValidationException::withMessages([
                    'amount' => 'The bill would be paid more than its total. At most '.Money::format(max(0, $invoice->total_amount - $others), $this->currency($invoice)).' can be on this receipt.',
                ]);
            }

            // Money moved on these days: neither may be a closed office day.
            if (array_diff(array_keys($changes), ['reference_no'])) {
                $days = app(OfficeDayCloseService::class);
                $days->assertOpen($oldLocal->toDateString(), 'paid_on');
                $days->assertOpen($newLocalDate, 'paid_on');
            }

            // A technician's receipt joins their next cash close. Dated on a day they already closed, it would be
            // left out of every close (and block the strict "close the earlier date first" rule).
            if (isset($changes['collected_by']) || isset($changes['paid_at'])) {
                $technician = $collector ? User::find($collector) : null;
                if ($technician?->isTechnician()) {
                    $closedThrough = CashClose::where('technician_id', $technician->id)->max('close_date');
                    if ($closedThrough && $newLocalDate <= substr((string) $closedThrough, 0, 10)) {
                        $through = CarbonImmutable::parse($closedThrough)->format('j M');
                        $todayClosed = substr((string) $closedThrough, 0, 10) >= CarbonImmutable::now($tz)->toDateString();
                        throw ValidationException::withMessages(['paid_on' => $todayClosed
                            ? "{$technician->name}'s cash is closed up to {$through}. Revert that close first, then correct the receipt so it goes into the close again."
                            : "{$technician->name}'s cash is closed up to {$through}. Pick a later date: the receipt then goes into their next cash close."]);
                    }
                }
            }

            $payment->fill([
                'amount' => $amount,
                'method' => $method,
                'collected_by' => $collector,
                'paid_at' => $paidAt,
                'reference_no' => $reference,
                'corrected_at' => now(),
                'corrected_by' => $by->id,
                'correction_note' => mb_substr(trim($data['reason']), 0, 500),
            ])->save();
            $invoice->refreshPaymentTotals();

            return $payment;
        });

        return $payment->fresh(['collector:id,name', 'corrector:id,name']);
    }

    /** Start a hosted-checkout payment for the invoice balance (FR-10.4). */
    public function createGatewayOrder(Invoice $invoice): array
    {
        $tenant = Tenant::cached($invoice->tenant_id);
        if (! $tenant->onlinePaymentsEnabled()) {
            throw ValidationException::withMessages(['invoice' => 'Online payment is not enabled for this company. Please pay the service agent or at the office.']);
        }
        if ($invoice->balance_amount <= 0) {
            throw ValidationException::withMessages(['invoice' => 'This invoice is already paid.']);
        }
        $gateway = $this->gateways->forTenant($tenant);
        if (! $gateway) {
            throw ValidationException::withMessages(['invoice' => 'Online payment is temporarily unavailable.']);
        }

        $order = $gateway->createOrder($invoice, $invoice->balance_amount, $tenant->currency);
        Payment::create([
            'invoice_id' => $invoice->id,
            'amount' => $invoice->balance_amount,
            'method' => PaymentMethod::Online->value,
            'gateway' => $gateway->name(),
            'gateway_order_id' => $order['order_id'],
            'status' => 'pending',
        ]);

        return $order + ['invoice_number' => $invoice->invoice_number, 'company' => $tenant->name];
    }

    /** Browser callback after checkout – signature must verify before we trust it. */
    public function confirmCheckout(Invoice $invoice, array $payload): Payment
    {
        $tenant = Tenant::cached($invoice->tenant_id);
        $gateway = $this->gateways->forTenant($tenant);
        if (! $gateway || ! $gateway->verifyCheckout($payload)) {
            throw ValidationException::withMessages(['payment' => 'Payment verification failed.']);
        }
        $payment = Payment::where('invoice_id', $invoice->id)
            ->where('gateway_order_id', $payload['razorpay_order_id'] ?? '')
            ->firstOrFail();

        return $this->markGatewayPayment($payment, 'success', $payload['razorpay_payment_id'] ?? null);
    }

    /** Server-to-server webhook; idempotent. */
    public function handleWebhook(string $driver, ?Tenant $tenant, string $rawBody, ?string $signature): bool
    {
        $gateway = $tenant ? $this->gateways->forTenant($tenant) : $this->gateways->forTenant(new Tenant);
        if (! $gateway || $gateway->name() !== $driver || ! $gateway->verifyWebhook($rawBody, $signature)) {
            return false;
        }
        $event = $gateway->parseWebhook(json_decode($rawBody, true) ?: []);
        if (! $event || ! $event['order_id']) {
            return true; // valid but irrelevant event
        }

        $context = app(TenantContext::class);
        $payment = $context->withoutScope(fn () => Payment::where('gateway_order_id', $event['order_id'])->first());
        if (! $payment || ($tenant && $payment->tenant_id !== $tenant->id)) {
            return true;
        }

        $context->runAs($payment->tenant_id, fn () => $this->markGatewayPayment($payment, $event['status'], $event['txn_id']));

        return true;
    }

    private function markGatewayPayment(Payment $payment, string $status, ?string $txnId): Payment
    {
        $changed = DB::transaction(function () use ($payment, $status, $txnId) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status === 'success') {
                return false; // already processed
            }
            $tenant = Tenant::cached($payment->tenant_id);
            $payment->update([
                'status' => $status,
                'gateway_txn_id' => $txnId,
                'paid_at' => $status === 'success' ? now() : null,
                'receipt_number' => $status === 'success'
                    ? DocumentNumber::next($tenant, 'receipt')
                    : null,
            ]);
            Invoice::findOrFail($payment->invoice_id)->refreshPaymentTotals();

            return $status === 'success';
        });

        $payment->refresh();
        if ($changed) {
            $this->notifyReceived(Invoice::findOrFail($payment->invoice_id), [$payment]);
        }

        return $payment;
    }

    /**
     * One "payment received" message for one or more receipts taken together (a split payment).
     *
     * @param  list<Payment>  $payments
     */
    public function notifyReceived(Invoice $invoice, array $payments): void
    {
        $this->notifications->notifyInvoiceCustomer($invoice, 'payment_received', [
            'amount' => Money::format((int) collect($payments)->sum('amount'), $this->currency($invoice)),
            'invoice_number' => $invoice->invoice_number,
            'receipt_number' => collect($payments)->pluck('receipt_number')->filter()->implode(', '),
        ]);
    }

    private function currency(Invoice $invoice): string
    {
        return Tenant::whereKey($invoice->tenant_id)->value('currency') ?? 'INR';
    }
}
