<?php

namespace App\Services;

use App\Models\CashAdvance;
use App\Models\CashClose;
use App\Models\CashDeposit;
use App\Models\Expense;
use App\Models\ExpenseClaim;
use App\Models\JobVisit;
use App\Models\Payment;
use App\Models\Payslip;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\BookYears;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Daily cash close (§5.15).
 *
 * Offline collections by a service agent stay "unclosed" until the agent submits a
 * close. A close for date D covers every unclosed collection up to the end of D
 * (tenant timezone). Cash and cheques must be handed over; UPI / bank transfers are
 * listed for verification only. Undeposited cash carries forward as cash-in-hand.
 * Credit sales never enter the cash close (FR-15.6). Expense claims the technician
 * paid from collected cash (not rejected) are deducted from what must be handed over.
 * A technician may submit with claims still pending, but the office decides them first:
 * it cannot close on their behalf, or verify the handover, while one is undecided.
 * The office's own totals (cashHeldFor) count such cash as still with the technician until the claim is approved.
 * What a technician's office wallet pays (WalletService) is shown with the day but is never part of the handover.
 */
class CashCloseService
{
    private const IN_HAND = ['cash', 'cheque'];

    private const DIGITAL = ['upi', 'bank_transfer'];

    public function __construct(private WalletService $wallet) {}

    /** FR-15.1: auto-computed summary for a technician and date. */
    public function summary(User $technician, string $date): array
    {
        $tenant = Tenant::cached($technician->tenant_id);
        $existing = CashClose::where('technician_id', $technician->id)->whereDate('close_date', $date)
            ->with(['deposits', 'verifier:id,name'])->first();

        $payments = $existing
            ? Payment::where('cash_close_id', $existing->id)
            : $this->unclosedPayments($technician, $this->endOfDay($tenant, $date));
        $rows = (clone $payments)->with(['invoice:id,invoice_number,customer_id,job_id', 'invoice.customer:id,name', 'invoice.job:id,crm_call_id'])
            ->orderBy('paid_at')->get();

        $cash = (int) $rows->where('method', 'cash')->sum('amount');
        $cheque = (int) $rows->where('method', 'cheque')->sum('amount');
        $digital = (int) $rows->whereIn('method', self::DIGITAL)->sum('amount');
        $opening = $existing?->opening_balance ?? $this->carryForward($technician);
        $claims = ($existing
            ? ExpenseClaim::where('cash_close_id', $existing->id)->where('status', '!=', 'rejected')->whereColumn('amount', '>', 'wallet_amount')
            : $this->unclosedClaims($technician, $date))
            ->with(['category:id,name', 'job:id,crm_call_id'])->orderBy('claim_date')->get();
        $advanceRows = ($existing ? CashAdvance::where('cash_close_id', $existing->id) : $this->unclosedAdvances($technician, $date))
            ->with('giver:id,name')->orderBy('given_on')->orderBy('id')->get();
        $officeRows = ($existing ? Expense::where('cash_close_id', $existing->id) : $this->unclosedOfficeExpenses($technician, $date))
            ->with('category:id,name')->orderBy('expense_date')->orderBy('id')->get();
        $advances = $existing ? $existing->total_advances : (int) $advanceRows->sum('amount');
        $expenses = $existing ? $existing->total_expenses : self::cashSum($claims) + (int) $officeRows->sum('amount');
        // A close's office expenses stay editable until it is checked, or a later close carries its balance.
        $locked = $existing && ($existing->status !== 'submitted' || $this->hasLaterClose($existing));

        return [
            'date' => $date,
            'technician' => ['id' => $technician->id, 'name' => $technician->name],
            'close' => $existing,
            'opening_balance' => $opening,
            'cash' => $cash,
            'cheque' => $cheque,
            'digital' => $digital,
            'credit' => $this->creditTotal($technician, $tenant, $date),
            'expenses' => $expenses,
            // Cash the office gave them: held like collected cash, spent through claims, the rest handed back.
            'advances' => $advances,
            'advance_rows' => $advanceRows->map(fn (CashAdvance $a) => [
                'id' => $a->id,
                'given_on' => $a->given_on->toDateString(),
                'amount' => $a->amount,
                'method' => $a->method,
                'reference_no' => $a->reference_no,
                'note' => $a->note,
                'given_by' => $a->giver?->name,
                'in_close' => (bool) $a->cash_close_id,
            ])->values(),
            'expected_in_hand' => $existing ? $existing->expected_in_hand : $opening + $cash + $cheque + $advances - $expenses,
            // Their office wallet that day, for information: in no figure above. Null: they never had one.
            'wallet' => $this->wallet->day($technician, $date),
            'expense_claims' => $claims->map($this->claimRow(...))->values(),
            // Expenses the office entered for this technician: paid out of their cash, so part of 'expenses'.
            'office_expenses' => $officeRows->map(fn (Expense $e) => $this->officeExpenseRow($e) + ['locked' => $locked])->values(),
            // Cash and cheques taken after this hand-over went in: they go on the next one.
            'after_close' => $existing ? (int) $this->unclosedPayments($technician, $this->endOfDay($tenant, $date))->whereIn('method', ['cash', 'cheque'])->sum('amount') : 0,
            'pending_dates' => $existing ? [] : $this->pendingDatesBefore($technician, $tenant, $date),
            'payments' => $rows->map(fn (Payment $p) => [
                'id' => $p->id,
                'receipt_number' => $p->receipt_number,
                'method' => $p->method,
                'amount' => $p->amount,
                'reference_no' => $p->reference_no,
                'paid_at' => $p->paid_at,
                'invoice_id' => $p->invoice_id,
                'invoice_number' => $p->invoice?->invoice_number,
                'job_id' => $p->invoice?->job_id,
                'call_id' => $p->invoice?->job?->crm_call_id,
                'customer_id' => $p->invoice?->customer_id,
                'customer' => $p->invoice?->customer?->name,
            ])->values(),
        ];
    }

    private function claimRow(ExpenseClaim $c): array
    {
        return [
            'id' => $c->id,
            'claim_date' => $c->claim_date->toDateString(),
            // What comes off this handover. The whole bill is claim_amount: their wallet paid the rest of it.
            'amount' => $c->cashPart(),
            'claim_amount' => $c->amount,
            'wallet_amount' => $c->wallet_amount,
            'status' => $c->status,
            'category' => $c->category?->name,
            'job_id' => $c->job_id,
            'call_id' => $c->job?->crm_call_id,
            'description' => $c->description,
            'paid_by' => $c->paid_by,
            'receipt_url' => $c->receipt_url,
        ];
    }

    private function officeExpenseRow(Expense $e): array
    {
        return [
            'id' => $e->id,
            'expense_date' => $e->expense_date->toDateString(),
            'amount' => $e->amount,
            'payment_method' => $e->payment_method,
            'category' => $e->category?->name,
            'paid_to' => $e->paid_to,
            'description' => $e->description,
            // So the office can edit the row in place: the edit form saves every field.
            'expense_category_id' => $e->expense_category_id,
            'reference_no' => $e->reference_no,
            'branch_id' => $e->branch_id,
            'user_id' => $e->user_id,
        ];
    }

    /** An expense the office adds for a technician while their handover waits to be checked goes on that handover. */
    public function addOfficeExpense(array $data, int $closeId): Expense
    {
        return DB::transaction(function () use ($data, $closeId) {
            $close = CashClose::where('technician_id', $data['user_id'] ?? 0)->lockForUpdate()->findOrFail($closeId);
            $expense = Expense::create(['cash_close_id' => $close->id] + $data);
            $this->adjustExpenses($close, $expense->amount);

            return $expense;
        });
    }

    /** Edit ($data) or delete (null) an expense, keeping the total of a handover that took it in right. */
    public function changeExpense(Expense $expense, ?array $data): Expense
    {
        return DB::transaction(function () use ($expense, $data) {
            $expense = Expense::whereKey($expense->id)->lockForUpdate()->firstOrFail();
            $close = $expense->cash_close_id ? CashClose::whereKey($expense->cash_close_id)->lockForUpdate()->first() : null;
            $before = $expense->amount;
            $expense->fill($data ?? []);
            if ($close) {
                // Deleted, or moved to someone else: it leaves the handover.
                $stays = $data !== null && (int) $expense->user_id === (int) $close->technician_id;
                if ($change = ($stays ? (int) $expense->amount : 0) - $before) {
                    $this->adjustExpenses($close, $change);
                }
                if (! $stays) {
                    $expense->cash_close_id = null;
                }
            }
            $data === null ? $expense->delete() : $expense->save();

            return $expense;
        });
    }

    /** Money paid out of the technician's cash changes: the amount to hand over moves the other way. */
    private function adjustExpenses(CashClose $close, int $change): void
    {
        if ($close->status !== 'submitted' || $this->hasLaterClose($close)) {
            throw ValidationException::withMessages(['amount' => 'This is part of a handover already checked or carried forward. Revert that handover first.']);
        }
        $close->total_expenses += $change;
        $close->expected_in_hand -= $change;
        $this->recalculate($close);
    }

    private function hasLaterClose(CashClose $close): bool
    {
        return CashClose::where('technician_id', $close->technician_id)->where('id', '!=', $close->id)
            ->where(fn ($q) => $q->where('close_date', '>', $close->close_date)->orWhere(fn ($w) => $w->where('close_date', $close->close_date)->where('id', '>', $close->id)))
            ->exists();
    }

    /** FR-15.2 (technician) / FR-15.4 force-close (admin). */
    public function submit(User $technician, string $date, int $amountConfirmed, ?string $remarks, User $by): CashClose
    {
        $tenant = Tenant::cached($technician->tenant_id);
        $today = now($tenant->timezone)->toDateString();
        $force = $by->id !== $technician->id;

        if ($date > $today) {
            throw ValidationException::withMessages(['date' => 'You cannot close a future date.']);
        }

        return DB::transaction(function () use ($technician, $tenant, $date, $amountConfirmed, $remarks, $by, $force) {
            // Serialize closes per technician.
            User::whereKey($technician->id)->lockForUpdate()->first();

            if (CashClose::where('technician_id', $technician->id)->whereDate('close_date', $date)->exists()) {
                throw ValidationException::withMessages(['date' => 'Cash for this date has already been submitted.']);
            }
            if (CashClose::where('technician_id', $technician->id)->whereDate('close_date', '>', $date)->exists()) {
                throw ValidationException::withMessages(['date' => 'A later date is already closed.']);
            }
            if (! $force && $tenant->setting('strict_cash_close', true)) {
                $pending = $this->pendingDatesBefore($technician, $tenant, $date);
                if ($pending) {
                    throw ValidationException::withMessages(['date' => 'Please close '.$pending[0].' first.']);
                }
            }

            $payments = $this->unclosedPayments($technician, $this->endOfDay($tenant, $date))->lockForUpdate()->get();
            $cash = (int) $payments->where('method', 'cash')->sum('amount');
            $cheque = (int) $payments->where('method', 'cheque')->sum('amount');
            $digital = (int) $payments->whereIn('method', self::DIGITAL)->sum('amount');
            $claims = $this->unclosedClaims($technician, $date)->lockForUpdate()->get();
            if ($force) {
                $this->assertClaimsDecided($claims, $tenant, 'date');
            }
            $advanceRows = $this->unclosedAdvances($technician, $date)->lockForUpdate()->get();
            $officeRows = $this->unclosedOfficeExpenses($technician, $date)->lockForUpdate()->get();
            $advances = (int) $advanceRows->sum('amount');
            $expenses = self::cashSum($claims) + (int) $officeRows->sum('amount');
            $opening = $this->carryForward($technician);
            $expected = $opening + $cash + $cheque + $advances - $expenses;

            // An empty day is not a handover: there is nothing to count, check or settle. (A day with only UPI
            // receipts still closes, so the office checks them.)
            if ($payments->isEmpty() && $claims->isEmpty() && $advanceRows->isEmpty() && $officeRows->isEmpty() && $opening === 0) {
                throw ValidationException::withMessages(['date' => 'Nothing to hand over for '.CarbonImmutable::parse($date)->format('d M')
                    .': no collections, expenses or money from the office, and nothing carried forward.']);
            }

            // Below zero the office owes them: nothing is handed over, and the office pays it or carries it forward.
            $due = max(0, $expected);
            if ($amountConfirmed !== $due && blank($remarks)) {
                throw ValidationException::withMessages(['remarks' => 'Explain the difference between the expected and actual amount.']);
            }

            $close = CashClose::create([
                'branch_id' => $technician->branch_id,
                'technician_id' => $technician->id,
                'close_date' => $date,
                'opening_balance' => $opening,
                'total_cash_collected' => $cash,
                'total_cheque_collected' => $cheque,
                'total_digital_collected' => $digital,
                'total_advances' => $advances,
                'total_expenses' => $expenses,
                'expected_in_hand' => $expected,
                'amount_confirmed' => $amountConfirmed,
                'technician_remarks' => $remarks,
                'closing_balance' => $expected,
                'status' => 'submitted',
                'force_closed' => $force,
                'submitted_at' => now(),
                'submitted_by' => $by->id,
            ]);

            // Lock the day's entries (FR-15.2).
            Payment::whereIn('id', $payments->pluck('id'))->update(['cash_close_id' => $close->id]);
            ExpenseClaim::whereIn('id', $claims->pluck('id'))->update(['cash_close_id' => $close->id]);
            CashAdvance::whereIn('id', $advanceRows->pluck('id'))->update(['cash_close_id' => $close->id]);
            Expense::whereIn('id', $officeRows->pluck('id'))->update(['cash_close_id' => $close->id]);

            // Verified closes with an undeposited balance are now carried into this close.
            CashClose::where('technician_id', $technician->id)->where('id', '!=', $close->id)
                ->where('status', 'verified')->update(['status' => 'closed']);

            if (! $force) {
                $declared = Money::format($amountConfirmed, $tenant->currency ?? 'INR');
                $mismatch = $amountConfirmed !== $close->dueFromTechnician() ? ' (expected '.Money::format($close->dueFromTechnician(), $tenant->currency ?? 'INR').')' : '';
                DB::afterCommit(fn () => app(NotificationService::class)->notifyRoles(['admin', 'accountant'], 'cash_close_submitted', 'Cash close to verify',
                    "{$technician->name} submitted {$declared} for ".CarbonImmutable::parse($date)->format('d M').$mismatch.'.', ['cash_close_id' => $close->id]));
            }

            return $close;
        });
    }

    /** FR-15.3: accountant verifies the physical amount; discrepancy needs a remark. */
    public function verify(CashClose $close, int $amountVerified, ?string $remarks, User $by): CashClose
    {
        return DB::transaction(function () use ($close, $amountVerified, $remarks, $by) {
            $close = CashClose::whereKey($close->id)->lockForUpdate()->firstOrFail();
            if ($close->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'This cash close is already '.$close->status.'.']);
            }
            // Reported on the counted amount, the field every verify screen (web and manager app) shows errors under.
            $this->assertClaimsDecided(ExpenseClaim::where('cash_close_id', $close->id)->whereColumn('amount', '>', 'wallet_amount')->lockForUpdate()->get(), Tenant::cached($close->tenant_id), 'amount_verified');
            // Against what is due, not a below-zero expected amount: counting nothing is not "extra" cash, which
            // would wipe out what the office owes the technician.
            $discrepancy = $amountVerified - $close->dueFromTechnician();
            if ($discrepancy !== 0 && blank($remarks)) {
                throw ValidationException::withMessages(['discrepancy_remarks' => 'A remark is required when there is a shortfall or excess.']);
            }

            $close->fill([
                'amount_verified' => $amountVerified,
                'discrepancy_amount' => $discrepancy,
                'discrepancy_remarks' => $remarks,
                'verified_by' => $by->id,
                'verified_at' => now(),
                'status' => 'verified',
            ]);
            $this->recalculate($close);

            return $close;
        });
    }

    /**
     * Undo a cash close made by mistake, as if it was never submitted: its receipts and expense claims are free
     * again, the cash taken into the office or bank for it comes out of the books, and the day is closed afresh.
     * Only the technician's latest close (a later one carries this one's cash), and not while a deposit sits in a
     * closed office day. The reason and what was removed go to the audit log.
     */
    public function revert(CashClose $close, string $reason, User $by): void
    {
        DB::transaction(function () use ($close, $reason) {
            User::whereKey($close->technician_id)->lockForUpdate()->first();
            $close = CashClose::whereKey($close->id)->with('deposits')->lockForUpdate()->firstOrFail();
            $latest = CashClose::where('technician_id', $close->technician_id)->orderByDesc('close_date')->orderByDesc('id')->first(['id', 'close_date']);
            if ($latest && $latest->id !== $close->id) {
                throw ValidationException::withMessages(['cash_close' => 'Revert the later handover of '.$latest->close_date->format('j M Y').' first: it carries this day’s cash.']);
            }
            // A financial year is closed on its handovers being settled.
            $tenant = Tenant::cached($close->tenant_id);
            foreach ([$close->close_date, ...$close->deposits->pluck('deposit_date')] as $day) {
                if (BookYears::isClosed($tenant, $day->toDateString())) {
                    throw ValidationException::withMessages(['cash_close' => BookYears::closedMessage($tenant, $day->toDateString())]);
                }
            }
            foreach ($close->deposits as $deposit) {
                // Office cash counted and locked for that day would no longer add up.
                if ($deposit->deposited_to === 'office') {
                    app(OfficeDayCloseService::class)->assertOpen($deposit->deposit_date->toDateString(), 'cash_close');
                }
            }

            Audit::log('cash_close.reverted', $close, [
                'reason' => $reason,
                'close_date' => $close->close_date->toDateString(),
                'status' => $close->status,
                'expected_in_hand' => $close->expected_in_hand,
                'amount_confirmed' => $close->amount_confirmed,
                'amount_verified' => $close->amount_verified,
                'deposits' => $close->deposits->map->only(['amount', 'deposited_to', 'reference_no', 'deposit_date'])->all(),
            ]);
            Payment::where('cash_close_id', $close->id)->update(['cash_close_id' => null]);
            ExpenseClaim::where('cash_close_id', $close->id)->update(['cash_close_id' => null]);
            CashAdvance::where('cash_close_id', $close->id)->update(['cash_close_id' => null]);
            Expense::where('cash_close_id', $close->id)->update(['cash_close_id' => null]);
            CashDeposit::where('cash_close_id', $close->id)->delete();
            $close->delete();

            // The close before it is the latest again: a checked one with cash still out is waiting for that cash once more.
            $previous = CashClose::where('technician_id', $close->technician_id)->orderByDesc('close_date')->orderByDesc('id')->lockForUpdate()->first();
            if ($previous && $previous->status === 'closed' && $previous->verified_at && $previous->closing_balance > 0) {
                $previous->update(['status' => 'verified']);
            }
        });
    }

    /** Record cash handed to the office / deposited to bank against the latest close. */
    public function deposit(CashClose $close, array $data, User $by): CashDeposit
    {
        return DB::transaction(function () use ($close, $data, $by) {
            $close = CashClose::whereKey($close->id)->lockForUpdate()->firstOrFail();
            $latest = CashClose::where('technician_id', $close->technician_id)->orderByDesc('close_date')->value('id');
            if ($latest !== $close->id) {
                throw ValidationException::withMessages(['cash_close' => 'Record deposits against the technician\'s latest cash close.']);
            }
            if ($close->status === 'closed') {
                throw ValidationException::withMessages(['cash_close' => 'This cash close is fully settled.']);
            }
            if ($data['amount'] > $close->closing_balance) {
                throw ValidationException::withMessages(['amount' => 'Deposit exceeds the cash in hand for this close.']);
            }

            $deposit = CashDeposit::create([
                'cash_close_id' => $close->id,
                'technician_id' => $close->technician_id,
                'amount' => $data['amount'],
                'deposited_to' => $data['deposited_to'],
                'reference_no' => $data['reference_no'] ?? null,
                'deposit_date' => $data['deposit_date'],
                'remarks' => $data['remarks'] ?? null,
                'recorded_by' => $by->id,
            ]);
            $this->recalculate($close);

            return $deposit;
        });
    }

    /**
     * Pay a technician what a checked close says the office owes them. The payment joins that close (as money paid
     * by the office), so the close reads settled instead of waiting for their next one to net it off.
     */
    public function payOwed(CashClose $close, array $data, User $by): CashAdvance
    {
        return DB::transaction(function () use ($close, $data, $by) {
            User::whereKey($close->technician_id)->lockForUpdate()->first();
            $close = CashClose::whereKey($close->id)->lockForUpdate()->firstOrFail();
            $latest = CashClose::where('technician_id', $close->technician_id)->orderByDesc('close_date')->orderByDesc('id')->value('id');
            if ($latest !== $close->id || ! $close->verified_at) {
                throw ValidationException::withMessages(['cash_close_id' => 'Only their latest checked handover can be settled here.']);
            }
            if ($close->closing_balance >= 0) {
                throw ValidationException::withMessages(['cash_close_id' => 'The office owes nothing on this handover.']);
            }
            if ($data['amount'] > -$close->closing_balance) {
                throw ValidationException::withMessages(['amount' => 'More than the '.Money::format(-$close->closing_balance, Tenant::cached($close->tenant_id)->currency ?? 'INR').' the office owes.']);
            }

            $payment = CashAdvance::create(['cash_close_id' => $close->id, 'technician_id' => $close->technician_id, 'given_by' => $by->id] + $data);
            $close->total_advances += $data['amount'];
            $close->expected_in_hand += $data['amount'];
            $this->recalculate($close);

            return $payment;
        });
    }

    /**
     * Running cash-in-hand ledger for a technician (FR-15.5). For the office ($approvedOnly) claims still waiting for
     * approval are left out.
     */
    public function ledger(User $technician, bool $approvedOnly = false): array
    {
        $entries = collect();
        $payments = Payment::where('collected_by', $technician->id)->where('status', 'success')
            ->whereIn('method', self::IN_HAND)->with('invoice:id,invoice_number')->get();
        foreach ($payments as $p) {
            $entries->push(['date' => $p->paid_at, 'type' => 'collection', 'description' => ucfirst($p->method).' · '.$p->invoice?->invoice_number.' · '.$p->receipt_number, 'amount' => $p->amount]);
        }
        foreach (CashClose::where('technician_id', $technician->id)->where('discrepancy_amount', '!=', 0)->get() as $c) {
            $entries->push(['date' => $c->verified_at, 'type' => 'discrepancy', 'description' => 'Discrepancy on '.$c->close_date->toDateString().': '.$c->discrepancy_remarks, 'amount' => $c->discrepancy_amount]);
        }
        $claims = $this->cashClaims()->where('user_id', $technician->id)->when($approvedOnly, fn ($q) => $q->where('status', 'approved'))
            ->with('category:id,name')->get();
        foreach ($claims as $c) {
            $entries->push(['date' => $c->created_at, 'type' => 'expense', 'description' => 'Expense · '.$c->category?->name.($c->status === 'pending' ? ' (pending approval)' : ''), 'amount' => -$c->cashPart()]);
        }
        foreach (CashAdvance::where('technician_id', $technician->id)->get() as $a) {
            $entries->push(['date' => $a->created_at, 'type' => 'advance', 'description' => 'Paid by the office'.($a->note ? ' · '.$a->note : ''), 'amount' => $a->amount]);
        }
        foreach ($this->officeExpenses()->where('user_id', $technician->id)->with('category:id,name')->get() as $e) {
            $entries->push(['date' => $e->created_at, 'type' => 'expense', 'description' => 'Expense · '.$e->category?->name, 'amount' => -$e->amount]);
        }
        foreach (CashDeposit::where('technician_id', $technician->id)->get() as $d) {
            $entries->push(['date' => $d->created_at, 'type' => 'deposit', 'description' => 'Deposited to '.$d->deposited_to.($d->reference_no ? ' · '.$d->reference_no : ''), 'amount' => -$d->amount]);
        }

        $balance = 0;
        $rows = $entries->sortBy('date')->values()->map(function ($e) use (&$balance) {
            $balance += $e['amount'];

            return $e + ['balance' => $balance];
        });

        return ['technician' => ['id' => $technician->id, 'name' => $technician->name], 'cash_in_hand' => $balance, 'entries' => $rows->reverse()->values()];
    }

    public function cashInHand(User $technician): int
    {
        return $this->cashInHandFor([$technician->id])[$technician->id];
    }

    /**
     * Cash each of these technicians is holding right now, in a fixed handful of queries however many
     * technicians there are: screens that list everyone would otherwise run several queries per person.
     *
     * @param  iterable<int>  $technicianIds
     * @return array<int, int> technician id => paise
     */
    public function cashInHandFor(iterable $technicianIds): array
    {
        $ids = collect($technicianIds)->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        // What earlier closes left with them: collections + discrepancies − expenses, less what they deposited since.
        $closes = CashClose::query()->whereIn('technician_id', $ids)->groupBy('technician_id')
            ->selectRaw('technician_id, SUM(total_cash_collected + total_cheque_collected + total_advances + discrepancy_amount - total_expenses) as carried')
            ->pluck('carried', 'technician_id');
        $deposited = CashDeposit::query()->whereIn('technician_id', $ids)->groupBy('technician_id')
            ->selectRaw('technician_id, SUM(amount) as total')->pluck('total', 'technician_id');
        // Collected and spent since their last close.
        $unclosed = Payment::query()->whereIn('collected_by', $ids)->where('status', 'success')->whereNull('cash_close_id')
            ->whereIn('method', self::IN_HAND)->where('paid_at', '<=', now()->addDay())
            ->groupBy('collected_by')->selectRaw('collected_by, SUM(amount) as total')->pluck('total', 'collected_by');
        $spent = $this->cashClaims()->whereIn('user_id', $ids)
            ->whereNull('cash_close_id')->groupBy('user_id')->selectRaw('user_id, SUM(amount - wallet_amount) as total')->pluck('total', 'user_id');
        $advanced = CashAdvance::query()->whereIn('technician_id', $ids)->whereNull('cash_close_id')
            ->groupBy('technician_id')->selectRaw('technician_id, SUM(amount) as total')->pluck('total', 'technician_id');

        $entered = $this->officeExpenses()->whereIn('user_id', $ids)->whereNull('cash_close_id')
            ->groupBy('user_id')->selectRaw('user_id, SUM(amount) as total')->pluck('total', 'user_id');

        return $ids->mapWithKeys(fn (int $id) => [
            $id => (int) ($closes[$id] ?? 0) - (int) ($deposited[$id] ?? 0) + (int) ($unclosed[$id] ?? 0) + (int) ($advanced[$id] ?? 0) - (int) ($entered[$id] ?? 0) - (int) ($spent[$id] ?? 0),
        ])->all();
    }

    /**
     * Cash each technician still holds by the office's books: an expense they claimed counts once it is approved, as
     * in the cash book. cashInHandFor() is what they can hand over: waiting claims are already off it.
     *
     * @param  iterable<int>  $technicianIds
     * @return array<int, int> technician id => paise
     */
    public function cashHeldFor(iterable $technicianIds): array
    {
        $held = $this->cashInHandFor($technicianIds);
        $waiting = $this->cashClaims()->whereIn('user_id', array_keys($held))->where('status', 'pending')
            ->groupBy('user_id')->selectRaw('user_id, SUM(amount - wallet_amount) as total')->pluck('total', 'user_id');
        foreach ($waiting as $id => $amount) {
            $held[$id] += (int) $amount;
        }

        return $held;
    }

    private function recalculate(CashClose $close): void
    {
        $close->total_deposited = (int) $close->deposits()->sum('amount');
        $close->closing_balance = $close->expected_in_hand + $close->discrepancy_amount - $close->total_deposited;
        // Settled: nothing left to take in, or a later close already carries the balance (it is taken in there).
        if ($close->status === 'verified' && ($close->closing_balance <= 0 || $this->hasLaterClose($close))) {
            $close->status = 'closed';
        }
        $close->save();
    }

    /** Cash still with the technician from previous closes (collections + discrepancies − expenses − deposits). */
    private function carryForward(User $technician): int
    {
        $closes = CashClose::where('technician_id', $technician->id);
        $collected = (int) (clone $closes)->sum(DB::raw('total_cash_collected + total_cheque_collected + total_advances'));
        $discrepancy = (int) (clone $closes)->sum('discrepancy_amount');
        $expenses = (int) (clone $closes)->sum('total_expenses');
        $deposited = (int) CashDeposit::where('technician_id', $technician->id)->sum('amount');

        return $collected + $discrepancy - $expenses - $deposited;
    }

    /** The office takes in cash only once every claim deducted from it is approved or rejected. */
    private function assertClaimsDecided(Collection $claims, Tenant $tenant, string $field): void
    {
        $pending = $claims->where('status', 'pending');
        if ($pending->isEmpty()) {
            return;
        }
        $total = Money::format(self::cashSum($pending), $tenant->currency ?? 'INR');
        $what = $pending->count() === 1 ? 'An expense claim' : $pending->count().' expense claims';

        throw ValidationException::withMessages([$field => "{$what} of {$total} paid from this cash ".($pending->count() === 1 ? 'is' : 'are').' waiting for approval. Approve or reject first.']);
    }

    /** Advances given up to $date that no close has taken in yet. */
    private function unclosedAdvances(User $technician, string $date): Builder
    {
        return CashAdvance::query()->where('technician_id', $technician->id)->whereNull('cash_close_id')->whereDate('given_on', '<=', $date);
    }

    /**
     * Expenses the office entered for a technician, of any category (not those from a claim or a payslip): paid out
     * of their cash, so they come off what they hand over, like a claim.
     */
    private function officeExpenses(): Builder
    {
        return Expense::query()->where('on_balance', true)
            ->whereIn('user_id', User::inTenant()->technicians()->select('id'))
            ->whereNotIn('id', ExpenseClaim::query()->whereNotNull('expense_id')->select('expense_id'))
            ->whereNotIn('id', Payslip::query()->whereNotNull('expense_id')->select('expense_id'));
    }

    private function unclosedOfficeExpenses(User $technician, string $date): Builder
    {
        return $this->officeExpenses()->where('user_id', $technician->id)->whereNull('cash_close_id')->whereDate('expense_date', '<=', $date);
    }

    /**
     * Claims paid out of the technician's cash: those paid from cash in hand (until rejected), and those paid from
     * their own money once approved, which the office reimburses out of what they hand over. Not those their office
     * wallet pays in full; of one it pays in part, only cashPart() counts.
     */
    private function cashClaims(): Builder
    {
        return ExpenseClaim::query()->whereColumn('amount', '>', 'wallet_amount')->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('paid_from', 'cash_in_hand')->where('status', '!=', 'rejected'))
            ->orWhere(fn ($q) => $q->where('paid_from', 'own_money')->where('status', 'approved')));
    }

    private static function cashSum(Collection $claims): int
    {
        return (int) $claims->sum(fn (ExpenseClaim $c) => $c->cashPart());
    }

    /** Cash claims not yet in a close (up to $date if given). */
    private function unclosedClaims(User $technician, ?string $date): Builder
    {
        return $this->cashClaims()
            ->where('user_id', $technician->id)
            ->whereNull('cash_close_id')
            ->when($date, fn ($q) => $q->whereDate('claim_date', '<=', $date));
    }

    private function unclosedPayments(User $technician, CarbonImmutable|\DateTimeInterface $until): Builder
    {
        return Payment::query()
            ->where('collected_by', $technician->id)
            ->where('status', 'success')
            ->whereNull('cash_close_id')
            ->whereIn('method', [...self::IN_HAND, ...self::DIGITAL])
            ->where('paid_at', '<=', $until);
    }

    /**
     * Local dates before $date that still have unclosed collections (FR-15.4). A date up to the last
     * hand-over can't be closed again: money taken after it went in simply goes on the next one.
     */
    private function pendingDatesBefore(User $technician, Tenant $tenant, string $date): array
    {
        $start = CarbonImmutable::parse($date, $tenant->timezone)->startOfDay()->utc();

        $last = CashClose::where('technician_id', $technician->id)->max('close_date');
        $closedTo = $last ? CarbonImmutable::parse($last)->toDateString() : null;

        return $this->unclosedPayments($technician, $start->subSecond())->pluck('paid_at')
            ->map(fn ($d) => $d->timezone($tenant->timezone)->toDateString())
            ->when($closedTo, fn ($dates) => $dates->filter(fn (string $d) => $d > $closedTo))
            ->unique()->sort()->values()->all();
    }

    /** Credit sales closed on the tenant-local date (shown for information, never in the close). */
    private function creditTotal(User $technician, Tenant $tenant, string $date): int
    {
        $start = CarbonImmutable::parse($date, $tenant->timezone)->startOfDay()->utc();

        return (int) JobVisit::where('technician_id', $technician->id)->where('payment_method', 'credit')
            ->whereBetween('end_time', [$start, $this->endOfDay($tenant, $date)])->sum('total_charge');
    }

    private function endOfDay(Tenant $tenant, string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, $tenant->timezone)->endOfDay()->utc();
    }
}
