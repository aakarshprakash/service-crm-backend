<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Job decisions waiting for the office, oldest first: a technician's request to cancel or to go back to a job,
 * and pending jobs nobody can visit until the office approves. Each person sees only the kinds their role decides.
 * (Expense claims, cash handovers and leave have their own pages.)
 */
class ApprovalQueue
{
    /** Kind => the ability that decides it. In the order the page shows them. */
    public const KINDS = [
        'cancel' => 'jobs.approve_cancel',
        'resume' => 'jobs.approve_resume',
        'blocked' => 'jobs.approve_resume',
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
        $kinds = $this->kindsFor($user);
        $all = $this->rows($kinds);
        $out = [];
        foreach ($kinds as $kind) {
            $rows = $all[$kind];
            $out[$kind] = [
                'count' => $rows->count(),
                'oldest' => $rows->first()['since'] ?? null,
                'items' => $rows->take(self::LIMIT)->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * Just how many wait for this person and since when, in one query without loading any job. The sidebar asks for
     * this every minute from every open page.
     *
     * @return array{total: int, oldest: ?string}
     */
    public function summary(User $user): array
    {
        $kinds = $this->active($this->kindsFor($user));
        if (! $kinds) {
            return ['total' => 0, 'oldest' => null];
        }
        // The same start of the wait as since(), per job.
        $row = $this->waiting($kinds)->toBase()->selectRaw(<<<'SQL'
            COUNT(*) AS total, MIN(CASE
                WHEN status = 'cancel_requested' THEN COALESCE(cancel_requested_at, updated_at)
                WHEN resume_requested_at IS NOT NULL THEN resume_requested_at
                ELSE COALESCE((SELECT MAX(end_time) FROM job_visits WHERE job_visits.job_id = service_jobs.id), updated_at)
            END) AS oldest
            SQL)->first();

        return ['total' => (int) $row->total, 'oldest' => $row->oldest ? Carbon::parse($row->oldest)->toIso8601String() : null];
    }

    /**
     * How many of each kind have waited longer than $before, for the daily reminder. Worked out once per company,
     * then summed per person by what their role decides.
     *
     * @return array<string, int>
     */
    public function waitingSince(CarbonInterface $before): array
    {
        return array_map(
            fn (Collection $rows) => $rows->filter(fn ($r) => $r['since'] && Carbon::parse($r['since'])->lt($before))->count(),
            $this->rows(array_keys(self::KINDS)),
        );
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
        $labels = ['cancel' => 'cancellation(s)', 'resume' => 'resume request(s)', 'blocked' => 'pending job(s) waiting for approval'];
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

    /**
     * The jobs waiting, by kind, each oldest first: one query for all the kinds, with only the columns a row shows.
     *
     * @return array<string, Collection>
     */
    private function rows(array $kinds): array
    {
        $active = $this->active($kinds);
        $jobs = $active ? $this->waiting($active)
            ->select(['id', 'tenant_id', 'crm_call_id', 'status', 'customer_id', 'assigned_technician_id', 'cancel_reason', 'cancel_requested_by', 'cancel_requested_at', 'resume_requested_at', 'resume_request_note', 'updated_at'])
            ->withMax('visits', 'end_time')
            ->with(['customer:id,name,city', 'technician:id,name', 'cancelRequester:id,name'])
            ->get()->groupBy(fn (ServiceJob $j) => $this->kindOf($j)) : collect();

        $out = [];
        foreach ($kinds as $kind) {
            $out[$kind] = $jobs->get($kind, collect())->toBase()->map(fn (ServiceJob $j) => match ($kind) {
                'cancel' => $this->jobRow($j, $j->cancel_requested_at ?? $j->updated_at, $j->cancel_reason, $j->cancelRequester?->name ?? $j->technician?->name),
                'resume' => $this->jobRow($j, $j->resume_requested_at, $j->resume_request_note, $j->technician?->name),
                'blocked' => $this->jobRow($j, $j->visits_max_end_time ? Carbon::parse($j->visits_max_end_time) : $j->updated_at, null, $j->technician?->name),
            })->sortBy(fn ($r) => $r['since'] ?? '9999')->values();
        }

        return $out;
    }

    /** The kinds that can hold anything: no job waits to be resumed where the company doesn't ask for approval. */
    private function active(array $kinds): array
    {
        return $this->resumeNeedsApproval() ? $kinds : array_values(array_intersect($kinds, ['cancel']));
    }

    /** Which kind a job found by waiting() is. */
    private function kindOf(ServiceJob $j): string
    {
        return match (true) {
            $j->status === JobStatus::CancelRequested => 'cancel',
            $j->resume_requested_at !== null => 'resume',
            default => 'blocked',
        };
    }

    /** Jobs of any of these kinds. */
    private function waiting(array $kinds): Builder
    {
        return ServiceJob::query()->where(function (Builder $any) use ($kinds) {
            foreach ($kinds as $kind) {
                $any->orWhere(fn (Builder $q) => match ($kind) {
                    'cancel' => $q->where('status', 'cancel_requested'),
                    'resume' => $q->whereIn('status', ['pending', 'part_pending'])->whereNull('resume_approved_at')->whereNotNull('resume_requested_at'),
                    // Left pending by a technician who hasn't asked to go back: nobody can visit until the office approves.
                    // Part pending jobs are left out: they wait for a part, and its arrival is the go-ahead.
                    'blocked' => $q->where('status', 'pending')->whereNull('resume_approved_at')->whereNull('resume_requested_at')->has('visits'),
                });
            }
        });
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
