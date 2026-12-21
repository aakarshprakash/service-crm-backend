<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Enums\Role;
use App\Models\JobPart;
use App\Models\JobVisit;
use App\Models\JobStatusHistory;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use App\Support\DocumentNumber;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class JobService
{
    public function __construct(private NotificationService $notifications, private AutoAssigner $autoAssigner) {}

    public function create(array $data, ?User $creator): ServiceJob
    {
        $job = DB::transaction(function () use ($data, $creator) {
            $tenant = Tenant::findOrFail($creator?->tenant_id ?? app(TenantContext::class)->id());
            $technician = null;
            if (! empty($data['assigned_technician_id'])) {
                $technician = $this->technicianOrFail((int) $data['assigned_technician_id']);
                $this->requireVisitDate($data['scheduled_at'] ?? null);
            }

            $job = new ServiceJob($data);
            // Always the company's own job number; the brand's number goes in external_call_id.
            $job->crm_call_id = DocumentNumber::next($tenant, 'job');
            $job->status = JobStatus::Open;
            $job->created_by = $creator?->id;
            if (empty($job->branch_id)) {
                $job->branch_id = $job->customer?->branch_id ?? $creator?->branch_id;
            }
            $job->save();
            $this->history($job, JobStatus::Open, $creator?->id, $job->parent_job_id ? 'Follow-up call created' : 'Job created');
            if ($technician) {
                $this->history($job, JobStatus::Open, $creator?->id, "Assigned to {$technician->name}");
            }

            return $job;
        });

        DB::afterCommit(function () use ($job) {
            $this->notifications->notifyCustomer($job, $job->parent_job_id ? 'followup_reminder' : 'job_created');
            if ($job->assigned_technician_id) {
                $this->notifyAssignment($job, 'New job assigned');
            }
        });

        return $job;
    }

    public function assign(ServiceJob $job, int $technicianId, ?string $scheduledAt, User $by, ?string $note = null): ServiceJob
    {
        $this->ensureNotFinal($job);
        $technician = $this->technicianOrFail($technicianId);
        if ($job->activeVisit()->exists() && $job->assigned_technician_id !== $technicianId) {
            throw ValidationException::withMessages(['technician' => 'A visit is in progress. Close it before reassigning.']);
        }

        // Saving the same technician again (no new visit time) changes nothing: no second log line or notices.
        if ($job->assigned_technician_id === $technicianId && (! $scheduledAt || $job->scheduled_at?->equalTo(\Illuminate\Support\Carbon::parse($scheduledAt)))) {
            return $job;
        }
        // A technician is always given a visit date: the job's own, or the one set now.
        $this->requireVisitDate($scheduledAt ?? $job->scheduled_at);

        $reassigned = $job->assigned_technician_id && $job->assigned_technician_id !== $technicianId;
        $previous = $job->assigned_technician_id;
        $job->assigned_technician_id = $technicianId;
        if ($scheduledAt) {
            $job->scheduled_at = $scheduledAt;
        }
        // A pending job handed to another technician is a fresh visit for them: if it's due today (or overdue) it
        // is Open again. Only a visit date on a later day keeps it Pending. Set directly, not via transition().
        if ($reassigned && $job->status === JobStatus::Pending) {
            $tz = Tenant::cached($job->tenant_id)->timezone;
            if (! $job->scheduled_at || $job->scheduled_at->timezone($tz)->startOfDay()->lte(now($tz)->startOfDay())) {
                $job->status = JobStatus::Open;
            }
        }
        $job->save();
        $this->history($job, $job->status, $by->id, $note ?? (($reassigned ? 'Reassigned' : 'Assigned')." to {$technician->name}"));

        if ($reassigned && $old = User::inTenant()->find($previous)) {
            $this->notifications->notifyUser($old, 'job_reassigned', 'Job reassigned', "Job {$job->crm_call_id} has been reassigned to another technician.", ['job_id' => $job->id]);
        }
        $this->notifyAssignment($job, $reassigned ? 'Job reassigned to you' : 'New job assigned');
        $this->notifications->notifyCustomer($job, 'technician_assigned');

        return $job;
    }

    /** Takes the job back from its technician. It keeps its status and visit date; the customer isn't messaged. */
    public function unassign(ServiceJob $job, User $by): ServiceJob
    {
        $this->ensureNotFinal($job);
        if ($job->activeVisit()->exists()) {
            throw ValidationException::withMessages(['technician' => 'A visit is in progress. Close it before unassigning.']);
        }
        if (! $previous = $job->assigned_technician_id) {
            return $job;
        }
        // The office decided to take the job back, so whoever gets it next doesn't wait for a resume approval.
        if ($job->needs_resume_approval) {
            $this->grantResume($job, $by);
        }
        $job->assigned_technician_id = null;
        $job->save();
        $old = User::inTenant()->find($previous);
        $this->history($job, $job->status, $by->id, 'Unassigned'.($old ? " from {$old->name}" : ''));
        if ($old) {
            $this->notifications->notifyUser($old, 'job_unassigned', 'Job removed from you', "Job {$job->crm_call_id} is no longer assigned to you.", ['job_id' => $job->id]);
        }

        return $job;
    }

    /**
     * Assigns the job to the least-loaded technician for its service location.
     *
     * @return array{assigned: bool, technician: ?array{id: int, name: string}, open_jobs: ?int, reason: ?string}
     */
    public function autoAssign(ServiceJob $job, User $by): array
    {
        $this->ensureNotFinal($job);
        if (! $job->scheduled_at) {
            return ['assigned' => false, 'technician' => null, 'open_jobs' => null, 'reason' => 'Set the visit date first: a technician is only assigned with a visit date.'];
        }
        $pick = $this->autoAssigner->pick($job);
        if (! $pick['technician']) {
            return ['assigned' => false, 'technician' => null, 'open_jobs' => null, 'reason' => $pick['reason']];
        }
        $tech = $pick['technician'];
        $this->assign($job, $tech->id, null, $by, "Auto-assigned to {$tech->name} ({$pick['open_jobs']} open jobs at the time)");

        return ['assigned' => true, 'technician' => ['id' => $tech->id, 'name' => $tech->name], 'open_jobs' => $pick['open_jobs'], 'reason' => null];
    }

    public function reschedule(ServiceJob $job, string $scheduledAt, ?string $reason, User $by): ServiceJob
    {
        $this->ensureNotFinal($job);
        // Only the visit date moves. An Open job stays Open when it is rescheduled: no visit happened, so nothing
        // is pending yet. (A job already Pending stays Pending.)
        $job->update(['scheduled_at' => $scheduledAt]);
        $this->history($job, $job->status, $by->id, 'Rescheduled'.($reason ? ": $reason" : ''));

        if ($job->assigned_technician_id && $tech = User::inTenant()->find($job->assigned_technician_id)) {
            $this->notifications->notifyUser($tech, 'job_rescheduled', 'Job rescheduled',
                "Job {$job->crm_call_id} rescheduled to ".$job->scheduled_at->timezone($tech->tenant->timezone)->format('d M, h:i A'), ['job_id' => $job->id]);
        }

        return $job;
    }

    /**
     * The technician agreed a new time with the customer. The job stays theirs. A visit that was running closes as
     * "rescheduled" with nothing billed (its photos move to the next visit), and the job waits again as it did before
     * the visit started, without needing the office's go-ahead: no work was done.
     */
    public function rescheduleByTechnician(ServiceJob $job, ?JobVisit $visit, Carbon $when, string $reason, User $tech): ServiceJob
    {
        $job->scheduled_at = $when;
        if ($visit) {
            $visit->charges()->delete();
            $visit->update(['status' => 'rescheduled', 'end_time' => now(), 'duration_seconds' => (int) $visit->start_time->diffInSeconds(now()),
                'labour_charge' => 0, 'spare_charge' => 0, 'total_charge' => 0, 'amount_collected' => 0, 'payment_method' => null]);
            // Back to Open if no real visit happened yet, otherwise Pending. A part brought along is still with the
            // technician, so a job that was waiting for one now just waits.
            $visited = JobVisit::where('job_id', $job->id)->whereKeyNot($visit->id)->where('status', '!=', 'rescheduled')->exists();
            $job->status = $visited ? JobStatus::Pending : JobStatus::Open;
            if ($job->status === JobStatus::Pending) {
                $job->forceFill(['resume_approved_at' => now(), 'resume_approved_by' => null, 'resume_requested_at' => null, 'resume_request_note' => null]);
            }
        }
        $job->save();
        $tz = Tenant::cached($job->tenant_id)->timezone ?? 'Asia/Kolkata';
        $at = $job->scheduled_at->timezone($tz)->format('d M, h:i A');
        $this->history($job, $job->status, $tech->id, "Visit rescheduled to {$at}: {$reason}");

        $job->loadMissing('customer:id,name');
        User::inTenant($job->tenant_id)->whereIn('role', config('permissions')['jobs.approve_cancel'])->where('status', 'active')->get()->each(
            fn (User $u) => $this->notifications->notifyUser($u, 'job_rescheduled_by_technician', 'Visit rescheduled',
                "{$tech->name} moved job {$job->crm_call_id}".($job->customer ? " ({$job->customer->name})" : '')." to {$at}: {$reason}", ['job_id' => $job->id])
        );

        return $job;
    }

    public function cancel(ServiceJob $job, string $reason, User $by): ServiceJob
    {
        return DB::transaction(function () use ($job, $reason, $by) {
            $this->ensureNotFinal($job);
            // Close any open visit so the technician is not left with a running timer.
            $job->visits()->where('status', 'in_progress')->get()->each(function ($visit) {
                $visit->update(['status' => 'cancelled', 'end_time' => now(), 'duration_seconds' => $visit->start_time->diffInSeconds(now())]);
            });
            $this->transition($job, JobStatus::Cancelled, $by->id, "Cancelled: $reason");
            $job->update(['cancel_reason' => $reason]);

            return $job;
        });
    }

    /** FR-5.6: reminder / 2nd service call linked to the original job. */
    public function createFollowUp(ServiceJob $parent, array $data, User $by): ServiceJob
    {
        return $this->create(array_merge([
            'customer_id' => $parent->customer_id,
            'customer_product_id' => $parent->customer_product_id,
            'branch_id' => $parent->branch_id,
            'complaint_type_id' => $parent->complaint_type_id,
            'complaint_summary_id' => $parent->complaint_summary_id,
            'product_category' => $parent->product_category,
            'priority' => $parent->priority,
            'call_type' => $parent->call_type,
            'assigned_technician_id' => $parent->assigned_technician_id,
        ], array_filter($data, fn ($v) => $v !== null),
            // "Assign later" (an empty technician) is a choice: it must not fall back to the original job's technician.
            array_key_exists('assigned_technician_id', $data) ? ['assigned_technician_id' => $data['assigned_technician_id']] : [],
            ['parent_job_id' => $parent->id]), $by);
    }

    /** A technician is never assigned without a visit date: the office plans the visit when it hands the job over. */
    private function requireVisitDate(mixed $scheduledAt): void
    {
        if (blank($scheduledAt)) {
            throw ValidationException::withMessages(['scheduled_at' => 'Set the visit date and time to assign a technician.']);
        }
    }

    /** A technician can't close a job as cancelled: it waits here, reason attached, until someone who may approve decides. */
    public function requestCancel(ServiceJob $job, string $reason, int $technicianId): void
    {
        $job->cancel_reason = mb_substr($reason, 0, 500);
        $job->cancel_requested_by = $technicianId;
        $job->cancel_requested_at = now();
        $this->transition($job, JobStatus::CancelRequested, $technicianId, "Cancellation requested: $reason");

        $by = User::inTenant($job->tenant_id)->find($technicianId)?->name ?? 'A technician';
        User::inTenant($job->tenant_id)->whereIn('role', config('permissions')['jobs.approve_cancel'])->where('status', 'active')->get()->each(
            fn (User $approver) => $this->notifications->notifyUser($approver, 'job_cancel_requested', 'Cancellation needs your approval', "{$by} asked to cancel job {$job->crm_call_id}: {$job->cancel_reason}", ['job_id' => $job->id])
        );
    }

    public function approveCancel(ServiceJob $job, string $reason, User $by): ServiceJob
    {
        $this->ensureAwaitingCancel($job);
        $job->cancel_reason = $reason;
        $this->transition($job, JobStatus::Cancelled, $by->id, "Cancellation approved: $reason");
        $this->notifyCancelRequester($job, 'job_cancel_approved', 'Cancellation approved', "Job {$job->crm_call_id} has been cancelled.");

        return $job;
    }

    /** Not cancelled after all: the job goes back to waiting for a visit, and the technician is told why. */
    public function rejectCancel(ServiceJob $job, string $note, User $by): ServiceJob
    {
        $this->ensureAwaitingCancel($job);
        $this->notifyCancelRequester($job, 'job_cancel_rejected', 'Cancellation not approved', "Job {$job->crm_call_id} stays open: {$note}");
        $job->cancel_reason = null;
        $job->cancel_requested_by = null;
        $job->cancel_requested_at = null;
        $this->transition($job, JobStatus::Pending, $by->id, "Cancellation rejected: $note");
        // The office has just said the work goes ahead: that is the go-ahead for the next visit.
        $this->grantResume($job, $by);

        return $job;
    }

    /** The technician asks to go back to a job they left pending. It stays assigned to them meanwhile. */
    public function requestResume(ServiceJob $job, User $technician, ?string $note): ServiceJob
    {
        if ($job->assigned_technician_id !== $technician->id) {
            throw ValidationException::withMessages(['job' => 'This job is not assigned to you.']);
        }
        if (! $job->needs_resume_approval) {
            throw ValidationException::withMessages(['job' => 'This job doesn’t need approval. You can start it.']);
        }
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;
        $job->forceFill(['resume_requested_at' => now(), 'resume_request_note' => $note])->save();
        $this->history($job, $job->status, $technician->id, 'Asked to resume the job'.($note ? ": $note" : ''));

        User::inTenant($job->tenant_id)->whereIn('role', config('permissions')['jobs.approve_resume'])->where('status', 'active')->get()->each(
            fn (User $approver) => $this->notifications->notifyUser($approver, 'job_resume_requested', 'Job waiting to resume', "{$technician->name} asked to resume job {$job->crm_call_id}".($note ? ": $note" : '.'), ['job_id' => $job->id])
        );

        return $job;
    }

    /** The office lets the technician start the next visit. Approving without a request is fine too. */
    public function approveResume(ServiceJob $job, User $by, ?string $note = null): ServiceJob
    {
        if (! $job->needs_resume_approval) {
            throw ValidationException::withMessages(['status' => 'This job isn’t waiting for approval to resume.']);
        }
        $this->grantResume($job, $by);
        $this->history($job, $job->status, $by->id, 'Approved to resume'.($note ? ": $note" : ''));
        $this->notifyResume($job, 'job_resume_approved', 'Job approved to resume', "You can start job {$job->crm_call_id} again.".($note ? " $note" : ''));

        return $job;
    }

    /** Not yet: the request is cleared and the technician told why. The job stays pending with them. */
    public function rejectResume(ServiceJob $job, string $note, User $by): ServiceJob
    {
        if (! $job->needs_resume_approval) {
            throw ValidationException::withMessages(['status' => 'This job isn’t waiting for approval to resume.']);
        }
        $job->forceFill(['resume_requested_at' => null, 'resume_request_note' => null])->save();
        $this->history($job, $job->status, $by->id, "Resume not approved: $note");
        $this->notifyResume($job, 'job_resume_rejected', 'Job not approved to resume', "Job {$job->crm_call_id}: {$note}");

        return $job;
    }

    /** The go-ahead for one more visit. Starting that visit uses it up. */
    private function grantResume(ServiceJob $job, User $by): void
    {
        $job->forceFill(['resume_approved_at' => now(), 'resume_approved_by' => $by->id, 'resume_requested_at' => null, 'resume_request_note' => null])->save();
    }

    private function notifyResume(ServiceJob $job, string $type, string $title, string $message): void
    {
        if ($job->assigned_technician_id && $tech = User::inTenant($job->tenant_id)->find($job->assigned_technician_id)) {
            $this->notifications->notifyUser($tech, $type, $title, $message, ['job_id' => $job->id]);
        }
    }

    private function notifyCancelRequester(ServiceJob $job, string $type, string $title, string $message): void
    {
        if ($job->cancel_requested_by && $tech = User::inTenant($job->tenant_id)->find($job->cancel_requested_by)) {
            $this->notifications->notifyUser($tech, $type, $title, $message, ['job_id' => $job->id]);
        }
    }

    private function ensureAwaitingCancel(ServiceJob $job): void
    {
        if ($job->status !== JobStatus::CancelRequested) {
            throw ValidationException::withMessages(['status' => 'This job is not waiting for a cancellation decision.']);
        }
    }

    /** Parks the job until a part arrives. Saving again on a part-pending job just corrects the note. */
    public function markPartPending(ServiceJob $job, string $note, User $by): ServiceJob
    {
        $this->ensureNotFinal($job);
        if ($job->activeVisit()->exists()) {
            throw ValidationException::withMessages(['status' => 'A visit is in progress. The technician marks the part as pending when closing it.']);
        }
        $job->part_pending_note = $note;
        $this->transition($job, JobStatus::PartPending, $by->id, "Part pending: $note");

        return $job;
    }

    /**
     * The office reopens a job closed as completed by mistake (e.g. a part is still awaited). Completed is
     * final everywhere else, so this skips the usual transition rules on purpose; the caller checks the password.
     */
    public function reopen(ServiceJob $job, JobStatus $to, string $note, User $by): ServiceJob
    {
        if ($job->status !== JobStatus::Completed) {
            throw ValidationException::withMessages(['status' => 'Only a completed job can be reopened.']);
        }
        if (! in_array($to, [JobStatus::PartPending, JobStatus::Pending], true)) {
            throw ValidationException::withMessages(['status' => 'Reopen the job as part pending or pending.']);
        }

        return DB::transaction(function () use ($job, $to, $note, $by) {
            $job->forceFill([
                'status' => $to,
                'completed_at' => null,
                'part_pending_note' => $to === JobStatus::PartPending ? $note : null,
                'part_pending_at' => $to === JobStatus::PartPending ? now() : null,
            ])->save();
            $this->history($job, $to, $by->id, "Reopened by the office: $note");
            // Pending means another visit: let the technician start it without asking.
            if ($to === JobStatus::Pending) {
                $this->grantResume($job, $by);
            }

            return $job;
        });
    }

    /**
     * The office puts a job in a status itself, with a reason, while Settings → Preferences → Jobs allows it.
     * Skips the usual transition rules on purpose.
     */
    public function setStatus(ServiceJob $job, JobStatus $to, string $reason, User $by): ServiceJob
    {
        if (! app(TenantContext::class)->tenant()?->setting('jobs.manual_status')) {
            throw ValidationException::withMessages(['status' => 'Changing a job’s status by hand is switched off in Settings → Preferences.']);
        }

        return DB::transaction(function () use ($job, $to, $reason, $by) {
            $job = ServiceJob::whereKey($job->id)->lockForUpdate()->firstOrFail();
            $from = $job->status;
            $problem = match (true) {
                $from === $to => 'The job already has this status.',
                $from === JobStatus::CancelRequested => 'The technician asked to cancel this job. That must be approved or rejected first.',
                $job->activeVisit()->exists() => 'A visit is in progress. The technician has to close it first.',
                default => null,
            };
            if ($problem) {
                throw ValidationException::withMessages(['status' => $problem]);
            }
            $last = $job->visits()->reorder('id', 'desc')->first();
            $job->forceFill([
                'status' => $to,
                // Completing a reopened job again keeps the time the technician actually finished.
                'completed_at' => $to === JobStatus::Completed ? ($last?->status === 'completed' ? $last->end_time : now()) : null,
                'cancelled_at' => $to === JobStatus::Cancelled ? now() : null,
                'cancel_reason' => $to === JobStatus::Cancelled ? $reason : null,
                'cancel_requested_by' => null,
                'cancel_requested_at' => null,
                'part_pending_note' => $to === JobStatus::PartPending ? $reason : null,
                'part_pending_at' => $to === JobStatus::PartPending ? now() : null,
                'resume_approved_at' => null,
                'resume_approved_by' => null,
                'resume_requested_at' => null,
                'resume_request_note' => null,
            ])->save();
            if ($to === JobStatus::Cancelled) {
                app(VisitBillService::class)->voidPrebill($job);
            }
            $this->history($job, $to, $by->id, 'Status changed by the office from '.str_replace('_', ' ', $from->value).": $reason");
            if ($to === JobStatus::Pending) {
                $this->grantResume($job, $by);
            }

            return $job;
        });
    }

    /** The part has arrived: the job goes back to waiting for a visit and the technician is told. */
    public function partReceived(ServiceJob $job, User $by): ServiceJob
    {
        if ($job->status !== JobStatus::PartPending) {
            throw ValidationException::withMessages(['status' => 'This job is not waiting for a part.']);
        }
        // Released only by parts that are recorded and have all arrived. Returned and cancelled parts aren't coming.
        $live = $job->parts()->whereNotIn('status', JobPart::CLOSED)->get();
        if ($live->isEmpty()) {
            throw ValidationException::withMessages(['status' => 'No part is recorded on this job. Add the part under "Parts ordered" and mark it arrived first.']);
        }
        $waiting = $live->filter(fn (JobPart $p) => $p->status !== 'received');
        if ($waiting->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => 'Still waiting for: '.$waiting->pluck('part_name')->map(fn ($n) => trim($n))->implode(', ').'. Mark each part arrived first.']);
        }
        $this->transition($job, $job->visits()->exists() ? JobStatus::Pending : JobStatus::Open, $by->id, 'Part received');
        $this->grantResume($job, $by);

        if ($job->assigned_technician_id && $tech = User::inTenant()->find($job->assigned_technician_id)) {
            $this->notifications->notifyUser($tech, 'part_received', 'Part received', "The part for job {$job->crm_call_id} has arrived. The job is ready for a visit.", ['job_id' => $job->id]);
        }

        return $job;
    }

    public function transition(ServiceJob $job, JobStatus $to, ?int $userId, ?string $remarks = null): void
    {
        if ($job->status !== $to && ! $job->status->canTransitionTo($to)) {
            throw ValidationException::withMessages(['status' => "Cannot move a job from {$job->status->value} to {$to->value}."]);
        }
        $changed = $job->status !== $to;
        if ($to === JobStatus::PartPending) {
            $job->part_pending_at ??= now();
        } elseif ($job->status === JobStatus::PartPending) {
            $job->part_pending_note = null;
            $job->part_pending_at = null;
        }
        $job->status = $to;
        if ($to === JobStatus::Completed) {
            $job->completed_at = now();
        }
        if ($to === JobStatus::Cancelled) {
            $job->cancelled_at = now();
            app(VisitBillService::class)->voidPrebill($job);
        }
        $job->save();
        $this->history($job, $to, $userId, $remarks);
        if ($changed) {
            DB::afterCommit(fn () => $this->notifyOffice($job, $to, $userId));
        }
    }

    /**
     * The office's bell on the web: a technician started, left pending, put on hold for a part or completed a job.
     * Cancellation requests have their own notice (requestCancel); the person who made the change isn't told.
     */
    private function notifyOffice(ServiceJob $job, JobStatus $to, ?int $userId): void
    {
        $title = match ($to) {
            JobStatus::InProgress => 'Service started',
            JobStatus::Pending => 'Visit closed – job still pending',
            JobStatus::PartPending => 'Job waiting for a part',
            JobStatus::Completed => 'Job completed',
            default => null,
        };
        if (! $title) {
            return;
        }
        $job->loadMissing('customer');
        $by = $userId ? User::inTenant($job->tenant_id)->find($userId)?->name : null;
        $message = $job->crm_call_id.($job->customer ? ' · '.$job->customer->name : '').($by ? " · by {$by}" : '');
        User::inTenant($job->tenant_id)->whereIn('role', config('permissions')['jobs.manage'])->where('status', 'active')
            ->when($userId, fn ($q) => $q->whereKeyNot($userId))->get()
            ->each(fn (User $u) => $this->notifications->notifyUser($u, 'job_status', $title, $message, ['job_id' => $job->id, 'status' => $to->value]));
    }

    public function history(ServiceJob $job, JobStatus $status, ?int $userId, ?string $remarks): void
    {
        JobStatusHistory::create([
            'job_id' => $job->id,
            'status' => $status->value,
            'changed_by' => $userId,
            'remarks' => $remarks ? mb_substr($remarks, 0, 500) : null,
            'changed_at' => now(),
        ]);
    }

    /** A dated update on the job (what was found, what the customer said). Keeps the job's status. */
    public function addNote(ServiceJob $job, string $note, User $by): JobStatusHistory
    {
        return JobStatusHistory::create([
            'job_id' => $job->id,
            'status' => 'note',
            'changed_by' => $by->id,
            'remarks' => mb_substr($note, 0, 500),
            'changed_at' => now(),
        ])->load('user:id,name');
    }

    private function notifyAssignment(ServiceJob $job, string $title): void
    {
        $tech = User::inTenant($job->tenant_id)->find($job->assigned_technician_id);
        if ($tech) {
            $job->loadMissing('customer');
            $this->notifications->notifyUser($tech, 'job_assigned', $title,
                "{$job->crm_call_id} · {$job->customer?->name} · priority {$job->priority}", ['job_id' => $job->id]);
        }
    }

    private function technicianOrFail(int $id): User
    {
        $tech = User::inTenant()->where('role', Role::Technician->value)->where('status', 'active')->find($id);
        if (! $tech) {
            throw ValidationException::withMessages(['assigned_technician_id' => 'Select an active technician from your company.']);
        }

        return $tech;
    }

    private function ensureNotFinal(ServiceJob $job): void
    {
        if ($job->status->isFinal()) {
            throw ValidationException::withMessages(['status' => 'This job is already '.$job->status->value.'.']);
        }
        if ($job->status === JobStatus::CancelRequested) {
            throw ValidationException::withMessages(['status' => 'The technician asked to cancel this job. That must be approved or rejected first.']);
        }
    }
}
