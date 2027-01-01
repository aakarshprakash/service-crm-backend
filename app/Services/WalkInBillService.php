<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\BookYears;
use App\Support\DocumentNumber;
use App\Support\LocalDay;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Walk-in (counter) bills: a customer comes to the service centre for a repair or to buy
 * parts. Creates an invoice with its own lines, deducts sold parts from the branch's
 * stock, and records what was paid at the counter — all in one transaction.
 */
class WalkInBillService
{
    public function __construct(private InventoryService $inventory, private PaymentService $payments, private InvoiceService $invoices) {}

    /**
     * @param  array{customer_id?: int|null, customer?: array{name: string, phone: string, address?: string|null, city?: string|null, pincode?: string|null, state?: string|null, gstin?: string|null}|null, branch_id?: int|null,
     *               items: list<array{type: string, item_id?: int|null, description?: string|null, quantity: float, unit_price?: int|null}>,
     *               discount?: int|null, notes?: string|null, invoice_date?: string|null, paid_on?: string|null, payment_method?: string|null, amount_paid?: int|null, reference_no?: string|null}  $data
     */
    /**
     * The office bills a job, with the same items and settings as a counter bill. The bill is for the job's customer
     * and stays linked to the job, next to any bills the job already has.
     */
    public function createForJob(ServiceJob $job, array $data, User $by): Invoice
    {
        return DB::transaction(function () use ($job, $data, $by) {
            // Waits for a visit of this job that is closing right now. Any job status, cancelled too: the client bills
            // e.g. a site inspection on a job that went no further.
            $job = ServiceJob::whereKey($job->id)->lockForUpdate()->firstOrFail();

            // The technician made the bill and took the money but forgot to record it: it goes in under their name,
            // and what they collected is cash they hold, counted in their next cash close.
            $technician = ! empty($data['for_technician']) ? $this->technicianOf($job) : null;

            return $this->create(['customer_id' => $job->customer_id, 'branch_id' => $data['branch_id'] ?? $job->branch_id] + $data, $by, $job, $technician);
        });
    }

    /**
     * An unpaid invoice made before the visit (Settings → Preferences → Jobs). The technician's bill starts with its
     * lines, and closing the visit turns it into the visit's bill. One at a time, and only while a visit can follow.
     */
    public function createPrebill(ServiceJob $job, array $data, User $by): Invoice
    {
        if (! Tenant::cached($job->tenant_id)->setting('jobs.pre_invoice')) {
            throw ValidationException::withMessages(['invoice' => 'Invoices before the visit are switched off. An admin can switch them on under Settings → Preferences.']);
        }

        return DB::transaction(function () use ($job, $data, $by) {
            $job = ServiceJob::whereKey($job->id)->lockForUpdate()->firstOrFail();
            if ($job->status->isFinal() || in_array($job->status, [JobStatus::InProgress, JobStatus::CancelRequested], true)) {
                throw ValidationException::withMessages(['invoice' => $job->status === JobStatus::InProgress
                    ? 'The technician is already on this visit. Their bill is made when they close it.'
                    : 'This job is '.str_replace('_', ' ', $job->status->value).', so there is no visit to prepare an invoice for.']);
            }
            if ($existing = $this->invoices->prebill($job)) {
                throw ValidationException::withMessages(['invoice' => "{$existing->invoice_number} is already waiting for the next visit."]);
            }

            return $this->create(['customer_id' => $job->customer_id, 'branch_id' => $data['branch_id'] ?? $job->branch_id, 'prebill' => true]
                + array_intersect_key($data, array_flip(['items', 'discount', 'notes', 'is_gst', 'prices_include_gst'])), $by, $job);
        });
    }

    /** Change the lines of an invoice made before the visit, while it waits. Nothing has been used or given out yet. */
    public function updatePrebill(ServiceJob $job, array $data, User $by): Invoice
    {
        return DB::transaction(function () use ($job, $data, $by) {
            $invoice = $this->invoices->prebill($job, true);
            if (! $invoice) {
                throw ValidationException::withMessages(['invoice' => 'There is no invoice waiting for the visit.']);
            }
            if ($job->fresh()->status === JobStatus::InProgress) {
                throw ValidationException::withMessages(['invoice' => 'The technician is already on this visit, with these lines. They can change them in the app.']);
            }
            $tz = Tenant::cached($invoice->tenant_id)->timezone;

            return $this->update($invoice, ['invoice_date' => ($invoice->generated_at ?? now())->copy()->timezone($tz)->toDateString()] + $data, $by);
        });
    }

    /** The job's technician: the one assigned, else whoever made its latest visit. */
    public function technicianOf(ServiceJob $job): User
    {
        $technician = $job->technician
            ?? User::find($job->visits()->whereNotNull('technician_id')->latest('id')->value('technician_id'));
        if (! $technician || ! $technician->isTechnician()) {
            throw ValidationException::withMessages(['for_technician' => 'This job has no technician to put the bill under.']);
        }

        return $technician;
    }

    public function create(array $data, User $by, ?ServiceJob $job = null, ?User $technician = null): Invoice
    {
        $invoice = DB::transaction(function () use ($data, $by, $job, $technician) {
            $tenant = Tenant::cached($by->tenant_id);
            $customer = $this->customer($data);
            $branchId = $data['branch_id'] ?? $by->branch_id ?? Branch::orderBy('id')->value('id');

            ['lines' => $lines, 'service' => $service, 'parts' => $parts] = $this->lines($data['items']);
            $discount = (int) ($data['discount'] ?? 0);
            $this->checkTotals($service, $parts, $discount, $branchId);

            $isGst = $data['is_gst'] ?? $this->invoices->startsAsGst($tenant, $job ? 'job_bills' : 'walkin_bills');
            if ($isGst && ! $tenant->gstin) {
                throw ValidationException::withMessages(['is_gst' => 'Add your GSTIN under Settings → Company to issue GST bills.']);
            }

            // GST inclusive or exclusive: as chosen on the bill, else Settings → GST (inclusive unless changed).
            $pricesIncludeGst = $data['prices_include_gst']
                ?? ($job ? $this->invoices->jobPricesIncludeGst($tenant) : $tenant->setting('gst.walkin_prices', 'include_gst') !== 'before_gst');

            // The day on the bill; not given, a job's bill is dated the day its visit was closed.
            $billedAt = CarbonImmutable::instance(! empty($data['invoice_date'])
                ? LocalDay::at($data['invoice_date'], now(), $tenant->timezone)
                : BookYears::openMoment($tenant, ($job ? $this->invoices->visitClosedAt($job) : null) ?? now()));

            $invoice = Invoice::create([
                'job_id' => $job?->id,
                'source' => $job ? 'job' : 'walk_in',
                'is_prebill' => $job && ! empty($data['prebill']),
                'customer_id' => $customer->id,
                'branch_id' => $branchId,
                'invoice_number' => DocumentNumber::invoice($tenant, (bool) $isGst),
                'is_gst' => $isGst,
                'prices_include_gst' => (bool) $pricesIncludeGst,
                'total_service_charge' => $service,
                'total_spare_charge' => $parts,
                'discount_amount' => $discount,
                'total_amount' => $service + $parts - $discount,
                'is_credit' => ($data['payment_method'] ?? null) === 'credit',
                'notes' => $data['notes'] ?? null,
                'created_by' => $technician?->id ?? $by->id,
                'pay_token' => Str::random(48),
                'generated_at' => $billedAt,
            ]);

            $this->saveLines($invoice, $lines, $branchId, $by);
            $this->invoices->applyGst($invoice);
            $invoice->refreshPaymentTotals();

            // Same transaction: a rejected payment must not leave an unpaid duplicate bill behind.
            $method = $data['payment_method'] ?? null;
            $paid = (int) ($data['amount_paid'] ?? 0);
            if ($method && $method !== 'credit' && $paid > 0) {
                // Not given: money the technician took, or paid at the counter, is from the day of the bill. Money the
                // office takes for a job is from today.
                $paidAt = ! empty($data['paid_on'])
                    ? $this->payments->receivedAt($data['paid_on'], $tenant->timezone, 'paid_on')
                    : ($job && ! $technician ? CarbonImmutable::now() : $billedAt);
                // Money on a day already counted would miss the count.
                $this->payments->assertDayOpen($technician ?? $by, $paidAt, $tenant->timezone, empty($data['paid_on']) ? 'amount_paid' : 'paid_on');
                $this->payments->recordOffline($invoice, $paid, $method, [
                    'reference_no' => $data['reference_no'] ?? null,
                    'collected_by' => $technician?->id ?? $by->id,
                    'paid_at' => $paidAt,
                    'remarks' => $technician ? 'Collected by the technician (recorded by the office)' : ($job ? 'Collected at office' : 'Walk-in counter'),
                ]);
            }

            return $invoice;
        });

        return $invoice->fresh(['customer', 'items', 'payments', 'branch:id,name']);
    }

    /**
     * Edit a bill (only while Settings → Preferences → Edit invoices is on): its date, lines, discount and note.
     * Parts it sold go back to stock and the new lines are taken out again. A job's bill made from the technician's
     * visits becomes the office's own bill with these lines. The total can't fall below what has been paid, and the
     * bill keeps its number and its GST / non-GST type (changed with "Change GST").
     */
    public function update(Invoice $invoice, array $data, User $by): Invoice
    {
        $invoice = DB::transaction(function () use ($invoice, $data, $by) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $tenant = Tenant::cached($invoice->tenant_id);
            $before = ['date' => $invoice->generated_at?->timezone($tenant->timezone)->toDateString(), 'total' => $invoice->total_amount,
                'discount' => $invoice->discount_amount, 'lines' => $invoice->items()->count() ?: 'from visits'];
            $branchId = $data['branch_id'] ?? $invoice->branch_id ?? Branch::orderBy('id')->value('id');
            ['lines' => $lines, 'service' => $service, 'parts' => $parts] = $this->lines($data['items']);
            $discount = (int) ($data['discount'] ?? 0);
            $this->checkTotals($service, $parts, $discount, $branchId);

            $this->inventory->returnInvoiceSales($invoice->id, "Bill {$invoice->invoice_number} edited", $by->id);
            $invoice->items()->delete();
            $this->saveLines($invoice, $lines, $branchId, $by);

            // The day changes; the time of day stays (never later than now).
            $invoice->fill([
                'branch_id' => $branchId,
                'total_service_charge' => $service,
                'total_spare_charge' => $parts,
                'discount_amount' => $discount,
                'total_amount' => $service + $parts - $discount,
                'notes' => $data['notes'] ?? null,
                'generated_at' => LocalDay::at($data['invoice_date'], $invoice->generated_at ?? $invoice->created_at ?? now(), $tenant->timezone),
            ])->save();
            $this->invoices->applyGst($invoice);
            $invoice->refreshPaymentTotals();
            if ($invoice->paid_amount > $invoice->total_amount) {
                $currency = $tenant->currency ?? 'INR';
                throw ValidationException::withMessages(['items' => 'The new total, '.Money::format($invoice->total_amount, $currency).', is less than the '
                    .Money::format($invoice->paid_amount, $currency).' already paid. Keep the total at that or more, or delete a receipt first.']);
            }
            Audit::log('invoice.edited', $invoice, ['before' => $before, 'after' => [
                'date' => $data['invoice_date'], 'total' => $invoice->total_amount, 'discount' => $discount, 'lines' => count($lines),
            ]]);

            return $invoice;
        });

        return $invoice->fresh(['customer', 'items', 'payments', 'branch:id,name']);
    }

    /**
     * The bill's lines from what was typed: a part picked from stock (priced from the item unless typed), or a
     * service or part typed in by name.
     *
     * @return array{lines: list<array>, service: int, parts: int}
     */
    private function lines(array $items): array
    {
        $lines = [];
        $service = 0;
        $parts = 0;
        foreach ($items as $i => $line) {
            $qty = round((float) $line['quantity'], 3);
            if ($line['type'] === 'part' && ! empty($line['item_id'])) {
                $item = InventoryItem::findOrFail($line['item_id']);
                $price = (int) ($line['unit_price'] ?? $item->unit_price);
                $description = trim($line['description'] ?? '') ?: "{$item->name} ({$item->code})";
            } else {
                // A service, or a part typed in by name (not kept in stock, so nothing is taken out).
                $item = null;
                $price = (int) ($line['unit_price'] ?? 0);
                $description = trim($line['description'] ?? '');
                if ($description === '') {
                    throw ValidationException::withMessages(["items.$i.description" => $line['type'] === 'part' ? 'Enter the part name.' : 'Describe the service.']);
                }
            }
            $total = (int) round($qty * $price);
            $line['type'] === 'part' ? $parts += $total : $service += $total;
            $lines[] = compact('item', 'qty', 'price', 'description', 'total') + ['type' => $line['type'], 'gst_rate' => $line['gst_rate'] ?? null,
                'hsn_code' => $line['type'] === 'part' ? ($line['hsn_code'] ?? null) : null];
        }

        return compact('lines', 'service', 'parts');
    }

    private function checkTotals(int $service, int $parts, int $discount, ?int $branchId): void
    {
        if ($discount > $service + $parts) {
            throw ValidationException::withMessages(['discount' => 'Discount can’t be more than the bill total.']);
        }
        if ($parts > 0 && ! $branchId) {
            throw ValidationException::withMessages(['branch_id' => 'Choose the branch the parts are sold from.']);
        }
    }

    /** Saves the lines on the bill and takes parts picked from stock out of the branch. */
    private function saveLines(Invoice $invoice, array $lines, ?int $branchId, User $by): void
    {
        foreach ($lines as $l) {
            InvoiceItem::create([
                'invoice_id' => $invoice->id, 'type' => $l['type'], 'item_id' => $l['item']?->id,
                'description' => mb_substr($l['description'], 0, 200), 'hsn_code' => $l['hsn_code'], 'quantity' => $l['qty'], 'unit_price' => $l['price'], 'gst_rate' => $l['gst_rate'], 'total' => $l['total'],
            ]);
            // A bill made before the visit takes nothing out yet: the visit does, when the part is used.
            if ($l['item'] && $l['item']->type !== 'common' && ! $invoice->is_prebill) {
                // Common items aren't stock-tracked, so there's nothing to take out.
                $this->inventory->sellForInvoice($invoice->id, $l['item'], $branchId, $l['qty'], $by->id);
            }
        }
    }

    private function customer(array $data): Customer
    {
        if (! empty($data['customer_id'])) {
            return Customer::findOrFail($data['customer_id']);
        }
        $c = $data['customer'] ?? null;
        if (! $c || empty($c['name']) || empty($c['phone'])) {
            throw ValidationException::withMessages(['customer' => 'Choose a customer or enter a name and phone number.']);
        }
        $details = array_filter(
            array_intersect_key($c, array_flip(['address', 'city', 'pincode', 'state', 'gstin'])),
            fn ($v) => $v !== null && $v !== '',
        );
        // Reuse the record when this phone is already a customer, instead of creating a duplicate.
        $existing = Customer::where('phone', $c['phone'])->first();
        if (! $existing) {
            return Customer::create(['name' => $c['name'], 'phone' => $c['phone']] + $details);
        }
        // Typed details only fill what the record is missing; they never overwrite what is on file.
        $missing = array_filter($details, fn ($v, $k) => blank($existing->{$k}), ARRAY_FILTER_USE_BOTH);
        if ($missing) {
            $existing->update($missing);
        }

        return $existing;
    }
}
