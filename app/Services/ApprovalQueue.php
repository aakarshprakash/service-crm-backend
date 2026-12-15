<?php

namespace App\Services;

use App\Models\CashClose;
use App\Models\ExpenseClaim;
use App\Models\LeaveRequest;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything waiting for someone in the office to decide, oldest first: a technician's request to cancel or to
 * go back to a job, pending jobs nobody can visit until the office approves, expense claims, cash handovers
 * and leave. Each person sees only the kinds their role decides.
 */
class ApprovalQueue
{
    /** Kind => the ability that decides it. In the order the page shows them. */
    public const KINDS = [
        'cancel' => 'jobs.approve_cancel',
        'resume' => 'jobs.approve_resume',
        'blocked' => 'jobs.approve_resume',
        'claims' => 'expenses.manage',
        'cash' => 'cash.verify',
        'leave' => 'leave.approve',
    ];

    /** Rows sent per kind; the count is always the full number. */
    private const LIMIT = 50;

    /** The kinds this person decides. */
    public function kindsFor(User $user): array
    {
        return array_keys(array_filter(self::KINDS, fn (string $ability) => $user->can($ability)));
    }

    /**
     * The queue for one person: per kind, how many wait, since when, and the oldest rows.
     *
     * @return array<string, array{count: int, oldest: ?string, items: array}>
     */
    public function for(User $user): array
    {
        $out = [];
        foreach ($this->kindsFor($user) as $kind) {
            $rows = $this->rows($kind);
            $out[$kind] = [
                'count' => $rows->count(),
                'oldest' => $rows->first()['since'] ?? null,
                'items' => $rows->take(self::LIMIT)->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * How many of each kind have waited longer than $before, for the daily reminder. Worked out once per company,
     * then summed per person by what their role decides.
     *
     * @return array<string, int>
     */
    public function waitingSince(CarbonInterface $before): array
    {
        return collect(array_keys(self::KINDS))
            ->mapWithKeys(fn (string $kind) => [$kind => $this->rows($kind)->filter(fn ($r) => $r['since'] && Carbon::parse($r['since'])->lt($before))->count()])
            ->all();
    }

    /**
     * The morning nudge: one notice per approver listing what has waited over a day among the kinds they decide.
     * Nothing is sent to someone with nothing that old. Returns how many people were told.
     */
    public function remindApprovers(NotificationService $notifications): int
    {
        $old = $this->waitingSince(now()->subDay());
        if (! array_sum($old)) {
            return 0;
        }
        $labels = ['cancel' => 'cancellation(s)', 'resume' => 'resume request(s)', 'blocked' => 'pending job(s) waiting for approval', 'claims' => 'expense claim(s)', 'cash' => 'cash handover(s)', 'leave' => 'leave request(s)'];
        $roles = array_values(array_unique(array_merge(...array_map(fn ($ability) => config('permissions')[$ability] ?? [], array_values(self::KINDS)))));

        $told = 0;
        User::inTenant()->whereIn('role', $roles)->where('status', 'active')->get()->each(function (User $user) use ($notifications, $old, $labels, &$told) {
            $parts = collect($this->kindsFor($user))->filter(fn ($k) => $old[$k] > 0)->map(fn ($k) => "{$old[$k]} {$labels[$k]}");
            if ($parts->isNotEmpty()) {
                $notifications->notifyUser($user, 'approvals_waiting', 'Approvals waiting', 'Waiting over a day: '.$parts->implode(', ').'.', ['screen' => 'approvals']);
                $told++;
            }
        });

        return $told;
    }

    /** One kind's rows, oldest first. `since` is when it started waiting for the office. */
    private function rows(string $kind): Collection
    {
        $rows = match ($kind) {
            'cancel' => $this->jobs()->where('status', 'cancel_requested')->with('cancelRequester:id,name')->get()
                ->map(fn (ServiceJob $j) => $this->jobRow($j, $j->cancel_requested_at ?? $j->updated_at, $j->cancel_reason, $j->cancelRequester?->name ?? $j->technician?->name)),

            'resume' => $this->resumeNeedsApproval()
                ? $this->jobs()->whereIn('status', ['pending', 'part_pending'])->whereNull('resume_approved_at')->whereNotNull('resume_requested_at')->get()
                    ->map(fn (ServiceJob $j) => $this->jobRow($j, $j->resume_requested_at, $j->resume_request_note, $j->technician?->name))
                : collect(),

            // Left pending by a technician who hasn't asked to go back: nobody can visit until the office approves.
            // Part pending jobs are left out: they wait for a part, and its arrival is the go-ahead.
            'blocked' => $this->resumeNeedsApproval()
                ? $this->jobs()->where('status', 'pending')->whereNull('resume_approved_at')->whereNull('resume_requested_at')
                    ->has('visits')->withMax('visits', 'end_time')->get()
                    ->map(fn (ServiceJob $j) => $this->jobRow($j, $j->visits_max_end_time ? Carbon::parse($j->visits_max_end_time) : $j->updated_at, null, $j->technician?->name))
                : collect(),

            'claims' => ExpenseClaim::where('status', 'pending')->with(['user:id,name', 'category:id,name', 'job:id,crm_call_id'])->get()
                ->map(fn (ExpenseClaim $c) => [
                    'id' => $c->id,
                    'ref' => $c->job?->crm_call_id,
                    'title' => $c->category?->name ?? 'Expense',
                    'person' => $c->user?->name,
                    'note' => $c->description,
                    'amount' => (int) $c->amount,
                    'since' => $c->created_at?->toIso8601String(),
                ]),

            'cash' => CashClose::where('status', 'submitted')->with('technician:id,name')->get()
                ->map(fn (CashClose $c) => [
                    'id' => $c->id,
                    'ref' => $c->close_date?->toDateString(),
                    'title' => 'Cash handover',
                    'person' => $c->technician?->name,
                    'note' => $c->technician_remarks,
                    'amount' => (int) ($c->amount_confirmed ?? $c->expected_in_hand),
                    'since' => ($c->submitted_at ?? $c->created_at)?->toIso8601String(),
                ]),

            'leave' => LeaveRequest::where('status', 'pending')->with(['user:id,name', 'type:id,name'])->get()
                ->map(fn (LeaveRequest $l) => [
                    'id' => $l->id,
                    'ref' => $l->from_date?->toDateString().($l->to_date && ! $l->to_date->equalTo($l->from_date) ? ' – '.$l->to_date->toDateString() : ''),
                    'title' => $l->type?->name ?? 'Leave',
                    'person' => $l->user?->name,
                    'note' => $l->reason,
                    'amount' => null,
                    'since' => $l->created_at?->toIso8601String(),
                ]),
        };

        return $rows->sortBy(fn ($r) => $r['since'] ?? '9999')->values();
    }

    private function jobs(): Builder
    {
        return ServiceJob::query()->with(['customer:id,name,city', 'technician:id,name']);
    }

    private function jobRow(ServiceJob $j, ?CarbonInterface $since, ?string $note, ?string $person): array
    {
        return [
            'id' => $j->id,
            'ref' => $j->crm_call_id,
            'title' => $j->customer?->name,
            'city' => $j->customer?->city,
            'person' => $person,
            'status' => $j->status->value,
            'note' => $note,
            'amount' => null,
            'since' => $since?->toIso8601String(),
        ];
    }

    private function resumeNeedsApproval(): bool
    {
        return (bool) (app(TenantContext::class)->tenant()?->setting('jobs.resume_needs_approval') ?? true);
    }
}
