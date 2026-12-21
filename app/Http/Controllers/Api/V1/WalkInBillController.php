<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\JobStatus;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\ServiceJob;
use App\Rules\Gstin;
use App\Services\InvoiceService;
use App\Services\JobService;
use App\Services\VisitBillService;
use App\Services\WalkInBillService;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Counter bills for walk-in customers (repairs at the service centre, parts sold over the counter). */
class WalkInBillController extends Controller
{
    public function __construct(private WalkInBillService $bills) {}

    public function store(Request $request): JsonResponse
    {
        $invoice = $this->bills->create($request->validate($this->rules($request), $this->messages()), $request->user());

        return $this->created($invoice, "Bill {$invoice->invoice_number} created.");
    }

    /** A job the technician closed without charges, billed from the office with the same screen as a counter bill. */
    public function storeForJob(Request $request, int $id): JsonResponse
    {
        $rules = array_filter($this->rules($request), fn ($k) => ! str_starts_with($k, 'customer'), ARRAY_FILTER_USE_KEY);
        // On: the bill (and any money taken) goes under the job's technician, who made it but forgot to record it.
        $rules['for_technician'] = ['nullable', 'boolean'];
        $job = ServiceJob::findOrFail($id);
        $invoice = $this->bills->createForJob($job, $request->validate($rules, $this->messages()), $request->user());
        $for = $request->boolean('for_technician') ? ' on behalf of '.($invoice->creator?->name ?? 'the technician') : '';
        app(JobService::class)->addNote($job, "Invoice {$invoice->invoice_number} made by the office{$for} for ".Money::format((int) $invoice->total_amount).".", $request->user());

        return $this->created($invoice, "Invoice {$invoice->invoice_number} created.");
    }

    /** An unpaid invoice made before the visit: the technician's bill starts with its lines. */
    public function storePrebill(Request $request, int $id): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        $invoice = $this->bills->createPrebill($job, $request->validate($this->prebillRules($request), $this->messages()), $request->user());
        app(JobService::class)->addNote($job, "Invoice {$invoice->invoice_number} made before the visit for ".Money::format((int) $invoice->total_amount).'. The technician’s bill starts with it.', $request->user());

        return $this->created($invoice, "Invoice {$invoice->invoice_number} is ready for the visit.");
    }

    public function updatePrebill(Request $request, int $id): JsonResponse
    {
        $invoice = $this->bills->updatePrebill(ServiceJob::findOrFail($id), $request->validate($this->prebillRules($request), $this->messages()), $request->user());

        return $this->ok($invoice, "Invoice {$invoice->invoice_number} updated.");
    }

    public function cancelPrebill(int $id, VisitBillService $bill, InvoiceService $invoices): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        $invoice = $invoices->prebill($job);
        abort_unless($invoice, 404);
        if ($job->status === JobStatus::InProgress) {
            throw ValidationException::withMessages(['invoice' => 'The technician is already on this visit. They can change the bill in the app.']);
        }
        if ($invoice->paid_amount > 0) {
            throw ValidationException::withMessages(['invoice' => 'The customer has already paid on this invoice.']);
        }
        $bill->voidPrebill($job, 'Cancelled by the office before the visit.');

        return $this->ok(null, "Invoice {$invoice->invoice_number} cancelled. It stays in the list at zero, so the numbering has no gap.");
    }

    private function prebillRules(Request $request): array
    {
        return array_filter($this->rules($request), fn ($k) => in_array(strtok($k, '.'), ['branch_id', 'items', 'discount', 'notes', 'is_gst', 'prices_include_gst'], true), ARRAY_FILTER_USE_KEY);
    }

    /** Edit any bill's date, lines, discount and note, while Settings → Preferences → Edit invoices is on. */
    public function update(Request $request, int $id, InvoiceService $invoices): JsonResponse
    {
        $invoices->assertEditable();
        $keep = ['branch_id', 'items', 'discount', 'notes'];
        $rules = array_filter($this->rules($request), fn ($k) => in_array(strtok($k, '.'), $keep, true), ARRAY_FILTER_USE_KEY);
        $rules['invoice_date'] = ['required', ...$this->pastDay()];
        $data = $request->validate($rules, $this->messages());
        $invoice = $this->bills->update(Invoice::findOrFail($id), $data, $request->user());

        return $this->ok($invoice, "Invoice {$invoice->invoice_number} updated.");
    }

    /** Only the bill's day, without reopening its lines. Same switch as editing the bill. */
    public function updateDate(Request $request, int $id, InvoiceService $invoices): JsonResponse
    {
        $invoices->assertEditable();
        $data = $request->validate(['invoice_date' => ['required', ...$this->pastDay()]], $this->messages());
        $invoice = $invoices->changeDate(Invoice::findOrFail($id), $data['invoice_date']);

        return $this->ok($invoice, "Invoice {$invoice->invoice_number} date saved.");
    }

    /** A calendar day up to today, in the company's timezone. */
    private function pastDay(): array
    {
        return ['date_format:Y-m-d', 'before_or_equal:'.now(app(TenantContext::class)->tenant()->timezone)->toDateString()];
    }

    private function rules(Request $request): array
    {
        $tenantId = app(TenantContext::class)->id();
        $exists = fn (string $t) => Rule::exists($t, 'id')->where('tenant_id', $tenantId);

        return [
            'customer_id' => ['nullable', 'integer', $exists('customers')->whereNull('deleted_at')],
            'customer' => ['nullable', 'array'],
            'customer.name' => ['required_without:customer_id', 'nullable', 'string', 'max:150'],
            'customer.phone' => ['required_without:customer_id', 'nullable', 'string', 'regex:/^\+?[0-9]{10,15}$/'],
            // Optional details for a new customer, as on the customer form (CustomerController::rules).
            'customer.address' => ['nullable', 'string', 'max:500'],
            'customer.city' => ['nullable', 'string', 'max:100'],
            'customer.pincode' => ['nullable', 'string', 'max:12'],
            'customer.state' => ['nullable', 'string', 'max:100'],
            'customer.gstin' => ['nullable', 'string', new Gstin($request->input('customer.state'))],
            'branch_id' => ['nullable', 'integer', $exists('branches')],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.type' => ['required', Rule::in(['service', 'part'])],
            // A part is picked from stock (item_id) or typed in by name and price, like on an estimate; a typed part touches no stock.
            'items.*.item_id' => ['nullable', 'integer', $exists('inventory_items')],
            'items.*.description' => ['required_without:items.*.item_id', 'nullable', 'string', 'max:200'],
            'items.*.hsn_code' => ['nullable', 'string', 'regex:/^[0-9]{4,8}$/'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000', 'decimal:0,3'],
            'items.*.unit_price' => ['required_without:items.*.item_id', 'nullable', 'integer', 'min:0', 'max:100000000'],
            // The line's own GST rate; empty: the part's rate, else Settings → GST.
            'items.*.gst_rate' => ['nullable', 'numeric', Rule::in([0, 5, 12, 18, 28])],
            'discount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_gst' => ['nullable', 'boolean'],
            // True: the prices include GST. False: they are before GST and GST is added on top.
            'prices_include_gst' => ['nullable', 'boolean'],
            // The day on the bill, and the day the money was received. Empty: see WalkInBillService::create().
            'invoice_date' => ['nullable', ...$this->pastDay()],
            'paid_on' => ['nullable', ...$this->pastDay()],
            'payment_method' => ['nullable', Rule::in(['cash', 'upi', 'cheque', 'bank_transfer', 'credit'])],
            'amount_paid' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'reference_no' => ['nullable', 'string', 'max:100', Rule::requiredIf(fn () => in_array($request->input('payment_method'), ['cheque', 'bank_transfer'], true) && (int) $request->input('amount_paid') > 0)],
        ];
    }

    private function messages(): array
    {
        return [
            'customer.name.required_without' => 'Enter the customer’s name, or pick an existing customer.',
            'customer.phone.required_without' => 'Enter the customer’s phone number, or pick an existing customer.',
            'items.*.hsn_code.regex' => 'HSN code must be 4 to 8 digits.',
            'invoice_date.before_or_equal' => 'The invoice date can’t be in the future.',
            'paid_on.before_or_equal' => 'The day the money was received can’t be in the future.',
            'items.required' => 'Add at least one service or part.',
            'items.*.description.required_without' => 'Describe the service or part.',
            'items.*.unit_price.required_without' => 'Enter the price.',
            'reference_no.required' => 'Enter the cheque number or bank reference.',
        ];
    }
}
