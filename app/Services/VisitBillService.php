<?php

namespace App\Services;

use App\Models\BillHead;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JobPart;
use App\Models\JobVisit;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VisitCharge;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The lines of a visit's bill that don't come from stock: charges (from the bill heads, or typed in) and spare
 * parts typed in by name. A new visit can start with them filled in, from the invoice the office made beforehand
 * and from the parts ordered for the job (both switched on in Settings).
 */
class VisitBillService
{
    public function __construct(private InventoryService $inventory, private InvoiceService $invoices) {}

    /** Fills in a visit that has just started. The technician can change or remove anything filled in. */
    public function prefill(JobVisit $visit, ServiceJob $job, User $technician): void
    {
        $tenant = Tenant::cached($job->tenant_id);
        $this->carryAutoClosed($visit, $job);

        $named = [];
        if ($tenant->setting('jobs.pre_invoice') && ($prebill = $this->invoices->prebill($job))) {
            foreach ($prebill->items()->with('item')->orderBy('id')->get() as $line) {
                $named[] = mb_strtolower($line->description);
                if ($line->item) {
                    $named[] = mb_strtolower($line->item->name);
                }
                $this->fromPrebill($visit, $line, $technician);
            }
        }
        if ($tenant->setting('jobs.prefill_parts')) {
            $this->fromOrderedParts($visit, $job, [...$named, ...$this->billedByOffice($job)]);
        }
    }

    /** A visit closed by the system was never billed, so what had been entered on it goes on with the next one. */
    private function carryAutoClosed(JobVisit $visit, ServiceJob $job): void
    {
        $unbilled = $job->visits()->where('auto_closed', true)->whereNull('invoice_id')->whereKeyNot($visit->id)->pluck('id');
        if ($unbilled->isNotEmpty()) {
            VisitCharge::whereIn('job_visit_id', $unbilled)->update(['job_visit_id' => $visit->id]);
        }
    }

    private function fromPrebill(JobVisit $visit, InvoiceItem $line, User $technician): void
    {
        $charge = [
            'job_id' => $visit->job_id, 'job_visit_id' => $visit->id, 'type' => $line->type, 'description' => $line->description,
            'quantity' => $line->quantity, 'unit_price' => $line->unit_price, 'item_id' => $line->item_id,
        ];
        // Nothing to fill in twice: the line came over from a visit the system closed.
        if (VisitCharge::where('job_visit_id', $visit->id)->where('type', $line->type)->where('description', $line->description)->exists()) {
            return;
        }
        if ($line->type === 'part' && $line->item) {
            try {
                // Its own savepoint: with none in stock, the part is still on the bill, it just isn't taken from stock.
                DB::transaction(fn () => $this->takeFromStock($visit, $line, $technician));

                return;
            } catch (ValidationException) {
            }
        }
        VisitCharge::create($charge);
    }

    private function takeFromStock(JobVisit $visit, InvoiceItem $line, User $technician): void
    {
        $branchId = $line->invoice?->branch_id ?? $technician->branch_id ?? $visit->job->branch_id;
        if (! $branchId || ! $line->item->is_active) {
            throw ValidationException::withMessages(['item_id' => 'Not in stock.']);
        }
        match (true) {
            $line->item->type === 'common' => $this->inventory->consumeCommon($visit, $line->item, (int) $branchId, $line->quantity, $line->unit_price),
            $this->inventory->technicianHolds($technician->id, $line->item_id) >= $line->quantity => $this->inventory->consumeFromTechnician($visit, $line->item, $technician->id, $line->quantity, $line->unit_price, $technician->id),
            default => $this->inventory->consumeForVisit($visit, $line->item, (int) $branchId, $line->quantity, $line->unit_price, $technician->id),
        };
    }

    /** Names of the parts on invoices the office made for the job: the visit must not charge them again. */
    private function billedByOffice(ServiceJob $job): array
    {
        return InvoiceItem::whereIn('invoice_id', $job->invoices()->reorder()->select('id'))->where('type', 'part')->with('item:id,name')->get()
            ->flatMap(fn (InvoiceItem $line) => [$line->description, $line->item?->name])
            ->filter()->map(fn (string $name) => mb_strtolower(trim($name)))->all();
    }

    /**
     * Parts ordered for the job that have arrived and are not on an earlier visit. The price is left to the
     * technician: what the order cost the company is not what the customer pays.
     */
    private function fromOrderedParts(JobVisit $visit, ServiceJob $job, array $named): void
    {
        $used = VisitCharge::where('job_id', $job->id)->whereNotNull('job_part_id')->pluck('job_part_id')->all();
        JobPart::where('job_id', $job->id)->whereIn('status', JobPart::ARRIVED)->whereNotIn('id', $used)->orderBy('id')->get()
            ->reject(fn (JobPart $p) => in_array(mb_strtolower(trim($p->part_name)), $named, true))
            ->each(fn (JobPart $p) => VisitCharge::create([
                'job_id' => $job->id, 'job_visit_id' => $visit->id, 'type' => 'part', 'job_part_id' => $p->id,
                'description' => mb_substr($p->part_name, 0, 200),
                'quantity' => $p->quantity_received ?: ($p->quantity_needed ?: 1),
                'unit_price' => 0, 'under_warranty' => $p->coverage === 'warranty',
            ]));
    }

    // ---- Spare parts typed in by name ------------------------------------------------

    public function addPart(JobVisit $visit, array $data): VisitCharge
    {
        $this->ensureOpen($visit);

        return VisitCharge::create(['job_id' => $visit->job_id, 'job_visit_id' => $visit->id, 'type' => 'part'] + $this->partFields($data));
    }

    public function updatePart(JobVisit $visit, int $chargeId, array $data): VisitCharge
    {
        $this->ensureOpen($visit);
        $charge = VisitCharge::where('job_visit_id', $visit->id)->where('type', 'part')->findOrFail($chargeId);
        $charge->update($this->partFields($data));

        return $charge;
    }

    public function removePart(JobVisit $visit, int $chargeId): void
    {
        $this->ensureOpen($visit);
        VisitCharge::where('job_visit_id', $visit->id)->where('type', 'part')->findOrFail($chargeId)->delete();
    }

    private function partFields(array $data): array
    {
        $fields = array_intersect_key($data, array_flip(['description', 'quantity', 'unit_price', 'under_warranty']));
        if (isset($fields['description'])) {
            $fields['description'] = trim($fields['description']);
        }

        return $fields;
    }

    // ---- Charges ------------------------------------------------------------------------

    /** The bill's charges as they now stand, in place of what was there. Returns their total. */
    public function saveCharges(JobVisit $visit, array $lines): int
    {
        $this->ensureOpen($visit);
        $rows = $this->chargeLines($lines);

        DB::transaction(function () use ($visit, $rows) {
            VisitCharge::where('job_visit_id', $visit->id)->where('type', 'service')->delete();
            foreach ($rows as $row) {
                VisitCharge::create(['job_id' => $visit->job_id, 'job_visit_id' => $visit->id, 'type' => 'service'] + $row);
            }
        });

        return (int) array_sum(array_column($rows, 'total_price'));
    }

    /** @return list<array{bill_head_id: ?int, description: string, quantity: float, unit_price: int, total_price: int}> */
    public function chargeLines(array $lines): array
    {
        $heads = BillHead::whereKey(array_filter(array_column($lines, 'bill_head_id')))->pluck('name', 'id');

        return array_map(function (array $line, int $i) use ($heads) {
            $name = trim((string) ($line['description'] ?? '')) ?: (string) ($heads[$line['bill_head_id'] ?? 0] ?? '');
            if ($name === '') {
                throw ValidationException::withMessages(["charges.$i.description" => 'Choose a bill head, or type what the charge is for.']);
            }
            $qty = (float) ($line['quantity'] ?? 1);
            $price = (int) $line['unit_price'];

            return ['bill_head_id' => isset($heads[$line['bill_head_id'] ?? 0]) ? (int) $line['bill_head_id'] : null, 'description' => $name,
                'quantity' => $qty, 'unit_price' => $price, 'total_price' => VisitCharge::total($qty, $price)];
        }, array_values($lines), array_keys(array_values($lines)));
    }

    /** The invoice made before the visit, when the job is cancelled: there is nothing to bill, unless money came in on it. */
    public function voidPrebill(ServiceJob $job, string $why = 'The job was cancelled, so nothing is billed.'): void
    {
        $invoice = $this->invoices->prebill($job);
        if (! $invoice || $invoice->paid_amount > 0) {
            return;
        }
        $invoice->items()->delete();
        $invoice->fill(['is_prebill' => false, 'total_service_charge' => 0, 'total_spare_charge' => 0, 'discount_amount' => 0, 'total_amount' => 0,
            'notes' => mb_substr(trim($invoice->notes.' '.$why), 0, 500)])->save();
        $this->invoices->applyGst($invoice);
        $invoice->refreshPaymentTotals();
    }

    private function ensureOpen(JobVisit $visit): void
    {
        if (! $visit->isOpen()) {
            throw ValidationException::withMessages(['visit' => 'This visit is already closed and can no longer be changed.']);
        }
    }
}
