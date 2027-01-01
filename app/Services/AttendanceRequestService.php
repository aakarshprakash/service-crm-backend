<?php

namespace App\Services;

use App\Models\AttendanceRequest;
use App\Models\PayrollRun;
use App\Models\PunchLog;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Punch corrections (staff ask, the office approves) and overtime approval (the office says yes or no to the
 * extra hours and day-off work found in the punches). Payroll pays overtime only for approved days when the
 * company asks for approval.
 */
class AttendanceRequestService
{
    public function __construct(private AttendanceService $attendance, private NotificationService $notifications) {}

    /** @param array{date: string, in_time: string, out_time: string, reason: string, note?: ?string} $data */
    public function requestCorrection(User $user, array $data): AttendanceRequest
    {
        $this->assertOpen($data['date']);

        return DB::transaction(function () use ($user, $data) {
            $pending = AttendanceRequest::where('user_id', $user->id)->where('kind', 'correction')->where('status', 'pending')
                ->whereDate('date', $data['date'])->lockForUpdate()->exists();
            if ($pending) {
                throw ValidationException::withMessages(['date' => 'You already asked to correct this day. Wait for the office, or cancel that request first.']);
            }
            $request = AttendanceRequest::create([
                'user_id' => $user->id, 'date' => $data['date'], 'kind' => 'correction', 'in_time' => $data['in_time'], 'out_time' => $data['out_time'],
                'reason' => trim($data['reason'].($data['note'] ?? null ? ': '.$data['note'] : '')), 'status' => 'pending',
            ]);
            DB::afterCommit(fn () => $this->notifications->notifyRoles(['admin', 'hr_executive'], 'punch_correction', 'Punch correction',
                "{$user->name} asked to correct ".CarbonImmutable::parse($data['date'])->format('d M')." to {$data['in_time']}–{$data['out_time']}.",
                ['attendance_request_id' => $request->id]));

            return $request;
        });
    }

    public function cancel(User $user, int $id): AttendanceRequest
    {
        $request = AttendanceRequest::where('user_id', $user->id)->where('kind', 'correction')->findOrFail($id);
        if ($request->status !== 'pending') {
            throw ValidationException::withMessages(['status' => 'Only a request still waiting can be cancelled.']);
        }
        $request->update(['status' => 'cancelled']);

        return $request;
    }

    public function decideCorrection(AttendanceRequest $request, string $status, ?string $note, User $by): AttendanceRequest
    {
        if ($request->kind !== 'correction' || $request->status !== 'pending') {
            throw ValidationException::withMessages(['status' => 'This request has already been '.$request->status.'.']);
        }
        $this->assertNotOwn($request->user_id, $by);
        $this->assertOpen($request->date->toDateString());
        $request->update(['status' => $status, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
        $request->loadMissing('user');
        $this->notifications->notifyUser($request->user, 'punch_correction_decided', 'Punch correction '.$status,
            "Your correction for {$request->date->format('d M')} ({$request->in_time}–{$request->out_time}) was {$status}.".($note ? " Note: $note" : ''),
            ['attendance_request_id' => $request->id]);

        return $request;
    }

    /**
     * Every day in a month with overtime worth paying (at least the company's minimum) or work on a day off,
     * with the office's decision on it.
     *
     * @return list<array<string, mixed>>
     */
    public function overtimeDays(Tenant $tenant, string $month): array
    {
        $tz = $tenant->timezone;
        $start = CarbonImmutable::parse($month.'-01', $tz);
        [$from, $to] = [$start->toDateString(), $start->endOfMonth()->toDateString()];
        $ids = PunchLog::whereBetween('created_at', [$start->startOfDay()->utc(), $start->endOfMonth()->endOfDay()->utc()])->distinct()->pluck('user_id');
        $users = User::inTenant()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'role', 'tenant_id']);
        $days = $this->attendance->days($tenant, $users, $from, $to);
        $decisions = AttendanceRequest::with('decider:id,name')->where('kind', 'overtime')->whereIn('user_id', $ids)->whereBetween('date', [$from, $to])->get()
            ->keyBy(fn (AttendanceRequest $r) => $r->user_id.'|'.$r->date->toDateString());
        $after = (int) $tenant->setting('attendance.overtime_after', 30);

        $out = [];
        foreach ($users as $user) {
            foreach ($days[$user->id] as $date => $day) {
                $extra = $day['extra_minutes'];
                if ($extra <= 0 || ($extra < $after && ! $day['off_day'])) {
                    continue;
                }
                $decision = $decisions[$user->id.'|'.$date] ?? null;
                $out[] = [
                    'user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->role],
                    'date' => $date, 'off_day' => $day['off_day'], 'holiday' => $day['holiday'], 'in' => $day['in'], 'out' => $day['out'],
                    'shift' => $day['shift'], 'extra_minutes' => $extra, 'corrected' => $day['corrected'],
                    'status' => $decision?->status ?? 'waiting', 'approved_minutes' => $decision?->minutes,
                    'decided_by' => $decision?->decider?->name,
                ];
            }
        }

        return $out;
    }

    /** Approve or reject one day's overtime. Approving records the minutes worked that day. */
    public function decideOvertime(Tenant $tenant, int $userId, string $date, string $status, User $by): AttendanceRequest
    {
        $this->assertNotOwn($userId, $by);
        $this->assertOpen($date);
        $user = User::inTenant()->findOrFail($userId);
        $day = $this->attendance->days($tenant, collect([$user]), $date, $date)[$user->id][$date];
        if ($status === 'approved' && $day['extra_minutes'] <= 0) {
            throw ValidationException::withMessages(['date' => 'There is no overtime on this day.']);
        }

        return AttendanceRequest::updateOrCreate(
            ['user_id' => $userId, 'date' => $date, 'kind' => 'overtime'],
            ['status' => $status, 'minutes' => $status === 'approved' ? $day['extra_minutes'] : null, 'decided_by' => $by->id, 'decided_at' => now()],
        );
    }

    /** @return array{corrections: int, overtime: int} what is waiting for the office */
    public function waiting(Tenant $tenant, ?string $month = null): array
    {
        return [
            'corrections' => AttendanceRequest::where('kind', 'correction')->where('status', 'pending')->count(),
            'overtime' => $month ? collect($this->overtimeDays($tenant, $month))->where('status', 'waiting')->count() : 0,
        ];
    }

    private function assertNotOwn(int $userId, User $by): void
    {
        if ($userId === $by->id) {
            throw ValidationException::withMessages(['status' => 'Someone else must approve your own attendance.']);
        }
    }

    private function assertOpen(string $date): void
    {
        if (PayrollRun::where('month', substr($date, 0, 7))->where('status', '!=', 'draft')->exists()) {
            throw ValidationException::withMessages(['date' => 'Payroll for this month is finalized, so its attendance is locked.']);
        }
    }
}
