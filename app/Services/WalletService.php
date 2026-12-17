<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\ExpenseClaim;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WalletEntry;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The office wallet of a technician: money given to them only to spend on job expenses.
 *
 * It never touches the daily cash close. Their expense claims are paid from it first, and only what it can't cover
 * comes off the cash they hand over. Every claim still needs approval: while one waits, its wallet part is held so
 * a second claim can't use the same money; approving spends it, rejecting or deleting the claim frees it.
 *
 *  balance   = top-ups − returns − wallet part of approved claims (what they physically hold)
 *  available = balance − wallet part of claims waiting for approval
 *
 * The money stays the company's cash until a claim is approved, like cash a technician has collected.
 */
class WalletService
{
    public function __construct(private NotificationService $notifications) {}

    /**
     * Each technician's wallet, in two queries however many there are. Someone who never had one is left out.
     *
     * @param  iterable<int>|null  $technicianIds  null: everyone in the company
     * @return array<int, array{balance: int, held: int, available: int}>
     */
    public function balances(?iterable $technicianIds = null): array
    {
        $ids = $technicianIds === null ? null : collect($technicianIds)->values();
        $given = WalletEntry::query()->when($ids !== null, fn ($q) => $q->whereIn('technician_id', $ids))->groupBy('technician_id')
            ->selectRaw("technician_id, SUM(CASE WHEN type = 'topup' THEN amount ELSE -amount END) as total")->pluck('total', 'technician_id');
        if ($given->isEmpty()) {
            return [];
        }
        $used = ExpenseClaim::query()->where('wallet_amount', '>', 0)->whereIn('user_id', $given->keys())->groupBy('user_id')
            ->selectRaw("user_id, SUM(CASE WHEN status = 'approved' THEN wallet_amount ELSE 0 END) as spent, SUM(CASE WHEN status = 'pending' THEN wallet_amount ELSE 0 END) as held")
            ->toBase()->get()->keyBy('user_id');

        return $given->map(function ($total, $id) use ($used) {
            $balance = (int) $total - (int) ($used->get($id)?->spent ?? 0);
            $held = (int) ($used->get($id)?->held ?? 0);

            return ['balance' => $balance, 'held' => $held, 'available' => $balance - $held];
        })->all();
    }

    /** One technician's wallet, or null if they never had one. */
    public function balance(int $technicianId): ?array
    {
        return $this->balances([$technicianId])[$technicianId] ?? null;
    }

    /** Company cash sitting in wallets. */
    public function total(): int
    {
        return (int) array_sum(array_column($this->balances(), 'balance'));
    }

    /**
     * How much of an expense the wallet pays. Call with the technician's row locked, so two claims at the same
     * moment can't both take the same money. $ownHold is what this claim already holds, when it is being changed.
     */
    public function cover(User $user, string $paidFrom, int $amount, int $ownHold = 0): int
    {
        if ($user->role !== Role::Technician || $paidFrom !== 'cash_in_hand') {
            return 0;
        }
        $available = ($this->balance($user->id)['available'] ?? 0) + $ownHold;

        return max(0, min($amount, $available));
    }

    /** The office puts money in, or the technician gives some back. */
    public function record(User $technician, array $data, User $by): WalletEntry
    {
        $entry = DB::transaction(function () use ($technician, $data, $by) {
            User::whereKey($technician->id)->lockForUpdate()->first();
            if ($data['type'] === 'return') {
                $this->assertFree($technician, $data['amount'], 'amount');
            }

            return WalletEntry::create($data + ['technician_id' => $technician->id, 'recorded_by' => $by->id]);
        });

        $topup = $entry->isTopup();
        $left = $this->balance($technician->id)['available'] ?? 0;
        $this->notifications->notifyUser($technician, 'wallet_updated', $topup ? 'Money added to your wallet' : 'Wallet money returned',
            $this->money($technician, $entry->amount).($topup ? ' added' : ' given back').' · '.$this->money($technician, $left).' available for expenses',
            ['wallet_entry_id' => $entry->id]);

        return $entry;
    }

    /** Remove an entry made by mistake. A top-up can't go once its money is spent, or held by a claim. */
    public function remove(WalletEntry $entry): void
    {
        DB::transaction(function () use ($entry) {
            $technician = User::whereKey($entry->technician_id)->lockForUpdate()->firstOrFail();
            if ($entry->isTopup()) {
                $this->assertFree($technician, $entry->amount, 'wallet');
            }
            Audit::log('wallet_entry.deleted', $entry, $entry->only(['technician_id', 'type', 'amount', 'method', 'note']) + ['entry_date' => $entry->entry_date->toDateString()]);
            $entry->delete();
        });
    }

    private function assertFree(User $technician, int $amount, string $field): void
    {
        $wallet = $this->balance($technician->id) ?? ['available' => 0, 'held' => 0];
        if ($amount > $wallet['available']) {
            throw ValidationException::withMessages([$field => 'Only '.$this->money($technician, max(0, $wallet['available'])).' is free in this wallet'
                .($wallet['held'] ? ': '.$this->money($technician, $wallet['held']).' is held for expenses waiting for approval.' : '.')]);
        }
    }

    /**
     * The wallet on one day, shown with that day's cash close for information: it is never part of the hand-over.
     * Null for a technician who never had a wallet.
     */
    public function day(User $technician, string $date): ?array
    {
        $now = $this->balance($technician->id);
        if (! $now) {
            return null;
        }
        $until = collect($this->rows($technician))->filter(fn ($r) => $r['date'] <= $date);
        $today = $until->where('date', $date)->values();
        $sum = fn ($rows, string $type) => (int) $rows->where('type', $type)->where('status', '!=', 'pending')->sum('amount');
        [$added, $returned, $spent] = [$sum($today, 'topup'), $sum($today, 'return'), $sum($today, 'expense')];
        $closing = $sum($until, 'topup') - $sum($until, 'return') - $sum($until, 'expense');

        return [
            'opening' => $closing - $added + $returned + $spent,
            'added' => $added,
            'returned' => $returned,
            'spent' => $spent,
            'closing' => $closing,
            // Waiting for approval up to this day: still in the closing figure, but already promised.
            'held' => (int) $until->where('status', 'pending')->sum('amount'),
            'rows' => $today->all(),
            'now' => $now,
        ];
    }

    /** Every entry, newest first, with the balance after it. Claims waiting are listed but change no balance yet. */
    public function statement(User $technician): array
    {
        $balance = 0;
        $rows = array_map(function (array $r) use (&$balance) {
            if ($r['status'] !== 'pending') {
                $balance += $r['type'] === 'topup' ? $r['amount'] : -$r['amount'];
            }

            return $r + ['balance' => $balance];
        }, $this->rows($technician));

        return [
            'technician' => ['id' => $technician->id, 'name' => $technician->name],
            'wallet' => $this->balance($technician->id) ?? ['balance' => 0, 'held' => 0, 'available' => 0],
            'entries' => array_reverse($rows),
        ];
    }

    /** Everything that moved a technician's wallet, oldest first: money in, money back, and expenses paid from it. */
    private function rows(User $technician): array
    {
        $entries = WalletEntry::where('technician_id', $technician->id)->with('recorder:id,name')->get()->toBase()->map(fn (WalletEntry $e) => [
            'key' => "entry-{$e->id}", 'id' => $e->id, 'type' => $e->type, 'status' => null,
            'date' => $e->entry_date->toDateString(), 'at' => $e->created_at?->toIso8601String(),
            'amount' => $e->amount, 'claim_amount' => null, 'method' => $e->method, 'reference_no' => $e->reference_no,
            'category' => null, 'note' => $e->note, 'by' => $e->recorder?->name, 'call_id' => null,
        ]);
        $claims = ExpenseClaim::where('user_id', $technician->id)->where('wallet_amount', '>', 0)->where('status', '!=', 'rejected')
            ->with(['category:id,name', 'job:id,crm_call_id', 'decider:id,name'])->get()->toBase()->map(fn (ExpenseClaim $c) => [
                'key' => "claim-{$c->id}", 'id' => $c->id, 'type' => 'expense', 'status' => $c->status,
                'date' => ($c->wallet_on ?? $c->claim_date)->toDateString(), 'at' => $c->created_at?->toIso8601String(),
                'amount' => $c->wallet_amount, 'claim_amount' => $c->amount, 'method' => null, 'reference_no' => null,
                'category' => $c->category?->name, 'note' => $c->description, 'by' => $c->decider?->name, 'call_id' => $c->job?->crm_call_id,
            ]);

        // On the same day money comes in before it is spent, so the running balance doesn't dip below zero.
        return $entries->concat($claims)
            ->sortBy(fn ($r) => [$r['date'], $r['type'] === 'topup' ? 0 : 1, $r['at'], $r['id']])->values()->all();
    }

    private function money(User $technician, int $minor): string
    {
        return Money::format($minor, Tenant::cached($technician->tenant_id)?->currency ?? 'INR');
    }
}
