<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseClaim;
use App\Models\ServiceJob;
use App\Models\User;
use App\Services\ExpenseClaimService;
use App\Services\WalletService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Field expense claims: staff submit (/my/expenses), the office approves (/expense-claims). */
class ExpenseClaimController extends Controller
{
    public function __construct(private ExpenseClaimService $claims) {}

    // ---- claimant -----------------------------------------------------------

    public function mine(Request $request, WalletService $wallet): JsonResponse
    {
        $user = $request->user();
        $rows = ExpenseClaim::where('user_id', $user->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->with(['category:id,name', 'job:id,crm_call_id'])
            ->orderByDesc('claim_date')->orderByDesc('id')
            ->paginate($this->perPage($request, 30));

        $tz = app(TenantContext::class)->tenant()->timezone;
        $monthStart = now($tz)->startOfMonth()->toDateString();

        return $this->paginated($rows, null, [
            'pending_amount' => (int) ExpenseClaim::where('user_id', $user->id)->where('status', 'pending')->sum('amount'),
            'month_amount' => (int) ExpenseClaim::where('user_id', $user->id)->where('status', '!=', 'rejected')->whereDate('claim_date', '>=', $monthStart)->sum('amount'),
            // Their office wallet, which pays their expenses first. Null: they never had one.
            'wallet' => $wallet->balance($user->id),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $user = $request->user();
        $data = $request->validate([
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('tenant_id', $tenant->id)->where('is_active', true)],
            'amount' => ['required', 'integer', 'min:100', 'max:10000000'],
            'claim_date' => ['required', 'date', 'before_or_equal:'.now($tenant->timezone)->toDateString(), 'after_or_equal:'.now($tenant->timezone)->subDays(60)->toDateString()],
            'job_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:500'],
        ], [
            'amount.min' => 'Enter an amount of at least 1.',
            'claim_date.after_or_equal' => 'Expenses older than 60 days can\'t be claimed here. Contact the office.',
        ]);
        if (! empty($data['job_id'])) {
            $job = ServiceJob::find($data['job_id']);
            // Technicians can only link their own jobs.
            if (! $job || ($user->role === Role::Technician && $job->assigned_technician_id !== $user->id)) {
                throw ValidationException::withMessages(['job_id' => 'Select one of your jobs.']);
            }
        }
        // Older app versions still send "paid from": it is decided by who the claim is from.
        $claim = $this->claims->submit($user, ['paid_from' => ExpenseClaim::paidFromFor($user)] + $data);

        return $this->created($claim->load(['category:id,name', 'job:id,crm_call_id']), 'Expense submitted for approval.');
    }

    public function receipt(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'receipt' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:25600', 'dimensions:max_width=12000,max_height=12000'],
        ], ['receipt.max' => 'The photo is too large (over 25 MB).']);
        $claim = ExpenseClaim::where('user_id', $request->user()->id)->findOrFail($id);

        return $this->ok($this->claims->attachReceipt($claim, $data['receipt']), 'Receipt attached.');
    }

    /**
     * The claimant corrects their own claim while it waits for approval: what for, amount, date, job or note.
     * Not once it is in a submitted cash close (the office corrects it then), nor after the decision.
     */
    public function updateMine(Request $request, int $id): JsonResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $user = $request->user();
        $claim = ExpenseClaim::where('user_id', $user->id)->findOrFail($id);
        $data = $request->validate([
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('tenant_id', $tenant->id)->where('is_active', true)],
            'amount' => ['required', 'integer', 'min:100', 'max:10000000'],
            'claim_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now($tenant->timezone)->toDateString(), 'after_or_equal:'.now($tenant->timezone)->subDays(60)->toDateString()],
            'job_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:500'],
        ], [
            'amount.min' => 'Enter an amount of at least 1.',
            'claim_date.after_or_equal' => 'Expenses older than 60 days can\'t be claimed here. Contact the office.',
        ]);
        if (! empty($data['job_id']) && $data['job_id'] !== $claim->job_id) {
            $job = ServiceJob::find($data['job_id']);
            if (! $job || ($user->role === Role::Technician && $job->assigned_technician_id !== $user->id)) {
                throw ValidationException::withMessages(['job_id' => 'Select one of your jobs.']);
            }
        }
        $claim = $this->claims->editMine($claim, $data);

        return $this->ok($claim->load(['category:id,name', 'job:id,crm_call_id']), 'Expense updated.');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->claims->withdraw(ExpenseClaim::where('user_id', $request->user()->id)->findOrFail($id));

        return $this->ok(null, 'Expense claim withdrawn.');
    }

    // ---- office ---------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'category_id' => ['nullable', 'integer'],
            'paid_from' => ['nullable', Rule::in(ExpenseClaim::PAID_FROM)],
            'role' => ['nullable', Rule::in(array_column(Role::cases(), 'value'))],
        ]);
        $rows = $this->filtered($request)
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', explode(',', $request->string('status'))))
            ->with(['user:id,name,role', 'category:id,name', 'job:id,crm_call_id', 'decider:id,name', 'cashClose:id,close_date,status'])
            ->orderByRaw("status = 'pending' desc")->orderByDesc('claim_date')->orderByDesc('id')
            ->paginate($this->perPage($request));

        // Count and amount per status for the same filters, so each status tab shows what it holds.
        $totals = $this->filtered($request)->groupBy('status')->selectRaw('status, COUNT(*) as count, SUM(amount) as amount')->get()
            ->mapWithKeys(fn ($r) => [$r->status => ['count' => (int) $r->count, 'amount' => (int) $r->amount]]);

        return $this->paginated($rows, null, [
            'pending_count' => ExpenseClaim::where('status', 'pending')->count(),
            'pending_amount' => (int) ExpenseClaim::where('status', 'pending')->sum('amount'),
            'totals' => collect(['pending', 'approved', 'rejected'])->mapWithKeys(fn ($s) => [$s => $totals[$s] ?? ['count' => 0, 'amount' => 0]]),
        ]);
    }

    /** The office corrects a claim still waiting for a decision (wrong amount, category, date or note). */
    public function update(Request $request, int $id): JsonResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $claim = ExpenseClaim::with('user:id,role')->findOrFail($id);
        $data = $request->validate([
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('tenant_id', $tenant->id)],
            'amount' => ['required', 'integer', 'min:100', 'max:10000000'],
            'claim_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now($tenant->timezone)->toDateString()],
            'description' => ['nullable', 'string', 'max:500'],
        ], ['amount.min' => 'Enter an amount of at least 1.']);
        $claim = $this->claims->edit($claim, ['paid_from' => $claim->paid_from] + $data);

        return $this->ok($claim->load(['user:id,name', 'category:id,name']), 'Expense claim updated.');
    }

    /** The office records what a technician spent. It is approved as it is made: no second step. */
    public function storeForStaff(Request $request): JsonResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('tenant_id', $tenant->id)->where('role', Role::Technician->value)],
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('tenant_id', $tenant->id)->where('is_active', true)],
            'amount' => ['required', 'integer', 'min:100', 'max:10000000'],
            'claim_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now($tenant->timezone)->toDateString()],
            'description' => ['nullable', 'string', 'max:500'],
            'cash_close_id' => ['nullable', 'integer'],
            // How the bill was paid. For the record: it goes on their balance either way.
            'paid_by' => ['required', Rule::in(Expense::METHODS)],
        ], [
            'user_id.exists' => 'Select a technician.',
            'paid_by.required' => 'Select how it was paid.',
            'amount.min' => 'Enter an amount of at least 1.',
        ], ['expense_category_id' => 'category', 'claim_date' => 'date']);
        // It goes on the technician's balance, like an expense they add themselves.
        $claim = $this->claims->recordForStaff(User::findOrFail($data['user_id']), ['paid_from' => 'cash_in_hand'] + $data, $request->user());

        return $this->created($claim->load(['user:id,name', 'category:id,name']), 'Expense added.');
    }

    /** Undo an approval: the booked expense is removed and the claim waits for a decision again. */
    public function revert(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']], ['reason.required' => 'Give the reason for reverting.']);
        $claim = $this->claims->revert(ExpenseClaim::findOrFail($id), $data['reason']);

        return $this->ok($claim->load(['user:id,name', 'category:id,name']), 'Approval reverted. The claim is waiting for a decision again.');
    }

    /** The office's claim filters, apart from status. */
    private function filtered(Request $request)
    {
        return ExpenseClaim::query()
            // One claim, as opened from a notification.
            ->when($request->filled('id'), fn ($q) => $q->whereKey($request->integer('id')))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('role'), fn ($q) => $q->whereHas('user', fn ($u) => $u->where('role', $request->string('role'))))
            ->when($request->filled('category_id'), fn ($q) => $q->where('expense_category_id', $request->integer('category_id')))
            ->when($request->filled('paid_from'), fn ($q) => $q->where('paid_from', $request->string('paid_from')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('claim_date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('claim_date', '<=', $request->date('to')));
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'payment_method' => ['nullable', Rule::in(Expense::METHODS)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $claim = $this->claims->approve(ExpenseClaim::findOrFail($id), $request->user(), $data['payment_method'] ?? null, $data['note'] ?? null);

        return $this->ok($claim->load(['user:id,name', 'category:id,name', 'decider:id,name']), 'Expense approved and booked.');
    }

    /** Approve several pending claims at once (one staff member's group). All are booked, or none if one fails. */
    public function approveGroup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'distinct'],
            'payment_method' => ['nullable', Rule::in(Expense::METHODS)],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['ids.required' => 'Select the claims to approve.']);
        $claims = ExpenseClaim::whereIn('id', $data['ids'])->get();
        if ($claims->count() !== count($data['ids'])) {
            throw ValidationException::withMessages(['ids' => 'Some of these claims no longer exist. Refresh the page and try again.']);
        }
        DB::transaction(fn () => $claims->each(
            fn (ExpenseClaim $c) => $this->claims->approve($c, $request->user(), $data['payment_method'] ?? null, $data['note'] ?? null)
        ));
        $n = $claims->count();

        return $this->ok(['approved' => $n], $n === 1 ? 'Expense approved and booked.' : "{$n} expenses approved and booked.");
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:300']], ['note.required' => 'Give the reason for rejecting.']);
        $claim = $this->claims->reject(ExpenseClaim::findOrFail($id), $request->user(), $data['note']);

        return $this->ok($claim->load(['user:id,name', 'category:id,name', 'decider:id,name']), 'Expense claim rejected.');
    }

    /** Signed-URL receipt delivery from the private disk. */
    public function receiptFile(int $claim): StreamedResponse
    {
        $record = app(TenantContext::class)->withoutScope(fn () => ExpenseClaim::findOrFail($claim));
        abort_unless($record->receipt_path && Storage::disk('private')->exists($record->receipt_path), 404);

        return Storage::disk('private')->response($record->receipt_path, null, [
            'Cache-Control' => 'private, max-age=1800',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }
}
