<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Models\CashClose;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\PaymentGatewayManager;
use App\Support\Audit;
use App\Support\DocumentNumber;
use App\Support\LocalDay;
use App\Support\Money;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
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
        $payment = $this->record($invoice, $amount, $method, $meta);
        $this->notifyReceived([$payment]);

        return $payment;
    }

    /**
     * One collection, with one message to the customer. $upi is the UPI part of $amount when they paid part in cash and
     * part by UPI (a receipt for each); 0 means it was all paid by $method. What is left after $invoice is paid goes on
     * $others, the job's other unpaid bills, in order.
     *
     * @param  iterable<Invoice>  $others
     * @return list<Payment>
     */
    public function recordWithUpi(Invoice $invoice, int $amount, string $method, int $upi, ?string $upiReference, array $meta = [], iterable $others = []): array
    {
        if ($upi && ($method !== PaymentMethod::Cash->value || $upi >= $amount)) {
            throw ValidationException::withMessages(['upi_amount' => 'The UPI part must be less than the amount, with the rest in cash.']);
        }

        $payments = DB::transaction(function () use ($invoice, $amount, $method, $upi, $upiReference, $meta, $others) {
            // The whole amount first, so it is all recorded or none of it.
            $bills = collect([$invoice, ...$others])->map(fn (Invoice $i) => Invoice::whereKey($i->id)->lockForUpdate()->firstOrFail());
            $this->assertWithinBalance($invoice, $amount, (int) $bills->sum('balance_amount'));

            $first = $amount - $upi;
            $payments = [];
            foreach ($bills as $bill) {
                $part = min($first, $bill->balance_amount);
                $upiPart = min($upi, $bill->balance_amount - $part);
                if ($part > 0) {
                    $payments[] = $this->record($bill, $part, $method, $meta);
                }
                if ($upiPart > 0) {
                    $payments[] = $this->record($bill, $upiPart, PaymentMethod::Upi->value, ['reference_no' => $upiReference] + $meta);
                }
                $first -= $part;
                $upi -= $upiPart;
            }

            return $payments;
        });
        $this->notifyReceived($payments);

        return $payments;
    }

    private function record(Invoice $invoice, int $amount, string $method, array $meta): Payment
    {
        if (! in_array($method, PaymentMethod::offline(), true)) {
            throw ValidationException::withMessages(['method' => 'Invalid offline payment method.']);
        }
        $this->assertReference($method, $meta['reference_no'] ?? null);

        return DB::transaction(function () use ($invoice, $amount, $method, $meta) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $this->assertWithinBalance($invoice, $amount, $invoice->balance_amount);

            $tenant = Tenant::cached($invoice->tenant_id);
            $payment = Payment::create([
                'invoice_id' => $invoice->id,
                'job_visit_id' => $meta['job_visit_id'] ?? null,
                'amount' => $amount,
                'method' => $method,
                'receipt_number' => DocumentNumber::next($tenant, 'receipt'),
                'reference_no' => $meta['reference_no'] ?? null,
                'status' => 'success',
                // Given but empty: nobody's in particular, taken at the office counter.
                'collected_by' => array_key_exists('collected_by', $meta) ? $meta['collected_by'] : auth()->id(),
                'entered_by' => auth()->id(),
                'remarks' => $meta['remarks'] ?? null,
                'paid_at' => $meta['paid_at'] ?? now(),
            ]);
            $invoice->refreshPaymentTotals();

            return $payment;
        });
    }

    /**
     * When the money was received: a day picked on the form (at the current time of day), or a local date and time.
     *
     * @throws ValidationException when it is in the future
     */
    public function receivedAt(?string $value, string $tz, string $field = 'paid_at'): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        if (! $value) {
            return $now;
        }
        $at = CarbonImmutable::parse($value, $tz);
        $dayOnly = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
        if ($dayOnly ? $value > $now->timezone($tz)->toDateString() : $at->isFuture()) {
            throw ValidationException::withMessages([$field => 'The day the money was received can’t be in the future.']);
        }

        return $dayOnly ? LocalDay::at($value, $now, $tz) : $at->utc();
    }

    /**
     * Refuse to put money on a day that is already counted: a closed office day, or a past day the technician has
     * handed over. Money a technician takes today is always fine: it goes into their next handover.
     *
     * @throws ValidationException
     */
    public function assertDayOpen(?User $collector, CarbonImmutable $at, string $tz, string $field = 'paid_at'): void
    {
        $day = $at->timezone($tz)->toDateString();
        $past = $day < CarbonImmutable::now($tz)->toDateString();
        $technician = $collector?->isTechnician() ? $collector : null;

        if (! $technician || $past) {
            app(OfficeDayCloseService::class)->assertOpen($day, $field);
        }
        if ($technician && $past && CashClose::where('technician_id', $technician->id)->whereDate('close_date', '>=', $day)->exists()) {
            throw ValidationException::withMessages([$field => "{$technician->name} has already handed over the cash for ".$at->timezone($tz)->format('j M Y')
                .'. Choose a day after their last handover, or revert that handover first.']);
        }
    }

    /**
     * Correct a receipt typed wrong: the day, who collected, how it was paid, or one receipt that was really part one
     * way and part another. The amount received stays the same, so the invoice's balance does too.
     *
     * @param  array{paid_on: string, collected_by: ?int, method: string, reference_no?: ?string, split_amount?: ?int, split_method?: ?string, split_reference?: ?string, reason: string}  $data
     */
    public function correct(Payment $payment, array $data): Payment
    {
        return DB::transaction(function () use ($payment, $data) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status !== 'success' || ! in_array($payment->method, PaymentMethod::offline(), true)) {
                throw ValidationException::withMessages(['payment' => 'Online payments can’t be changed here.']);
            }
            if ($payment->cash_close_id) {
                throw ValidationException::withMessages(['payment' => 'This receipt is part of a technician’s cash handover. Revert the handover first, then correct it.']);
            }

            $tenant = Tenant::cached($payment->tenant_id);
            $tz = $tenant->timezone;
            $was = CarbonImmutable::instance($payment->paid_at);
            $wasDay = $was->timezone($tz)->toDateString();
            // As in assertDayOpen(): the office's count of today leaves out what technicians still hold.
            if (! $payment->collector?->isTechnician() || $wasDay < CarbonImmutable::now($tz)->toDateString()) {
                app(OfficeDayCloseService::class)->assertOpen($wasDay, 'paid_on');
            }

            $collector = empty($data['collected_by']) ? null : User::findOrFail($data['collected_by']);
            $this->receivedAt($data['paid_on'], $tz, 'paid_on');
            $at = $data['paid_on'] === $wasDay ? $was : LocalDay::at($data['paid_on'], $was, $tz);
            if ($data['paid_on'] !== $wasDay || $collector?->id !== $payment->collected_by) {
                $this->assertDayOpen($collector, $at, $tz, 'paid_on');
            }

            $split = (int) ($data['split_amount'] ?? 0);
            $this->assertReference($data['method'], $data['reference_no'] ?? null);
            if ($split) {
                if ($split >= $payment->amount || $data['split_method'] === $data['method']) {
                    throw ValidationException::withMessages(['split_amount' => 'The second part must be less than the receipt and paid a different way.']);
                }
                $this->assertReference($data['split_method'], $data['split_reference'] ?? null, 'split_reference');
            }

            $figures = fn (Payment $p) => ['amount' => $p->amount, 'method' => $p->method, 'reference_no' => $p->reference_no, 'collected_by' => $p->collected_by, 'paid_at' => $p->paid_at->toIso8601String()];
            $before = $figures($payment);
            $payment->update([
                'amount' => $payment->amount - $split,
                'method' => $data['method'],
                'reference_no' => $data['reference_no'] ?? null,
                'collected_by' => $collector?->id,
                'paid_at' => $at,
            ]);
            $second = $split ? Payment::create([
                'invoice_id' => $payment->invoice_id,
                'job_visit_id' => $payment->job_visit_id,
                'amount' => $split,
                'method' => $data['split_method'],
                'receipt_number' => DocumentNumber::next($tenant, 'receipt'),
                'reference_no' => $data['split_reference'] ?? null,
                'status' => 'success',
                'collected_by' => $collector?->id,
                'entered_by' => auth()->id(),
                'remarks' => $payment->remarks,
                'paid_at' => $at,
            ]) : null;
            Audit::log('payment.corrected', $payment, ['reason' => $data['reason'], 'before' => $before, 'after' => $figures($payment)]
                + ($second ? ['split' => ['receipt_number' => $second->receipt_number] + $figures($second)] : []));

            return $payment;
        });
    }

    /** UPI reference is optional: the customer's app shows it, but technicians can't always note it down. */
    private function assertReference(string $method, ?string $reference, string $field = 'reference_no'): void
    {
        $label = ['cheque' => 'Cheque number', 'bank_transfer' => 'Bank reference / UTR'][$method] ?? null;
        if ($label && ! $reference) {
            throw ValidationException::withMessages([$field => "$label is required."]);
        }
    }

    private function assertWithinBalance(Invoice $invoice, int $amount, int $balance): void
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }
        if ($amount > $balance) {
            throw ValidationException::withMessages([
                'amount' => 'Amount exceeds the balance due ('.Money::format($balance, $this->currency($invoice)).').',
            ]);
        }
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
            $this->notifyReceived([$payment]);
        }

        return $payment;
    }

    /**
     * One message for one collection: the total, and how much was paid each way when it was more than one.
     *
     * @param  non-empty-list<Payment>  $payments
     */
    private function notifyReceived(array $payments): void
    {
        $payments = collect($payments);
        $invoices = Invoice::findMany($payments->pluck('invoice_id')->unique());
        $money = fn (Collection $paid) => Money::format((int) $paid->sum('amount'), $this->currency($invoices->first()));
        $ways = $payments->groupBy('method')->map(fn (Collection $paid, string $method) => $money($paid).' '.($method === PaymentMethod::Upi->value ? 'UPI' : str_replace('_', ' ', $method)));
        $this->notifications->notifyInvoiceCustomer($invoices->first(), 'payment_received', [
            'amount' => $money($payments).($ways->count() > 1 ? " ({$ways->implode(' + ')})" : ''),
            'invoice_number' => $invoices->implode('invoice_number', ', '),
            'receipt_number' => $payments->implode('receipt_number', ', '),
        ]);
    }

    private function currency(Invoice $invoice): string
    {
        return Tenant::whereKey($invoice->tenant_id)->value('currency') ?? 'INR';
    }
}
