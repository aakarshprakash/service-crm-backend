<?php

namespace App\Services;

use App\Models\CashClose;
use App\Models\Expense;
use App\Models\ExpenseClaim;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\ImageOptimizer;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Field expense claims: staff submit what they spent (with a receipt photo), the office
 * approves or rejects. Approval books a real Expense. Claims paid from the
 * technician's cash in hand are deducted at the daily cash close (CashCloseService).
 */
class ExpenseClaimService
{
    public function __construct(private NotificationService $notifications) {}

    public function submit(User $user, array $data): ExpenseClaim
    {
        $claim = DB::transaction(function () use ($user, $data) {
            if ($data['paid_from'] === 'cash_in_hand') {
                $this->assertCashHeld($user, $data['claim_date'], (int) $data['amount']);
            }

            return ExpenseClaim::create([
                'user_id' => $user->id,
                'job_id' => $data['job_id'] ?? null,
                'expense_category_id' => $data['expense_category_id'],
                'claim_date' => $data['claim_date'],
                'amount' => $data['amount'],
                'paid_from' => $data['paid_from'],
                'description' => $data['description'] ?? null,
                'status' => 'pending',
            ]);
        });

        DB::afterCommit(function () use ($claim, $user) {
            $claim->load('category:id,name');
            $this->notifications->notifyRoles(['admin', 'accountant'], 'expense_claim', 'Expense claim',
                "{$user->name} · {$this->money($claim)} · {$claim->category?->name}", ['expense_claim_id' => $claim->id]);
        });

        return $claim;
    }

    /** "Collected cash" can't be more than the technician holds. Runs inside the saving transaction. */
    private function assertCashHeld(User $user, string $date, int $amount): void
    {
        // The same lock a cash close takes, so two saves can't spend the same cash.
        User::whereKey($user->id)->lockForUpdate()->first();
        $this->assertWithin($user, $amount, app(CashCloseService::class)->spendableCash($user, $date));
    }

    private function assertWithin(User $user, int $amount, int $available): void
    {
        if ($amount <= max(0, $available)) {
            return;
        }
        $money = Money::format(max(0, $available), Tenant::cached($user->tenant_id)->currency ?? 'INR');

        throw ValidationException::withMessages(['paid_from' => "Only {$money} of collected cash is available for this. Choose “My own money”."]);
    }

    /**
     * The office corrects a claim that is still waiting for a decision. One already deducted in a submitted cash
     * close moves that close's expected cash with it; switching it to own money takes it out of the close.
     */
    public function edit(ExpenseClaim $claim, array $data): ExpenseClaim
    {
        $claim = DB::transaction(function () use ($claim, $data) {
            // Same lock order as a cash close: the technician first.
            $user = User::whereKey($claim->user_id)->lockForUpdate()->firstOrFail();
            $claim = ExpenseClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $this->ensurePending($claim);
            $before = $this->snapshot($claim);
            $fromCash = $data['paid_from'] === 'cash_in_hand';
            $amount = (int) $data['amount'];
            $deducted = $claim->paid_from === 'cash_in_hand' ? $claim->amount : 0;
            $extra = ($fromCash ? $amount : 0) - $deducted;
            $moved = $data['claim_date'] !== $before['claim_date'];
            $close = $claim->cash_close_id ? CashClose::whereKey($claim->cash_close_id)->lockForUpdate()->firstOrFail() : null;

            if ($close) {
                $day = $close->close_date->format('d M Y');
                if ($close->status !== 'submitted' && ($extra !== 0 || $moved)) {
                    throw ValidationException::withMessages(['claim' => "This expense was settled in the verified cash close of {$day}. Its amount, date and “paid from” can no longer change."]);
                }
                if ($data['claim_date'] > $close->close_date->toDateString()) {
                    throw ValidationException::withMessages(['claim_date' => "This expense is in the cash close of {$day}, so its date can’t be later."]);
                }
                if ($extra > 0) {
                    $available = min($close->expected_in_hand, app(CashCloseService::class)->cashInHand($user));
                    $this->assertWithin($user, $amount, $deducted + max(0, $available));
                }
                if ($extra !== 0) {
                    $close->total_expenses += $extra;
                    $close->expected_in_hand -= $extra;
                    $close->closing_balance = $close->expected_in_hand + $close->discrepancy_amount - $close->total_deposited;
                    $close->save();
                }
            } elseif ($fromCash && ($extra > 0 || $moved)) {
                // Release what this claim already holds, so it isn't counted against itself (rolled back if refused).
                $claim->update(['paid_from' => 'own_money']);
                $this->assertCashHeld($user, $data['claim_date'], $amount);
            }

            $claim->update([
                'expense_category_id' => $data['expense_category_id'],
                'claim_date' => $data['claim_date'],
                'amount' => $amount,
                'paid_from' => $data['paid_from'],
                'description' => $data['description'] ?? null,
                'cash_close_id' => $fromCash ? $claim->cash_close_id : null,
            ]);
            Audit::log('expense_claim.edited', $claim, ['before' => $before, 'after' => $this->snapshot($claim)]);

            return $claim;
        });

        $user = User::find($claim->user_id);
        if ($user) {
            $claim->load('category:id,name');
            $this->notifications->notifyUser($user, 'expense_claim_decided', 'Expense claim changed by the office',
                $this->money($claim).' · '.$claim->category?->name.' · '.($claim->paid_from === 'cash_in_hand' ? 'from collected cash' : 'own money'),
                ['expense_claim_id' => $claim->id]);
        }

        return $claim;
    }

    private function snapshot(ExpenseClaim $claim): array
    {
        return ['claim_date' => $claim->claim_date->toDateString()]
            + $claim->only(['expense_category_id', 'amount', 'paid_from', 'description', 'cash_close_id']);
    }

    public function attachReceipt(ExpenseClaim $claim, UploadedFile $file): ExpenseClaim
    {
        $this->ensurePending($claim);
        $dir = "tenants/{$claim->tenant_id}/expense-claims";
        $optimized = ImageOptimizer::shrink($file->getRealPath());
        if ($optimized) {
            $path = $dir.'/'.Str::uuid().'.'.$optimized[1];
            Storage::disk('private')->put($path, $optimized[0]);
        } else {
            $path = $file->storeAs($dir, Str::uuid().'.'.($file->guessExtension() ?: 'jpg'), 'private');
        }
        if ($claim->receipt_path) {
            Storage::disk('private')->delete($claim->receipt_path);
        }
        $claim->update(['receipt_path' => $path]);

        return $claim;
    }

    /** $method is how the office reimbursed an own-money claim (cash in hand claims are cash). */
    public function approve(ExpenseClaim $claim, User $by, ?string $method, ?string $note): ExpenseClaim
    {
        $claim = DB::transaction(function () use ($claim, $by, $method, $note) {
            $claim = ExpenseClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $this->ensurePending($claim);
            if ($claim->paid_from === 'own_money' && ! in_array($method, Expense::METHODS, true)) {
                throw ValidationException::withMessages(['payment_method' => 'Select how the amount was reimbursed.']);
            }
            $claim->loadMissing(['user:id,name,branch_id', 'job:id,crm_call_id']);

            // A claim from a day the office has since closed is booked on the first open day instead.
            $date = app(OfficeDayCloseService::class)->firstOpenDate($claim->claim_date->toDateString());
            if ($date === null) {
                throw ValidationException::withMessages(['claim' => 'Today’s office day is closed, so this expense can’t be booked. An admin can reopen it, or approve the claim tomorrow.']);
            }

            $expense = Expense::create([
                'expense_date' => $date,
                'expense_category_id' => $claim->expense_category_id,
                'amount' => $claim->amount,
                'payment_method' => $claim->paid_from === 'cash_in_hand' ? 'cash' : $method,
                'paid_to' => $claim->user?->name,
                'description' => mb_substr(trim('Claim #'.$claim->id.($claim->job ? ' · '.$claim->job->crm_call_id : '').' · '.($claim->description ?? '')), 0, 500),
                'branch_id' => $claim->user?->branch_id,
                'user_id' => $claim->user_id,
                'created_by' => $by->id,
            ]);
            $claim->update([
                'status' => 'approved',
                'expense_id' => $expense->id,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            return $claim;
        });
        $this->notifyDecision($claim);

        return $claim;
    }

    public function reject(ExpenseClaim $claim, User $by, string $note): ExpenseClaim
    {
        $claim = DB::transaction(function () use ($claim, $by, $note) {
            $claim = ExpenseClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $this->ensurePending($claim);

            // Already deducted in a cash close: put the amount back into what the technician owes.
            if ($claim->cash_close_id) {
                $close = CashClose::whereKey($claim->cash_close_id)->lockForUpdate()->firstOrFail();
                if ($close->status !== 'submitted') {
                    throw ValidationException::withMessages([
                        'claim' => 'This expense was settled in the verified cash close of '.$close->close_date->format('d M Y').'. Record the difference on the technician\'s cash instead.',
                    ]);
                }
                $close->total_expenses -= $claim->amount;
                $close->expected_in_hand += $claim->amount;
                $close->closing_balance = $close->expected_in_hand + $close->discrepancy_amount - $close->total_deposited;
                $close->save();
            }
            $claim->update(['status' => 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);

            return $claim;
        });
        $this->notifyDecision($claim);

        return $claim;
    }

    /**
     * Undo an approval: the expense it booked is removed and the claim waits for a decision again. A cash
     * claim stays deducted from the technician's cash (pending and approved claims both are), so their
     * cash doesn't move. Refused while the booked expense sits in a closed office day.
     */
    public function revert(ExpenseClaim $claim, string $reason): ExpenseClaim
    {
        $claim = DB::transaction(function () use ($claim, $reason) {
            $claim = ExpenseClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if ($claim->status !== 'approved') {
                throw ValidationException::withMessages(['claim' => 'Only an approved expense claim can be reverted.']);
            }
            $expense = $claim->expense_id ? Expense::find($claim->expense_id) : null;
            if ($expense) {
                app(OfficeDayCloseService::class)->assertOpen($expense->expense_date->toDateString(), 'claim');
            }

            Audit::log('expense_claim.reverted', $claim, [
                'reason' => $reason,
                'amount' => $claim->amount,
                'decided_by' => $claim->decided_by,
                'expense_id' => $claim->expense_id,
                'expense_date' => $expense?->expense_date->toDateString(),
            ]);
            $claim->update(['status' => 'pending', 'expense_id' => null, 'decided_by' => null, 'decided_at' => null, 'decision_note' => null]);
            $expense?->delete();

            return $claim;
        });

        $user = User::find($claim->user_id);
        if ($user) {
            $claim->loadMissing('category:id,name');
            $this->notifications->notifyUser($user, 'expense_claim_decided', 'Expense claim reopened',
                $this->money($claim).' · '.$claim->category?->name.' · back for approval', ['expense_claim_id' => $claim->id]);
        }

        return $claim;
    }

    /** The claimant may withdraw a pending claim that isn't part of a cash close yet. */
    public function withdraw(ExpenseClaim $claim): void
    {
        $this->ensurePending($claim);
        if ($claim->cash_close_id) {
            throw ValidationException::withMessages(['claim' => 'This expense is part of a submitted cash close and can no longer be removed.']);
        }
        if ($claim->receipt_path) {
            Storage::disk('private')->delete($claim->receipt_path);
        }
        $claim->delete();
    }

    private function ensurePending(ExpenseClaim $claim): void
    {
        if ($claim->status !== 'pending') {
            throw ValidationException::withMessages(['claim' => 'This expense claim has already been '.$claim->status.'.']);
        }
    }

    private function notifyDecision(ExpenseClaim $claim): void
    {
        $claim->loadMissing('category:id,name');
        // A full user record (the claim may hold a partially loaded one).
        $user = User::find($claim->user_id);
        if (! $user) {
            return;
        }
        $approved = $claim->status === 'approved';
        $this->notifications->notifyUser($user, 'expense_claim_decided', 'Expense claim '.$claim->status,
            $this->money($claim).' · '.$claim->category?->name.($approved ? '' : ($claim->decision_note ? ' · '.$claim->decision_note : '')),
            ['expense_claim_id' => $claim->id]);
    }

    private function money(ExpenseClaim $claim): string
    {
        return Money::format($claim->amount, Tenant::find($claim->tenant_id)?->currency ?? 'INR');
    }
}
