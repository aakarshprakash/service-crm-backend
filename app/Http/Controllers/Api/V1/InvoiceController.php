<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\NotificationService;
use App\Services\PaymentService;
use App\Support\Money;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class InvoiceController extends Controller
{
    /** Paid part in cash, part by UPI: how much of the amount was UPI. */
    private const UPI_PART = ['upi_amount' => ['nullable', 'integer', 'min:0'], 'upi_reference' => ['nullable', 'string', 'max:100']];

    public function __construct(
        private InvoiceService $invoices,
        private PaymentService $payments,
    ) {}

    /** FR-10.6 invoice list with filters and totals. */
    public function index(Request $request): JsonResponse
    {
        $tz = app(TenantContext::class)->tenant()->timezone;
        $query = $this->scoped($request)
            ->with(['customer:id,name,phone', 'job:id,crm_call_id,assigned_technician_id', 'job.technician:id,name', 'branch:id,name'])
            ->when($request->filled('payment_status'), fn ($q) => $q->whereIn('payment_status', explode(',', $request->string('payment_status'))))
            ->when($request->boolean('credit'), fn ($q) => $q->where('is_credit', true))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->string('source')))
            ->gstStyle($request->input('gst'))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('technician_id'), fn ($q) => $q->whereHas('job', fn ($j) => $j->where('assigned_technician_id', $request->integer('technician_id'))))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->integer('customer_id')))
            // Dates are the company's local days.
            ->when($request->filled('from'), fn ($q) => $q->where('generated_at', '>=', CarbonImmutable::parse($request->input('from'), $tz)->startOfDay()->utc()))
            ->when($request->filled('to'), fn ($q) => $q->where('generated_at', '<=', CarbonImmutable::parse($request->input('to'), $tz)->endOfDay()->utc()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = $this->like($request->string('search'));
                $q->where(fn ($w) => $w->where('invoice_number', 'like', $like)
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)->orWhere('phone', 'like', $like))
                    ->orWhereHas('job', fn ($j) => $j->where('crm_call_id', 'like', $like)));
            });

        $totals = (clone $query)->toBase()->reorder()
            ->selectRaw('COALESCE(SUM(total_amount),0) as total, COALESCE(SUM(paid_amount),0) as paid, COALESCE(SUM(balance_amount),0) as balance')
            ->first();

        return $this->paginated($query->latest('id')->paginate($this->perPage($request)), null, [
            'totals' => ['total' => (int) $totals->total, 'paid' => (int) $totals->paid, 'balance' => (int) $totals->balance],
        ]);
    }

    public function changeBillType(Request $request, int $id, InvoiceService $invoices): JsonResponse
    {
        $data = $request->validate(['is_gst' => ['required', 'boolean'], 'prices_include_gst' => ['sometimes', 'nullable', 'boolean']]);
        $invoice = Invoice::findOrFail($id);
        $wasGst = (bool) $invoice->is_gst;
        $invoice = $invoices->changeBillType($invoice, $data['is_gst'], $data['prices_include_gst'] ?? null);
        $style = $invoice->prices_include_gst === false ? 'GST added on top' : 'GST included in the prices';

        return $this->ok($invoice, match (true) {
            ! $data['is_gst'] => 'Changed to a non-GST bill.',
            $wasGst => "Now {$style}.",
            default => "Changed to a GST bill ({$style}).",
        });
    }

    /** What the bill would total as non-GST, GST inclusive and GST exclusive, before switching. */
    public function billTypeOptions(int $id, InvoiceService $invoices): JsonResponse
    {
        return $this->ok($invoices->billTypeOptions(Invoice::findOrFail($id)));
    }

    /** Whether bills can be edited (Settings → Preferences → Edit invoices). */
    public function editing(): JsonResponse
    {
        return $this->ok($this->invoices->editStatus());
    }

    /** Switching invoice editing on or off needs the admin's own password: edited bills change the accounts. */
    public function setEditing(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'password' => ['required', 'string', 'current_password'],
        ], ['password.current_password' => 'That is not your password.']);
        $this->invoices->setEditing(app(\App\Support\TenantContext::class)->tenant(), (bool) $data['enabled'], $request->user());

        return $this->ok($this->invoices->editStatus(), $data['enabled'] ? 'Editing invoices is on.' : 'Editing invoices is off.');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $invoice = $this->scoped($request)->with([
            'customer', 'branch:id,name', 'payments.collector:id,name', 'payments.enterer:id,name', 'creator:id,name', 'items.item:id,code,name,unit_of_measure,unit_price,gst_rate,hsn_code',
            'job:id,crm_call_id,status,customer_product_id,assigned_technician_id', 'job.technician:id,name',
            // A bill made from visits: only the visits on it. The office's own bill has lines instead; its visits say who went and when.
            'job.visits' => fn ($q) => $q->where('status', '!=', 'in_progress')
                ->unless(InvoiceItem::where('invoice_id', $id)->exists(), fn ($q) => $q->where('invoice_id', $id)),
            'job.visits.actionTaken:id,name', 'job.visits.technician:id,name', 'job.visits.inventoryUsage.item:id,code,name,unit_of_measure,hsn_code', 'job.visits.charges',
        ])->findOrFail($id);

        $data = $invoice->toArray();
        $data['upi'] = $this->invoices->upi($invoice);
        if ($request->user()->can('payments.record')) {
            $data['pay_link'] = $this->invoices->payLink($invoice);
        }

        return $this->ok($data);
    }

    /** The message that goes with the invoice on WhatsApp, and a link to the PDF for phones that can't attach it. */
    public function share(Request $request, int $id): JsonResponse
    {
        return $this->ok($this->invoices->shareMessage($this->scoped($request)->findOrFail($id)));
    }

    public function pdf(Request $request, int $id): Response
    {
        $invoice = $this->scoped($request)->findOrFail($id);

        return $this->invoices->pdf($invoice)->download($invoice->invoice_number.'.pdf');
    }

    /** Every bill of a job in one PDF: a summary page, then the invoices. */
    public function jobPdf(Request $request, int $id): Response
    {
        $invoices = $this->jobInvoices($request, $id);

        return $this->invoices->combinedPdf($invoices)->download(InvoiceService::combinedFilename($invoices->first()));
    }

    /** The WhatsApp message for all the bills of a job together. */
    public function jobShare(Request $request, int $id): JsonResponse
    {
        $invoices = $this->jobInvoices($request, $id);

        return $this->ok($this->invoices->shareMessage($invoices->last(), $invoices->count() > 1 ? $invoices : null));
    }

    private function jobInvoices(Request $request, int $jobId): Collection
    {
        $invoices = InvoiceService::issued($this->scoped($request)->where('job_id', $jobId)->get());
        abort_if($invoices->isEmpty(), 404, 'This job has no invoices yet.');

        return $invoices;
    }

    /**
     * Office / accountant records an offline payment (cash, UPI, cheque, bank transfer)
     * against an invoice – e.g. a credit customer settling later.
     */
    public function recordPayment(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'method' => ['required', Rule::in(['cash', 'upi', 'cheque', 'bank_transfer'])],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'paid_at' => ['nullable', 'date'], // the day received (Y-m-d), or a local date and time
            // The technician who took the money; empty: paid at the office.
            'collected_by' => ['nullable', 'integer', $this->technicianRule()],
            'remarks' => ['nullable', 'string', 'max:500'],
        ] + self::UPI_PART);
        $invoice = Invoice::findOrFail($id);
        $tz = app(TenantContext::class)->tenant()->timezone;
        $collector = empty($data['collected_by']) ? null : User::findOrFail($data['collected_by']);
        $at = $this->payments->receivedAt($data['paid_at'] ?? null, $tz);
        $this->payments->assertDayOpen($collector, $at, $tz);

        return $this->recorded($this->payments->recordWithUpi($invoice, $data['amount'], $data['method'], (int) ($data['upi_amount'] ?? 0), $data['upi_reference'] ?? null, [
            'reference_no' => $data['reference_no'] ?? null, 'remarks' => $data['remarks'] ?? null,
            'collected_by' => $collector?->id, 'paid_at' => $at,
        ]));
    }

    /** Correct a receipt typed wrong: its day, who collected it, how it was paid, or split it in two. */
    public function correctPayment(Request $request, int $id): JsonResponse
    {
        $methods = Rule::in(['cash', 'upi', 'cheque', 'bank_transfer']);
        $data = $request->validate([
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'collected_by' => ['present', 'nullable', 'integer', $this->technicianRule(Payment::findOrFail($id)->collected_by)],
            'method' => ['required', $methods],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'split_amount' => ['nullable', 'integer', 'min:1'],
            'split_method' => ['required_with:split_amount', 'nullable', $methods],
            'split_reference' => ['nullable', 'string', 'max:100'],
            'reason' => ['required', 'string', 'min:5', 'max:300'],
        ], ['reason.required' => 'Write why this receipt is being changed.', 'reason.min' => 'Write a little more about why this is being changed.']);
        $payment = $this->payments->correct(Payment::findOrFail($id), $data);

        return $this->ok($payment, "Receipt {$payment->receipt_number} corrected.");
    }

    /** @param  ?int  $keep  whoever the receipt is already under, office staff too, may stay */
    private function technicianRule(?int $keep = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($keep) {
            if ((int) $value !== $keep && ! User::inTenant(app(TenantContext::class)->id())->find($value)?->isTechnician()) {
                $fail('Choose a technician, or the office.');
            }
        };
    }

    /** @param  list<Payment>  $payments */
    private function recorded(array $payments): JsonResponse
    {
        $numbers = implode(' and ', array_column($payments, 'receipt_number'));

        return $this->created($payments[0], 'Payment recorded. '.(count($payments) > 1 ? 'Receipts' : 'Receipt')." {$numbers}.");
    }

    /** Technician collects a pending balance later (e.g. revisit) against their own job's invoice. */
    public function collect(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'method' => ['required', Rule::in(['cash', 'upi', 'cheque', 'bank_transfer'])],
            'reference_no' => ['nullable', 'string', 'max:100'],
        ] + self::UPI_PART);
        $invoice = $this->scoped($request)->findOrFail($id);

        return $this->recorded($this->payments->recordWithUpi($invoice, $data['amount'], $data['method'], (int) ($data['upi_amount'] ?? 0), $data['upi_reference'] ?? null, [
            'reference_no' => $data['reference_no'] ?? null, 'collected_by' => $request->user()->id, 'remarks' => 'Collected by service agent',
        ]));
    }

    /** Send the payment link / balance reminder by SMS / WhatsApp. */
    public function sendReminder(int $id, NotificationService $notifications): JsonResponse
    {
        $invoice = Invoice::with('job')->findOrFail($id);
        abort_if($invoice->balance_amount <= 0, 422, 'This invoice is fully paid.');
        $tenant = app(TenantContext::class)->tenant();
        $notifications->notifyInvoiceCustomer($invoice, 'payment_link', [
            'invoice_number' => $invoice->invoice_number,
            'balance' => Money::format($invoice->balance_amount, $tenant->currency),
            'pay_link' => $tenant->onlinePaymentsEnabled() ? $this->invoices->payLink($invoice) : 'Please pay our service agent or visit our office.',
        ]);

        return $this->ok(null, 'Reminder queued.');
    }

    public function payments(Request $request): JsonResponse
    {
        $tz = app(TenantContext::class)->tenant()->timezone;
        $query = Payment::query()
            ->when($request->filled('method'), fn ($q) => $q->where('method', $request->string('method')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('collected_by'), fn ($q) => $q->where('collected_by', $request->integer('collected_by')))
            // One customer's payments, for their dues page.
            ->when($request->filled('customer_id'), fn ($q) => $q->whereHas('invoice', fn ($i) => $i->where('customer_id', $request->integer('customer_id'))))
            // Dates are the company's local days.
            ->when($request->filled('from'), fn ($q) => $q->where('paid_at', '>=', CarbonImmutable::parse($request->input('from'), $tz)->startOfDay()->utc()))
            ->when($request->filled('to'), fn ($q) => $q->where('paid_at', '<=', CarbonImmutable::parse($request->input('to'), $tz)->endOfDay()->utc()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = $this->like($request->string('search'));
                $q->where(fn ($w) => $w->where('receipt_number', 'like', $like)->orWhere('reference_no', 'like', $like)
                    ->orWhereHas('invoice', fn ($i) => $i->where('invoice_number', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like))));
            });
        $byMethod = (clone $query)->where('status', 'success')->selectRaw('method, SUM(amount) as t')->groupBy('method')->pluck('t', 'method')->map(fn ($v) => (int) $v);
        $rows = $query->with(['invoice:id,invoice_number,customer_id', 'invoice.customer:id,name', 'collector:id,name', 'enterer:id,name'])
            ->latest('paid_at')->latest('id')->paginate($this->perPage($request));

        return $this->paginated($rows, null, ['total_amount' => (int) $byMethod->sum(), 'by_method' => $byMethod]);
    }

    /** Technicians only see invoices for jobs assigned to them. */
    private function scoped(Request $request): Builder
    {
        /** @var User $user */
        $user = $request->user();

        return Invoice::query()->when($user->isTechnician(),
            fn ($q) => $q->whereHas('job', fn ($j) => $j->where('assigned_technician_id', $user->id)));
    }
}
