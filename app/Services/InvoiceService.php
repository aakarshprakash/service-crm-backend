<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JobImage;
use App\Models\JobVisit;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\UpiAccount;
use App\Models\User;
use App\Models\VisitCharge;
use App\Support\Audit;
use App\Support\BookYears;
use App\Support\Gst;
use App\Support\IndianStates;
use App\Support\LocalDay;
use App\Support\Money;
use App\Support\QrCode;
use App\Support\TenantContext;
use App\Support\DocumentNumber;
use Illuminate\Support\Collection;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InvoiceService
{
    /**
     * Put the job's closed visits that are not on a bill yet on one (FR-10.1): the job's bill from its visits, or a new
     * one when there is none, the office made its own, or the technician asks for it ($newBill).
     * Total Service Charge + Total Spare Charge = Total Charge.
     */
    public function syncForJob(ServiceJob $job, ?bool $isGst = null, ?bool $pricesIncludeGst = null, bool $newBill = false): ?Invoice
    {
        // $isGst: the technician's choice for a new bill, so its number comes from the right series straight away.
        // $pricesIncludeGst: their choice of GST inclusive / exclusive for a new bill (else Settings → GST).
        return DB::transaction(function () use ($job, $isGst, $pricesIncludeGst, $newBill) {
            $unbilled = $job->visits()->where('status', '!=', 'in_progress')->whereNull('invoice_id')->get();
            $charged = (int) $unbilled->sum('labour_charge') + (int) $unbilled->sum('spare_charge') !== 0;

            // Made by the office before the visit: the visit's charges replace its lines, so nothing is billed twice.
            // A visit that leaves the job open and charges nothing leaves it waiting for the next one.
            $prebill = $this->prebill($job, true);
            if ($prebill && ($charged || $unbilled->contains('status', 'completed'))) {
                $this->takeOver($prebill, $isGst, $pricesIncludeGst, $unbilled->max('end_time'));
                $newBill = false;
            } else {
                $prebill = null;
            }

            $tenant = Tenant::cached($job->tenant_id);
            $invoice = $prebill ?? $job->invoice()->lockForUpdate()->first();
            if ($invoice && ! $prebill && BookYears::isClosed($tenant, ($invoice->generated_at ?? $invoice->created_at)->copy()->timezone($tenant->timezone)->toDateString())) {
                // A bill in a closed financial year stays as it is: new charges go on a bill of their own.
                if (! $charged) {
                    return $invoice;
                }
                $newBill = true;
            }
            $byOffice = (bool) $invoice?->items()->exists();
            if (! $charged && ! $prebill && (! $invoice || $byOffice)) {
                return $invoice;
            }

            // The office's own bill is never changed by a visit.
            if (! $invoice || $byOffice || ($newBill && $charged)) {
                if ($isGst && ! $tenant->gstin) {
                    throw ValidationException::withMessages(['is_gst' => 'Add your GSTIN under Settings → Company to issue GST bills.']);
                }
                $gst = $isGst ?? $this->startsAsGst($tenant, 'job_bills');
                $invoice = Invoice::create([
                    'job_id' => $job->id,
                    'customer_id' => $job->customer_id,
                    'branch_id' => $job->branch_id,
                    'invoice_number' => DocumentNumber::invoice($tenant, $gst),
                    'pay_token' => Str::random(48),
                    // The bill is dated the day the visit it bills was closed.
                    'generated_at' => BookYears::openMoment($tenant, $unbilled->max('end_time') ?? now()),
                    'is_gst' => $gst,
                    'prices_include_gst' => $pricesIncludeGst ?? $this->jobPricesIncludeGst($tenant),
                ]);
            }
            $job->visits()->whereKey($unbilled->modelKeys())->update(['invoice_id' => $invoice->id]);

            $visits = $job->visits()->where('invoice_id', $invoice->id)->get();
            $service = (int) $visits->sum('labour_charge');
            $spare = (int) $visits->sum('spare_charge');
            $invoice->fill([
                'total_service_charge' => $service,
                'total_spare_charge' => $spare,
                'total_amount' => $service + $spare,
                'is_credit' => $visits->contains('payment_method', 'credit'),
            ])->save();
            // A discount the office gave on the bill it made beforehand stays, up to what is billed.
            if ($invoice->discount_amount > 0) {
                $invoice->discount_amount = min($invoice->discount_amount, $service + $spare);
            }
            $this->applyGst($invoice);
            $invoice->refreshPaymentTotals();
            if ($prebill && $invoice->paid_amount > $invoice->total_amount) {
                $currency = Tenant::cached($job->tenant_id)->currency ?? 'INR';
                throw ValidationException::withMessages(['charges' => 'The customer has already paid '.Money::format($invoice->paid_amount, $currency)
                    ." on {$invoice->invoice_number}. The bill can’t come to less than that."]);
            }

            return $invoice;
        });
    }

    /** The invoice the office made before the visit, still waiting for one. */
    public function prebill(ServiceJob $job, bool $lock = false): ?Invoice
    {
        return $job->invoices()->where('is_prebill', true)->when($lock, fn ($q) => $q->lockForUpdate())->reorder('id', 'desc')->first();
    }

    /** From the office's lines to the visit's. Switching GST / non-GST takes a number of the other series, as in changeBillType(). */
    private function takeOver(Invoice $invoice, ?bool $isGst, ?bool $pricesIncludeGst, mixed $closedAt): void
    {
        $tenant = Tenant::cached($invoice->tenant_id);
        $gst = $isGst ?? (bool) $invoice->is_gst;
        if ($gst && ! $tenant->gstin) {
            throw ValidationException::withMessages(['is_gst' => 'Add your GSTIN under Settings → Company to issue GST bills.']);
        }
        $invoice->items()->delete();
        if (DocumentNumber::invoiceSeries($tenant, (bool) $invoice->is_gst) !== DocumentNumber::invoiceSeries($tenant, $gst)) {
            $invoice->invoice_number = DocumentNumber::invoice($tenant, $gst);
        }
        $invoice->fill([
            'is_prebill' => false,
            'is_gst' => $gst,
            'prices_include_gst' => $pricesIncludeGst ?? $invoice->prices_include_gst,
            'generated_at' => $closedAt ?? now(),
        ])->save();
    }

    /**
     * Settings → Preferences → "Edit invoices": while on, accounts staff can change a bill's date, lines, discount
     * and note. An admin switches it on or off with their password; it stays as set until switched again.
     *
     * @return array{enabled: bool, changed_at: ?string, changed_by: ?string}
     */
    public function editStatus(?Tenant $tenant = null): array
    {
        $tenant ??= app(TenantContext::class)->tenant();
        $by = $tenant?->setting('invoice_edit.changed_by');

        return [
            'enabled' => (bool) $tenant?->setting('invoice_edit.enabled'),
            'changed_at' => $tenant?->setting('invoice_edit.changed_at'),
            'changed_by' => $by ? User::inTenant($tenant->id)->whereKey($by)->value('name') : null,
        ];
    }

    public function setEditing(Tenant $tenant, bool $on, User $by): void
    {
        $settings = $tenant->mergedSettings();
        $settings['invoice_edit'] = ['enabled' => $on, 'changed_by' => $by->id, 'changed_at' => now()->toIso8601String()];
        $tenant->update(['settings' => $settings]);
        Audit::log($on ? 'invoice_edit.enabled' : 'invoice_edit.disabled', $tenant);
    }

    /** When the job's latest visit was closed, whatever its result: the day a bill for the job belongs to. */
    public function visitClosedAt(ServiceJob $job): ?CarbonInterface
    {
        return $job->visits()->where('status', '!=', 'in_progress')->whereNotNull('end_time')->latest('end_time')->first()?->end_time;
    }

    /** Move a bill to another day. Its lines, number and receipts stay as they are. */
    public function changeDate(Invoice $invoice, string $day): Invoice
    {
        return DB::transaction(function () use ($invoice, $day) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $tz = Tenant::cached($invoice->tenant_id)->timezone;
            $was = $invoice->generated_at ?? $invoice->created_at;
            $before = $was->copy()->timezone($tz)->toDateString();
            if ($before !== $day) {
                $invoice->update(['generated_at' => LocalDay::at($day, $was, $tz)]);
                Audit::log('invoice.date_changed', $invoice, ['before' => $before, 'after' => $day]);
            }

            return $invoice;
        });
    }

    public function assertEditable(): void
    {
        if (! $this->editStatus()['enabled']) {
            throw ValidationException::withMessages(['invoice' => 'Editing invoices is switched off. An admin can switch it on under Settings → Preferences.']);
        }
    }

    /**
     * Snapshot the GST breakup of the invoice and set what the customer pays.
     * GST inclusive (unless chosen otherwise on the bill or in Settings → GST): the tax is inside the
     * prices, so the total is the prices less the discount. GST exclusive: the prices are before GST
     * and the tax is added on top. A non-GST bill, or any bill from a company without a
     * GSTIN, is a plain invoice with no tax: the customer pays the prices less the discount.
     * The caller refreshes the paid / balance figures afterwards, as the total can move.
     */
    public function applyGst(Invoice $invoice): void
    {
        $invoice->forceFill($this->gstFigures($invoice))->save();
    }

    /** What applyGst() would store on the bill, worked out without saving anything. */
    private function gstFigures(Invoice $invoice): array
    {
        $tenant = Tenant::cached($invoice->tenant_id);
        $typed = (int) $invoice->total_service_charge + (int) $invoice->total_spare_charge - (int) $invoice->discount_amount;
        if (! $tenant->gstin || ! $invoice->is_gst) {
            return [
                'is_gst' => false, 'total_amount' => $typed, 'taxable_amount' => $typed, 'cgst_amount' => 0, 'sgst_amount' => 0,
                'igst_amount' => 0, 'place_of_supply' => null, 'customer_gstin' => null, 'gst_breakup' => null,
            ];
        }

        $customer = Customer::withTrashed()->find($invoice->customer_id);
        $ours = IndianStates::resolve($tenant->gstin, $tenant->state);
        $theirs = IndianStates::resolve($customer?->gstin, $customer?->state);
        $interState = $ours && $theirs && $ours !== $theirs;

        // Bills made before the choice existed are GST inclusive.
        $inclusive = $invoice->prices_include_gst !== false;
        $gst = Gst::breakup($this->gstLines($invoice, $tenant), (int) $invoice->discount_amount, $interState, $inclusive);
        if ($inclusive && $gst['totals']['total'] !== $typed) {
            // By construction this cannot happen; never issue a tax invoice that does not add up.
            throw new \RuntimeException("GST breakup {$gst['totals']['total']} does not match invoice {$invoice->invoice_number} total {$typed}.");
        }

        return [
            'is_gst' => true,
            'prices_include_gst' => $inclusive,
            'total_amount' => $gst['totals']['total'],
            'taxable_amount' => $gst['totals']['taxable'],
            'cgst_amount' => $gst['totals']['cgst'],
            'sgst_amount' => $gst['totals']['sgst'],
            'igst_amount' => $gst['totals']['igst'],
            'place_of_supply' => IndianStates::name($theirs ?? $ours),
            'customer_gstin' => $customer?->gstin ?: null,
            'gst_breakup' => ['lines' => $gst['lines'], 'summary' => $gst['summary']],
        ];
    }

    /**
     * The bill as each kind it could be switched to, so the person choosing sees the total before deciding:
     * non-GST, GST included in the prices, and GST added on top.
     *
     * @return array<string, array{is_gst: bool, prices_include_gst: bool, total: int, taxable: int, tax: int, paid: int, due: int, current: bool}>
     */
    public function billTypeOptions(Invoice $invoice): array
    {
        $tenant = Tenant::cached($invoice->tenant_id);
        $kinds = ['non_gst' => [false, true]];
        if ($tenant->gstin) {
            $kinds += ['gst_inclusive' => [true, true], 'gst_exclusive' => [true, false]];
        }
        $paid = (int) $invoice->paid_amount;

        return collect($kinds)->map(function (array $kind) use ($invoice, $paid) {
            [$isGst, $inclusive] = $kind;
            $copy = clone $invoice;
            $copy->is_gst = $isGst;
            $copy->prices_include_gst = $inclusive;
            $f = $this->gstFigures($copy);
            $tax = $f['cgst_amount'] + $f['sgst_amount'] + $f['igst_amount'];

            return [
                'is_gst' => $isGst,
                'prices_include_gst' => $inclusive,
                'total' => $f['total_amount'],
                'taxable' => $f['taxable_amount'],
                'tax' => $tax,
                'paid' => $paid,
                'due' => max(0, $f['total_amount'] - $paid),
                'current' => (bool) $invoice->is_gst === $isGst && (! $isGst || ($invoice->prices_include_gst !== false) === $inclusive),
            ];
        })->all();
    }

    /** Whether a new job bill's prices include GST (Settings → GST; inclusive unless changed). */
    public function jobPricesIncludeGst(Tenant $tenant): bool
    {
        return $tenant->setting('gst.job_prices', 'include_gst') !== 'before_gst';
    }

    /** Whether a new bill of this kind ('job_bills' or 'walkin_bills') starts as a GST bill. */
    public function startsAsGst(Tenant $tenant, string $kind): bool
    {
        return (bool) $tenant->gstin && $tenant->setting("gst.{$kind}") !== 'non_gst';
    }

    /**
     * Switches a bill between GST and non-GST. With GST-inclusive prices what the customer pays doesn't
     * change, only whether the tax is split out and shown. With GST-exclusive prices the GST on top comes
     * or goes, so the balance due moves with it.
     */
    public function changeBillType(Invoice $invoice, bool $isGst, ?bool $pricesIncludeGst = null): Invoice
    {
        $tenant = Tenant::cached($invoice->tenant_id);
        if ($isGst && ! $tenant->gstin) {
            throw ValidationException::withMessages(['is_gst' => 'Add your GSTIN under Settings → Company to issue GST bills.']);
        }

        return DB::transaction(function () use ($invoice, $isGst, $pricesIncludeGst, $tenant) {
            // With non-GST bills in a series of their own, a bill that changes kind takes the next number of its new series.
            $moves = DocumentNumber::invoiceSeries($tenant, (bool) $invoice->is_gst) !== DocumentNumber::invoiceSeries($tenant, $isGst);
            $invoice->is_gst = $isGst;
            // Becoming (or staying) a GST bill: the prices either already include the GST, or the GST goes on top.
            if ($isGst && $pricesIncludeGst !== null) {
                $invoice->prices_include_gst = $pricesIncludeGst;
            }
            if ($moves) {
                $invoice->invoice_number = DocumentNumber::invoice($tenant, $isGst);
            }
            $this->applyGst($invoice);
            $invoice->refreshPaymentTotals();

            return $invoice;
        });
    }

    /** Invoice lines at their amounts as typed: the bill's own items (counter bill, or a job billed by the office), or a job's visits. */
    private function gstLines(Invoice $invoice, Tenant $tenant): array
    {
        if (! $invoice->job_id || $invoice->items()->exists()) {
            $sac = (string) $tenant->setting('gst.service_sac', '998719');
            $serviceRate = (float) $tenant->setting('gst.service_rate', 18);
            $part = fn ($item) => ['hsn' => $item?->hsn_code, 'uom' => $item?->unit_of_measure, 'gst_rate' => $item?->gst_rate !== null ? (float) $item->gst_rate : (float) $tenant->setting('gst.part_rate', 18)];

            // A line's own rate (chosen on the bill) wins over the part's rate and Settings.
            return $invoice->items()->with('item')->orderBy('id')->get()->map(fn ($l) => array_merge(
                $l->type === 'part' ? $part($l->item) : ['hsn' => $sac, 'gst_rate' => $serviceRate],
                ['type' => $l->type, 'description' => $l->description, 'qty' => (float) $l->quantity, 'gross' => (int) $l->total],
                $l->gst_rate !== null ? ['gst_rate' => (float) $l->gst_rate] : [],
                $l->hsn_code !== null ? ['hsn' => $l->hsn_code] : [],
            ))->all();
        }

        return $this->jobLines($invoice->job->visits()->where('invoice_id', $invoice->id), $tenant);
    }

    /** The bill lines of these visits: each closed one's service charge, parts and spare adjustment, oldest first. */
    private function jobLines(HasMany $visits, Tenant $tenant): array
    {
        $visits = $visits->where('status', '!=', 'in_progress')
            ->with(['actionTaken', 'inventoryUsage.item', 'charges.item'])->orderBy('id')->get();

        return $visits->flatMap(fn (JobVisit $visit) => $this->visitLines($visit, $tenant, (int) $visit->labour_charge, (int) $visit->spare_charge))->all();
    }

    /**
     * One visit's bill lines at the given charges: each charge (one "Service charge" line for a visit billed as a
     * single amount), each part used, and any spare charge beyond the parts.
     */
    private function visitLines(JobVisit $visit, Tenant $tenant, int $labour, int $spare): array
    {
        $sac = (string) $tenant->setting('gst.service_sac', '998719');
        $serviceRate = (float) $tenant->setting('gst.service_rate', 18);
        $partRate = (float) $tenant->setting('gst.part_rate', 18);
        $part = fn ($item) => ['hsn' => $item?->hsn_code, 'uom' => $item?->unit_of_measure, 'gst_rate' => $item?->gst_rate !== null ? (float) $item->gst_rate : $partRate];

        $lines = [];
        $charges = $visit->charges->where('type', 'service');
        if ($charges->isNotEmpty() && (int) $charges->sum('total_price') === $labour) {
            foreach ($charges->where('total_price', '>', 0) as $charge) {
                $lines[] = ['type' => 'service', 'description' => $charge->description, 'qty' => (float) $charge->quantity, 'gross' => (int) $charge->total_price,
                    'hsn' => $sac, 'gst_rate' => $serviceRate];
            }
        } elseif ($labour !== 0) {
            $lines[] = ['type' => 'service', 'description' => 'Service charge'.($visit->actionTaken ? ' – '.$visit->actionTaken->name : ''),
                'qty' => 1, 'gross' => $labour, 'hsn' => $sac, 'gst_rate' => $serviceRate];
        }
        foreach ($visit->inventoryUsage as $usage) {
            $lines[] = ['type' => 'part', 'description' => trim(($usage->item?->name ?? 'Spare part').' '.($usage->item?->code ? "({$usage->item->code})" : '')),
                'qty' => (float) $usage->quantity, 'gross' => (int) $usage->total_price] + $part($usage->item);
        }
        $typed = $visit->charges->where('type', 'part');
        // Auto-closed with parts on it: they were entered but never charged, so they aren't on the bill.
        $typed = $visit->auto_closed && $spare === 0 ? $typed->take(0) : $typed;
        foreach ($typed as $charge) {
            $lines[] = ['type' => 'part', 'description' => $charge->description.($charge->under_warranty && ! $charge->total_price ? ' (under warranty)' : ''),
                'qty' => (float) $charge->quantity, 'gross' => (int) $charge->total_price] + $part($charge->item);
        }
        $adjustment = $spare - (int) $visit->inventoryUsage->sum('total_price') - (int) $typed->sum('total_price');
        if ($adjustment !== 0) {
            $lines[] = ['type' => 'part', 'description' => 'Spare charge adjustment', 'qty' => 1, 'gross' => $adjustment, 'hsn' => null, 'gst_rate' => $partRate];
        }

        return $lines;
    }

    /**
     * What the job's bill comes to if this visit closes with these charges, before anything is saved, so the
     * technician sees any GST added on top before collecting. Same lines and rounding as the bill itself.
     * An existing bill keeps its own GST / non-GST and inclusive / exclusive; a new one takes the choices
     * given, else Settings → GST. What is due includes what is still owed on the job's other bills.
     *
     * $charges: the bill's charge lines as typed (VisitBillService::chargeLines); their total is the labour charge.
     *
     * @return array{is_gst: bool, prices_include_gst: bool, visit_charges: int, visit_tax: int, total: int, tax: int, paid: int, due: int}
     */
    public function previewForVisit(JobVisit $visit, int $labour, ?int $spare, ?bool $isGst, ?bool $pricesIncludeGst, bool $newBill = false, ?array $charges = null): array
    {
        $tenant = Tenant::cached($visit->tenant_id);
        $visit->loadMissing(['actionTaken', 'inventoryUsage.item', 'charges.item', 'job']);
        $job = $visit->job;
        if ($charges !== null) {
            $labour = (int) array_sum(array_column($charges, 'total_price'));
            $visit->setRelation('charges', $visit->charges->where('type', 'part')
                ->concat(array_map(fn ($c) => new VisitCharge(['type' => 'service'] + $c), $charges))->values());
        }
        // As syncForJob() will choose: the bill from the job's visits, else a new one.
        $prebill = $this->prebill($job);
        $invoice = $prebill ?? ($newBill ? null : $job->invoice()->whereDoesntHave('items')->first());
        $spare ??= $visit->spareTotal();

        // The technician picks the type of a new bill, and of one made beforehand; a bill already given out keeps its own.
        $ownType = $invoice && ! $prebill;
        $gst = (bool) $tenant->gstin && ($ownType ? (bool) $invoice->is_gst : ($isGst ?? ($prebill ? (bool) $prebill->is_gst : $this->startsAsGst($tenant, 'job_bills'))));
        $inclusive = $ownType ? $invoice->prices_include_gst !== false
            : ($pricesIncludeGst ?? ($prebill ? $prebill->prices_include_gst !== false : $this->jobPricesIncludeGst($tenant)));
        $discount = min((int) ($invoice?->discount_amount ?? 0), $labour + $spare + ($ownType ? (int) $invoice->total_service_charge + (int) $invoice->total_spare_charge : 0));
        $earlier = $ownType ? $this->jobLines($job->visits()->where('invoice_id', $invoice->id), $tenant) : [];
        $lines = [...$earlier, ...$this->visitLines($visit, $tenant, $labour, $spare)];

        $total = (int) array_sum(array_column($lines, 'gross')) - $discount;
        $tax = 0;
        $visitTax = 0;
        if ($gst && $lines) {
            $customer = Customer::withTrashed()->find($job->customer_id);
            $ours = IndianStates::resolve($tenant->gstin, $tenant->state);
            $theirs = IndianStates::resolve($customer?->gstin, $customer?->state);
            $b = Gst::breakup($lines, $discount, $ours && $theirs && $ours !== $theirs, $inclusive);
            $total = $b['totals']['total'];
            $tax = $b['totals']['tax'];
            $visitTax = (int) array_sum(array_column(array_slice($b['lines'], count($earlier)), 'tax'));
        }
        $paid = (int) ($invoice?->paid_amount ?? 0);

        return [
            'is_gst' => $gst,
            'prices_include_gst' => $inclusive,
            'visit_charges' => $labour + $spare,
            'visit_tax' => $visitTax,
            'discount' => $discount,
            'total' => $total,
            'tax' => $tax,
            'paid' => $paid,
            'due' => max(0, $total - $paid) + (int) $job->invoices()->when($invoice, fn ($q) => $q->whereKeyNot($invoice->id))->sum('balance_amount'),
        ];
    }

    /**
     * What the customer reads with the invoice: the job, what was done, and what was paid. With $all, the job's bills go
     * together in one PDF.
     *
     * @param  Collection<int, Invoice>|null  $all
     * @return array{phone: ?string, message: string, pdf_link: string, filename: string}
     */
    public function shareMessage(Invoice $invoice, ?Collection $all = null): array
    {
        $tenant = Tenant::cached($invoice->tenant_id);
        $invoice->loadMissing(['customer', 'job.complaintType:id,name', 'job.customerProduct.product.brand', 'job.customerProduct.product.category', 'job.customerProduct.brand', 'job.customerProduct.category']);
        $money = fn (int $v) => Money::format($v, $tenant->currency);
        $job = $invoice->job;
        $unit = $job?->customerProduct;
        $visit = $job?->visits()->where('status', '!=', 'in_progress')->with('actionTaken:id,name', 'technician:id,name')->reorder('id', 'desc')->first();
        $product = implode(' ', array_filter([
            $unit?->brand?->name ?? $unit?->product?->brand?->name,
            $unit?->category?->name ?? $unit?->product?->category?->name ?? $job?->product_category,
            $unit?->model_no ?: $unit?->product?->model_name,
        ]));

        $blocks = [
            ["Dear {$invoice->customer?->name},", "Thank you for choosing {$tenant->name}. ".($all ? 'Your invoices are below.' : 'Your invoice is below.')],
            array_filter([
                $job ? "*Job {$job->crm_call_id}*" : null,
                $job?->complaintType ? "Service: {$job->complaintType->name}" : null,
                $product !== '' ? "Product: {$product}" : null,
                $visit?->actionTaken ? "Work done: {$visit->actionTaken->name}" : null,
                $visit?->end_time ? 'Date: '.$visit->end_time->copy()->timezone($tenant->timezone)->format('d M Y').($visit->technician ? ", by {$visit->technician->name}" : '') : null,
            ]),
            $all?->map(fn (Invoice $i) => "Invoice {$i->invoice_number}: ".$money((int) $i->total_amount))->all() ?? [],
            array_filter([
                $all ? "*{$all->count()} invoices*" : "*Invoice {$invoice->invoice_number}*",
                'Total: '.$money((int) ($all ? $all->sum('total_amount') : $invoice->total_amount)),
                'Paid: '.$money((int) ($all ? $all->sum('paid_amount') : $invoice->paid_amount)),
                ($all ? $all->sum('balance_amount') : $invoice->balance_amount) > 0 ? 'Balance: '.$money((int) ($all ? $all->sum('balance_amount') : $invoice->balance_amount)) : null,
            ]),
            array_filter([$tenant->phone ? "{$tenant->name}, {$tenant->phone}" : $tenant->name]),
        ];
        $digits = preg_replace('/\D/', '', (string) $invoice->customer?->phone);

        return [
            'phone' => $digits === '' ? null : (strlen($digits) === 10 ? "91{$digits}" : $digits),
            'message' => implode("\n\n", array_map(fn ($b) => implode("\n", $b), array_filter($blocks))),
            'pdf_link' => url("/api/v1/pay/{$invoice->pay_token}/".($all ? 'all/'.self::combinedKey($invoice) : 'pdf')),
            'filename' => $all ? self::combinedFilename($invoice) : 'Invoice-'.preg_replace('/[^\w-]/', '_', $invoice->invoice_number).'.pdf',
        ];
    }

    public function payLink(Invoice $invoice): string
    {
        return rtrim(config('app.frontend_url'), '/').'/pay/'.$invoice->pay_token;
    }

    public const TEMPLATES = ['classic', 'modern'];

    /** The invoice as a PDF in the company's chosen design (or $template, for a preview). */
    public function pdf(Invoice $invoice, ?string $template = null): \Barryvdh\DomPDF\PDF
    {
        $tenant = Tenant::cached($invoice->tenant_id);
        $template = $this->template($tenant, $template);
        $pdf = Pdf::loadView("pdf.invoice-{$template}", $this->printData($invoice, $tenant))->setPaper('a4');
        if ($template === 'classic') {
            self::addPageNumbers($pdf);
        }

        return $pdf;
    }

    /** A job's bills that can go to the customer: not one still waiting for the visit, nor one cancelled at zero. */
    public static function issued(Collection $invoices): Collection
    {
        return $invoices->filter(fn (Invoice $i) => ! $i->is_prebill && ($i->total_amount !== 0 || $i->paid_amount !== 0))->sortBy('id')->values();
    }

    /**
     * All of a job's bills in one file: a page that adds them up, then each invoice as it was issued. The first page is
     * only a summary, so every GST invoice keeps its own number and its own page.
     *
     * @param  Collection<int, Invoice>  $invoices  of one job
     */
    public function combinedPdf(Collection $invoices): \Barryvdh\DomPDF\PDF
    {
        $tenant = Tenant::cached($invoices->first()->tenant_id);
        $template = $this->template($tenant);
        $data = $invoices->map(fn (Invoice $i) => $this->printData($i, $tenant));
        $pages = $data->map(fn (array $d) => view("pdf.invoice-{$template}", $d)->render());
        [$head] = explode('<body>', $pages->first(), 2);
        $sum = fn (string $column) => (int) $invoices->sum($column);
        $upi = $this->upiFor($invoices->first()->branch_id, $sum('balance_amount'), "Job {$invoices->first()->job?->crm_call_id}");

        $summary = view('pdf.invoice-summary', [
            'bills' => $data, 'tenant' => $tenant, 'customer' => $invoices->first()->customer, 'job' => $invoices->first()->job, 'first' => $data->first(),
            'amount' => $data->first()['amount'], 'tz' => $tenant->timezone, 'unit' => ($tenant->currency ?: 'INR') === 'INR' ? 'Rs.' : $tenant->currency,
            'total' => $sum('total_amount'), 'paid' => $sum('paid_amount'), 'balance' => $sum('balance_amount'), 'taxable' => $sum('taxable_amount'),
            'tax' => (int) $data->sum('tax'), 'hasGst' => $invoices->contains('is_gst', true), 'words' => Money::inWords($sum('total_amount'), $tenant->currency),
            'payments' => $invoices->flatMap(fn (Invoice $i) => $i->payments->map(fn ($p) => [$i->invoice_number, $p]))->sortBy(fn ($row) => $row[1]->paid_at)->values(),
            'upi' => $upi, 'upiQr' => $upi ? QrCode::pngDataUri($upi['link'], 4) : null, 'margin' => $template === 'modern' ? '26px 30px 40px' : '0',
        ])->render();

        // The modern design's footer is fixed, so it prints on every page: once is enough.
        $footer = '#<div class="foot">.*?</div>#s';
        $bodies = $pages->map(fn (string $html) => '<div style="page-break-before: always">'.preg_replace($footer, '', explode('</body>', explode('<body>', $html, 2)[1], 2)[0]).'</div>');
        $foot = preg_match($footer, $pages->first(), $m) ? $m[0] : '';
        $pdf = Pdf::loadHTML($head.'<body>'.$foot.$summary.$bodies->implode('').'</body></html>')->setPaper('a4');
        if ($template === 'classic') {
            self::addPageNumbers($pdf);
        }

        return $pdf;
    }

    /** "Invoices-SC-2612-00087.pdf" */
    public static function combinedFilename(Invoice $invoice): string
    {
        return 'Invoices-'.preg_replace('/[^\w-]/', '_', (string) $invoice->job?->crm_call_id).'.pdf';
    }

    /** Proves a link to all the bills of a job was made by us: the link to one invoice doesn't open the others. */
    public static function combinedKey(Invoice $invoice): string
    {
        return substr(hash_hmac('sha256', "job-invoices:{$invoice->pay_token}", (string) config('app.key')), 0, 40);
    }

    private function template(Tenant $tenant, ?string $wanted = null): string
    {
        $template = in_array($wanted, self::TEMPLATES, true) ? $wanted : $tenant->setting('invoice_template', 'classic');

        return in_array($template, self::TEMPLATES, true) ? $template : 'classic';
    }

    private function printData(Invoice $invoice, Tenant $tenant): array
    {
        // Invoices created before GST support: work out the breakup once (an issued plain invoice keeps taxable = total).
        if ($invoice->exists && $invoice->gst_breakup === null && $invoice->taxable_amount === 0 && $invoice->total_amount !== 0) {
            $invoice->is_gst = $this->startsAsGst($tenant, $invoice->job_id ? 'job_bills' : 'walkin_bills');
            $this->applyGst($invoice);
        }
        $invoice->loadMissing([
            'customer', 'branch', 'items.item', 'payments' => fn ($q) => $q->where('status', 'success'),
            'job.customerProduct.product.brand', 'job.customerProduct.brand', 'job.complaintType',
        ]);

        return $this->pdfData($invoice, $tenant);
    }

    /** "Page 1 of 2" at the foot of each page; the total is only known once the PDF is laid out. */
    public static function addPageNumbers(\Barryvdh\DomPDF\PDF $pdf): void
    {
        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $dompdf->getCanvas()->page_text(524, 812, 'Page {PAGE_NUM} of {PAGE_COUNT}', $dompdf->getFontMetrics()->getFont('helvetica'), 8, [0.2, 0.2, 0.2]);
    }

    /** Everything an invoice design prints, worked out once so both designs show identical figures. */
    private function pdfData(Invoice $invoice, Tenant $tenant): array
    {
        $money = fn (int $v) => Money::format($v, $tenant->currency);
        $upi = $invoice->exists ? $this->upi($invoice) : null;
        // Plain (non-GST) invoices go through the same exact split at 0% so the discount is shared out per line too.
        $lines = $invoice->is_gst && $invoice->gst_breakup
            ? $invoice->gst_breakup['lines']
            : Gst::breakup(array_map(fn ($l) => ['gst_rate' => 0] + $l, $this->gstLines($invoice, $tenant)), $invoice->discount_amount)['lines'];
        $discount = array_sum(array_column($lines, 'discount'));
        $logo = null;
        if ($tenant->logo_path && Storage::disk('private')->exists($tenant->logo_path)) {
            $logo = 'data:image/png;base64,'.base64_encode(Storage::disk('private')->get($tenant->logo_path));
        }
        $companyState = IndianStates::resolve($tenant->gstin, $tenant->state);
        $customerState = IndianStates::resolve($invoice->customer?->gstin, $invoice->customer?->state);

        // Tax totals by rate, for designs that list "CGST @ 9%" line by line.
        $taxRates = [];
        foreach ($invoice->is_gst ? ($invoice->gst_breakup['summary'] ?? []) : [] as $s) {
            if ((float) $s['gst_rate'] <= 0) {
                continue;
            }
            $key = (string) $s['gst_rate'];
            $taxRates[$key] ??= ['rate' => self::percent($s['gst_rate']), 'half' => self::percent($s['gst_rate'] / 2), 'cgst' => 0, 'sgst' => 0, 'igst' => 0];
            foreach (['cgst', 'sgst', 'igst'] as $k) {
                $taxRates[$key][$k] += $s[$k];
            }
        }
        ksort($taxRates, SORT_NUMERIC);

        return [
            'invoice' => $invoice,
            'tenant' => $tenant,
            'money' => $money,
            // A plain figure, for designs whose column headings already say "(Rs.)".
            'amount' => fn (int $v) => number_format($v / 100, 2),
            'taxRates' => array_values($taxRates),
            'bank' => array_replace(['account_name' => null, 'bank_name' => null, 'account_no' => null, 'ifsc' => null, 'branch' => null], (array) $tenant->setting('bank')),
            'companyStateName' => $companyState ? IndianStates::name($companyState) : $tenant->state,
            'companyStateCode' => $companyState,
            'customerStateName' => $customerState ? IndianStates::name($customerState) : $invoice->customer?->state,
            'customerStateCode' => $customerState,
            'qty' => fn ($q) => rtrim(rtrim(number_format((float) $q, 3), '0'), '.'),
            'lines' => $lines,
            'summary' => $invoice->is_gst ? ($invoice->gst_breakup['summary'] ?? []) : [],
            'gross' => array_sum(array_column($lines, 'gross')),
            'discount' => $discount,
            'interState' => $invoice->igst_amount !== 0,
            'tax' => $invoice->cgst_amount + $invoice->sgst_amount + $invoice->igst_amount,
            'words' => Money::inWords($invoice->total_amount, $tenant->currency),
            'title' => $invoice->is_gst ? 'TAX INVOICE' : 'INVOICE',
            'companyState' => $companyState ? IndianStates::name($companyState).' ('.$companyState.')' : $tenant->state,
            'customerState' => $customerState ? IndianStates::name($customerState).' ('.$customerState.')' : $invoice->customer?->state,
            'logo' => $logo,
            'upi' => $upi,
            'upiQr' => $upi ? QrCode::pngDataUri($upi['link'], 4) : null,
            'signature' => $this->signature($invoice),
            'tz' => $tenant->timezone,
        ];
    }

    private static function percent(float|int|string $rate): string
    {
        return rtrim(rtrim(number_format((float) $rate, 2), '0'), '.');
    }

    /** Latest customer sign-off on the invoice's job, embedded as a data URI. */
    private function signature(Invoice $invoice): ?array
    {
        if (! $invoice->job_id) {
            return null;
        }
        $image = JobImage::where('job_id', $invoice->job_id)->where('type', 'signature')->with('visit')->latest('id')->first();
        if (! $image || ! Storage::disk('private')->exists($image->file_path)) {
            return null;
        }

        return [
            'src' => 'data:image/png;base64,'.base64_encode(Storage::disk('private')->get($image->file_path)),
            'name' => $image->visit?->signer_name,
            'at' => $image->visit?->signed_at ?? $image->created_at,
        ];
    }

    /**
     * "Scan to pay" details for an invoice's balance, from the branch's (or company's) UPI account.
     *
     * @return array{account_id: int, name: string, vpa: string, payee_name: string, amount: int, link: string}|null
     */
    public function upi(Invoice $invoice): ?array
    {
        return $this->upiFor($invoice->branch_id, (int) $invoice->balance_amount, "Invoice {$invoice->invoice_number}", $invoice->tenant_id);
    }

    private function upiFor(?int $branchId, int $due, string $note, ?int $tenantId = null): ?array
    {
        $account = $due > 0 ? UpiAccount::forBranch($branchId) : null;
        if (! $account) {
            return null;
        }
        $tenant = Tenant::find($tenantId ?? $account->tenant_id);

        return [
            'account_id' => $account->id,
            'name' => $account->name,
            'vpa' => $account->vpa,
            'payee_name' => $account->payee_name,
            'amount' => $due,
            'link' => $account->link($due, $note, $tenant?->currency ?? 'INR'),
        ];
    }
}
