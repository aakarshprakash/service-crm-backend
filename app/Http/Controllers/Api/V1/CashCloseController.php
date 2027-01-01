<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\CashClose;
use App\Models\User;
use App\Services\CashCloseService;
use App\Services\WalletService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Accounts module – daily cash close (§5.15, §8.2 "Accounts").
 */
class CashCloseController extends Controller
{
    public function __construct(private CashCloseService $cash) {}

    /** FR-15.1 summary. Technicians see their own; accountants pick a technician. */
    public function summary(Request $request): JsonResponse
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'technician_id' => ['nullable', 'integer']]);
        $technician = $this->technician($request);
        $date = $request->input('date', now(app(TenantContext::class)->tenant()->timezone)->toDateString());

        return $this->ok($this->cash->summary($technician, $date));
    }

    /** FR-15.2 technician submits; FR-15.4 admin may force-close for a technician. */
    public function submit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'amount_confirmed' => ['required', 'integer', 'min:0', 'max:100000000'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'technician_id' => ['nullable', 'integer'],
        ]);
        $user = $request->user();
        if (! $user->isTechnician() && empty($data['technician_id'])) {
            abort(422, 'Select the technician to close cash for.');
        }
        $technician = $this->technician($request);
        $close = $this->cash->submit($technician, $data['date'], $data['amount_confirmed'], $data['remarks'] ?? null, $user);

        return $this->created($close, $close->force_closed ? 'Cash close submitted on behalf of the technician.' : 'Cash submitted for closing.');
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        // status=today: today's handovers, and any from earlier days still waiting to be checked.
        $today = $request->input('status') === 'today' ? now(app(TenantContext::class)->tenant()->timezone)->toDateString() : null;
        $closes = CashClose::with(['technician:id,name', 'branch:id,name', 'verifier:id,name'])
            ->when($user->isTechnician(), fn ($q) => $q->where('technician_id', $user->id))
            ->when($today, fn ($q) => $q->where(fn ($w) => $w->whereDate('close_date', $today)->orWhere('status', 'submitted')))
            ->when($request->filled('status') && ! $today, fn ($q) => $q->whereIn('status', explode(',', $request->string('status'))))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('technician_id'), fn ($q) => $q->where('technician_id', $request->integer('technician_id')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('close_date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('close_date', '<=', $request->date('to')))
            ->when($request->boolean('discrepancy'), fn ($q) => $q->where(fn ($w) => $w->where('discrepancy_amount', '!=', 0)->orWhereRaw('amount_confirmed <> CASE WHEN expected_in_hand > 0 THEN expected_in_hand ELSE 0 END')))
            ->orderByDesc('close_date')->orderByDesc('id')
            ->paginate($this->perPage($request));

        // Cash is taken in against a technician's latest close only (it carries everything before it), so each row
        // says whether it is the latest and, if not, which later day holds its cash.
        $latest = CashClose::query()->whereIn('technician_id', collect($closes->items())->pluck('technician_id')->unique())
            ->orderByDesc('close_date')->orderByDesc('id')->get(['id', 'technician_id', 'close_date'])
            ->unique('technician_id')->keyBy('technician_id');

        return $this->paginated($closes, fn (CashClose $c) => $c->toArray() + [
            'is_latest' => ($latest[$c->technician_id]->id ?? null) === $c->id,
            'latest_close_date' => $latest[$c->technician_id]?->close_date?->toDateString(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $close = CashClose::with(['technician:id,tenant_id,name,phone', 'branch:id,name', 'verifier:id,name', 'deposits.recorder:id,name'])->findOrFail($id);
        if ($request->user()->isTechnician() && $close->technician_id !== $request->user()->id) {
            abort(404);
        }
        $summary = $this->cash->summary($close->technician, $close->close_date->toDateString());
        // Cash is taken in against the technician's latest close, which carries everything before it.
        $latest = CashClose::where('technician_id', $close->technician_id)->orderByDesc('close_date')->orderByDesc('id')->first(['id', 'close_date', 'status']);

        return $this->ok(['close' => $close->toArray() + [
            'is_latest' => $latest?->id === $close->id,
            'latest_close_date' => $latest?->close_date?->toDateString(),
            'latest_waiting' => $latest?->status === 'submitted',
        ], 'payments' => $summary['payments'], 'wallet' => $summary['wallet']]);
    }

    /** FR-15.3 verify + discrepancy. */
    public function verify(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount_verified' => ['required', 'integer', 'min:0', 'max:100000000'],
            'discrepancy_remarks' => ['nullable', 'string', 'max:500'],
        ]);
        $close = $this->cash->verify(CashClose::findOrFail($id), $data['amount_verified'], $data['discrepancy_remarks'] ?? null, $request->user());

        return $this->ok($close, 'Cash close verified.');
    }

    /** Undo a handover made by mistake: the day goes back to not closed, and is closed again. */
    public function revert(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Say why it is being reverted.']);
        $close = CashClose::with('technician:id,name')->findOrFail($id);
        $this->cash->revert($close, $data['reason'], $request->user());

        return $this->ok(null, "Handover of {$close->close_date->format('j M Y')} reverted. {$close->technician?->name} can close that day again.");
    }

    public function deposit(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'deposited_to' => ['required', Rule::in(['office', 'bank'])],
            'reference_no' => ['nullable', 'string', 'max:100', 'required_if:deposited_to,bank'],
            // "today" in the company's timezone, not the server's.
            'deposit_date' => ['required', 'date', 'before_or_equal:'.now(app(TenantContext::class)->tenant()->timezone)->toDateString()],
            'remarks' => ['nullable', 'string', 'max:500'],
        ], ['reference_no.required_if' => 'Enter the bank deposit reference.']);
        app(\App\Services\OfficeDayCloseService::class)->assertOpen($data['deposit_date'], 'deposit_date');
        $deposit =$this->cash->deposit(CashClose::findOrFail($id), $data, $request->user());

        return $this->created($deposit, 'Deposit recorded.');
    }

    /** Running cash-in-hand ledger per technician (FR-15.5). */
    public function ledger(Request $request): JsonResponse
    {
        return $this->ok($this->cash->ledger($this->technician($request), approvedOnly: ! $request->user()->isTechnician()));
    }

    /** Cash in hand for every technician (accounts overview). */
    public function overview(WalletService $wallet): JsonResponse
    {
        $technicians = User::inTenant()->technicians()->where('status', '!=', 'invited')->with('branch:id,name')->orderBy('name')->get();
        // Everyone's cash and latest close in a few queries, not several per technician.
        $ids = $technicians->pluck('id');
        $holding = $this->cash->cashHeldFor($ids);
        $wallets = $wallet->balances($ids);
        $newest = CashClose::query()->toBase()->whereIn('technician_id', $ids)->groupBy('technician_id')->selectRaw('technician_id, MAX(close_date) as close_date');
        $lastClose = CashClose::query()
            ->joinSub($newest, 'newest', fn ($j) => $j->on('newest.technician_id', '=', 'cash_closes.technician_id')->on('newest.close_date', '=', 'cash_closes.close_date'))
            ->get(['cash_closes.id', 'cash_closes.technician_id', 'cash_closes.close_date', 'cash_closes.status'])->keyBy('technician_id');
        $rows = $technicians->map(fn (User $t) => [
            'technician' => ['id' => $t->id, 'name' => $t->name, 'branch' => $t->branch?->name],
            // An expense they claimed comes off once it is approved.
            'cash_in_hand' => $holding[$t->id] ?? 0,
            // Their office wallet, apart from the cash they hand over. Null: they never had one.
            'wallet' => $wallets[$t->id] ?? null,
            'last_close' => $lastClose[$t->id] ?? null,
        ]);
        $pendingVerification = CashClose::where('status', 'submitted')->count();

        return $this->ok(['technicians' => $rows, 'pending_verification' => $pendingVerification]);
    }

    private function technician(Request $request): User
    {
        $user = $request->user();
        if ($user->isTechnician()) {
            return $user;
        }
        abort_unless($request->filled('technician_id'), 422, 'Select a technician.');

        return User::inTenant()->where('role', Role::Technician->value)->findOrFail($request->integer('technician_id'));
    }
}
