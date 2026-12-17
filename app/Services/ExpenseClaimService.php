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
 * technician's cash in hand are deducted at the daily cash close (CashCloseService), except the part their
 * office wallet pays (WalletService), which is worked out when the claim is made.
 */
class ExpenseClaimService
{
    public function __construct(private NotificationService $notifications, private WalletService $wallet) {}

    public function submit(User $user, array $data): ExpenseClaim
    {
        // A technician's expense can be more than they hold: the office then owes them the difference.
        $claim = DB::transaction(function () use ($user, $data) {
            User::whereKey($user->id)->lockForUpdate()->first();

            return ExpenseClaim::create($this->fromWallet($user, $data['paid_from'], (int) $data['amount']) + [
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
                "{$user->name} · {$this->money($claim)} · {$claim->category?->name}".$this->walletNote($claim), ['expense_claim_id' => $claim->id]);
        });

        return $claim;
    }

    /**
     * The office corrects a claim that is still waiting for a decision. One already deducted in a submitted cash
     * close moves that close's expected cash with it.
     */
    public function edit(ExpenseClaim $claim, array $data): ExpenseClaim
    {
        $claim = DB::transaction(function () use ($claim, $data) {
            // Same lock order as a cash close: the technician first.
            $user = User::whereKey($claim->user_id)->lockForUpdate()->firstOrFail();
            $claim = ExpenseClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $this->ensurePending($claim);
            $before = $this->snapshot($claim);
            $fromCash = $claim->paid_from === 'cash_in_hand';
            $amount = (int) $data['amount'];
            // The split with the wallet stays as it was unless the amount changes; then the wallet pays first again.
            $changed = $amount !== $claim->amount;
            $wallet = $changed ? $this->fromWallet($user, $claim->paid_from, $amount, $claim) : [];
            $cashPart = $amount - ($wallet['wallet_amount'] ?? $claim->wallet_amount);
            $extra = $fromCash ? $cashPart - $claim->cashPart() : 0;
            $moved = $data['claim_date'] !== $before['claim_date'];
            $close = $claim->cash_close_id ? CashClose::whereKey($claim->cash_close_id)->lockForUpdate()->firstOrFail() : null;

            if ($close) {
                $day = $close->close_date->format('d M Y');
                if ($close->status !== 'submitted' && (($fromCash && $changed) || $moved)) {
                    throw ValidationException::withMessages(['claim' => "This expense was settled in the verified cash close of {$day}. Its amount and date can no longer change."]);
                }
                if ($data['claim_date'] > $close->close_date->toDateString()) {
                    throw ValidationException::withMessages(['claim_date' => "This expense is in the cash close of {$day}, so its date can’t be later."]);
                }
                if ($extra !== 0) {
                    $close->total_expenses += $extra;
                    $close->expected_in_hand -= $extra;
                    $close->closing_balance = $close->expected_in_hand + $close->discrepancy_amount - $close->total_deposited;
                    $close->save();
                }
            }

            $claim->update($wallet + [
                'expense_category_id' => $data['expense_category_id'],
                'claim_date' => $data['claim_date'],
                'amount' => $amount,
                'description' => $data['description'] ?? null,
                // Now paid entirely from the wallet: it is no longer part of that handover.
                'cash_close_id' => $cashPart > 0 ? $claim->cash_close_id : null,
            ]);
            Audit::log('expense_claim.edited', $claim, ['before' => $before, 'after' => $this->snapshot($claim)]);

            return $claim;
        });

        $user = User::find($claim->user_id);
        if ($user) {
            $claim->load('category:id,name');
            $this->notifications->notifyUser($user, 'expense_claim_decided', 'Expense claim changed by the office',
                $this->money($claim).' · '.$claim->category?->name,
                ['expense_claim_id' => $claim->id]);
        }

        return $claim;
    }

    /**
     * The claimant's own correction before the office decides. A claim already in a submitted cash close is the
     * office's to change (it moves that close's cash), so it is refused here, like withdrawing it.
     */
    public function editMine(ExpenseClaim $claim, array $data): ExpenseClaim
    {
        return DB::transaction(function () use ($claim, $data) {
            $user = User::whereKey($claim->user_id)->lockForUpdate()->firstOrFail();
            $claim = ExpenseClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $this->ensurePending($claim);
            if ($claim->cash_close_id) {
                throw ValidationException::withMessages(['claim' => 'This expense is part of a submitted cash close. Ask the office to correct it.']);
            }
            $before = $this->snapshot($claim);
            $amount = (int) $data['amount'];
            $wallet = $amount !== $claim->amount ? $this->fromWallet($user, $claim->paid_from, $amount, $claim) : [];
            $claim->update($wallet + [
                'expense_category_id' => $data['expense_category_id'],
                'claim_date' => $data['claim_date'],
                'amount' => $amount,
                'job_id' => $data['job_id'] ?? null,
                'description' => $data['description'] ?? null,
            ]);
            Audit::log('expense_claim.edited_by_claimant', $claim, ['before' => $before, 'after' => $this->snapshot($claim)]);

            return $claim;
        });
    }

    /**
     * What the technician's wallet pays of this amount, as the claim's own columns. $claim is the one being changed:
     * what it already holds is free to use again.
     *
     * @return array{wallet_amount: int, wallet_on: ?string}
     */
    private function fromWallet(User $user, string $paidFrom, int $amount, ?ExpenseClaim $claim = null): array
    {
        $covered = $this->wallet->cover($user, $paidFrom, $amount, (int) $claim?->wallet_amount);

        return [
            'wallet_amount' => $covered,
            'wallet_on' => $covered ? now(Tenant::cached($user->tenant_id)->timezone)->toDateString() : null,
        ];
    }

    private function snapshot(ExpenseClaim $claim): array
    {
        return ['claim_date' => $claim->claim_date->toDateString()]
            + $claim->only(['expense_category_id', 'amount', 'wallet_amount', 'paid_from', 'description', 'cash_close_id']);
    }

    /**
     * The office records a technician's spending as an approved claim. It can go straight onto a handover that is
     * still waiting to be checked; otherwise it comes off the next one.
     */
    public function recordForStaff(User $staff, array $data, User $by): ExpenseClaim
    {
        return DB::transaction(function () use ($staff, $data, $by) {
            User::whereKey($staff->id)->lockForUpdate()->first();
            $close = null;
            if ($data['paid_from'] === 'cash_in_hand' && ! empty($data['cash_close_id'])) {
                $close = CashClose::where('technician_id', $staff->id)->whereKey($data['cash_close_id'])->lockForUpdate()->first();
                $latest = CashClose::where('technician_id', $staff->id)->orderByDesc('close_date')->orderByDesc('id')->value('id');
                if (! $close || $close->status !== 'submitted' || $close->id !== $latest) {
                    throw ValidationException::withMessages(['claim' => 'This handover can no longer be changed. Refresh and try again.']);
                }
                if ($data['claim_date'] > $close->close_date->toDateString()) {
                    throw ValidationException::withMessages(['claim_date' => 'Pick a date on or before '.$close->close_date->format('j M Y').', the day of this handover.']);
                }
            }

            $wallet = $this->fromWallet($staff, $data['paid_from'], (int) $data['amount']);
            if ($wallet['wallet_amount'] === (int) $data['amount']) {
                $close = null; // Paid entirely from the wallet: it doesn't touch the handover.
            }
            $claim = ExpenseClaim::create($wallet + [
                'user_id' => $staff->id,
                'expense_category_id' => $data['expense_category_id'],
                'claim_date' => $data['claim_date'],
                'amount' => $data['amount'],
                'paid_from' => $data['paid_from'],
                'paid_by' => $data['paid_by'] ?? null,
                'description' => $data['description'] ?? null,
                'status' => 'pending',
                'cash_close_id' => $close?->id,
            ]);
            if ($close) {
                $close->total_expenses += $claim->cashPart();
                $close->expected_in_hand -= $claim->cashPart();
                $close->closing_balance = $close->expected_in_hand + $close->discrepancy_amount - $close->total_deposited;
                $close->save();
            }
            Audit::log('expense_claim.added_by_office', $claim, ['technician_id' => $staff->id, 'amount' => $claim->amount, 'wallet_amount' => $claim->wallet_amount, 'paid_from' => $claim->paid_from]);

            return $this->approve($claim, $by, $data['payment_method'] ?? null, null);
        });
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

    /**
     * A technician's claim goes on their balance with the company (booked as cash: they paid out of the company's
     * money they hold, or the office now owes it to them). Anyone else's is paid back by $method.
     */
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
                $close->total_expenses -= $claim->cashPart();
                $close->expected_in_hand += $claim->cashPart();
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
            $this->money($claim).' · '.$claim->category?->name.($approved ? $this->walletNote($claim) : ($claim->decision_note ? ' · '.$claim->decision_note : '')),
            ['expense_claim_id' => $claim->id]);
    }

    /** " · ₹270 from wallet", for a notice about a claim the wallet pays, fully or in part. */
    private function walletNote(ExpenseClaim $claim): string
    {
        return $claim->wallet_amount ? ' · '.$this->money($claim, $claim->wallet_amount).' from wallet' : '';
    }

    private function money(ExpenseClaim $claim, ?int $amount = null): string
    {
        return Money::format($amount ?? $claim->amount, Tenant::find($claim->tenant_id)?->currency ?? 'INR');
    }
}
