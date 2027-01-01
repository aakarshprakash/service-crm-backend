<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\AttendanceAdjustment;
use App\Models\AttendanceRequest;
use App\Models\Branch;
use App\Models\EmployeeProfile;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\PunchLog;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Geo;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Attendance: geo-fenced punch in / out, and the day-by-day status engine that the
 * attendance register, "my attendance" and payroll all share.
 *
 * Day status, first match wins: future · not joined / left · manual adjustment ·
 * approved leave · punched (present) · holiday · weekly off · absent.
 *
 * Shifts add late arrival, early leaving and extra time to a day. A late day is still a day present;
 * the company's pay rules (settings attendance.*) can turn a short day into a half day or absent here,
 * and PayrollService turns late days and extra time into pay cuts and overtime.
 */
class AttendanceService
{
    /** Status → register code. */
    public const CODES = [
        'present' => 'P', 'half_day' => 'HD', 'absent' => 'A', 'leave' => 'L', 'unpaid_leave' => 'LOP',
        'holiday' => 'H', 'weekly_off' => 'WO', 'not_joined' => 'NJ', 'future' => '',
    ];

    /**
     * @param  array{type: string, lat?: ?float, lng?: ?float, accuracy?: ?float, source?: ?string}  $data
     */
    public function punch(User $user, array $data): PunchLog
    {
        $user->refresh(); // current punch status, even if the instance was loaded partially
        if ($user->punch_status === $data['type']) {
            throw ValidationException::withMessages(['type' => "You are already punched {$data['type']}."]);
        }
        $tenant = Tenant::cached($user->tenant_id);
        $mode = $tenant->setting('attendance.geofence', 'off');
        $applies = $mode !== 'off' && ($user->role !== Role::Technician || $tenant->setting('attendance.geofence_technicians', false));
        $hasLocation = isset($data['lat'], $data['lng']);

        if (! $hasLocation && ($tenant->setting('attendance.require_location', false) || ($applies && $mode === 'enforce'))) {
            throw ValidationException::withMessages(['location' => 'Turn on location (GPS) to punch '.$data['type'].'.']);
        }

        $profile = EmployeeProfile::with('shift')->where('user_id', $user->id)->first();
        if ($data['type'] === 'in') {
            $this->assertMayPunchToday($tenant, $user, $profile);
        }

        $branch = $user->branch_id ? Branch::find($user->branch_id) : null;
        $distance = null;
        $within = null;
        if ($hasLocation && $branch?->hasGeofence()) {
            $distance = (int) round(Geo::distance((float) $data['lat'], (float) $data['lng'], $branch->lat, $branch->lng));
            // Allow for GPS error: a fix whose accuracy circle overlaps the fence counts as inside.
            $slack = min(100, (float) ($data['accuracy'] ?? 0));
            // Distance is always kept; inside/outside only for people the geofence applies to,
            // so exempt staff (technicians by default) are never flagged.
            $within = $applies ? $distance <= $branch->geofence_radius + $slack : null;
            if ($applies && $mode === 'enforce' && ! $within) {
                throw ValidationException::withMessages(['location' => "You are about {$this->human($distance)} from {$branch->name}. Punch in within {$branch->geofence_radius} m of the office."]);
            }
        }

        // Kept with the punch, so changing a shift later doesn't rewrite this day.
        $shift = $this->shiftFor($profile);
        $log = PunchLog::create([
            'shift_name' => $shift?->name,
            'shift_start' => $shift?->start_time,
            'shift_end' => $shift?->end_time,
            'shift_grace' => $shift?->grace_minutes,
            'user_id' => $user->id,
            'type' => $data['type'],
            'lat' => $data['lat'] ?? null,
            'lng' => $data['lng'] ?? null,
            'accuracy' => $data['accuracy'] ?? null,
            'branch_id' => $branch?->id,
            'distance_m' => $distance,
            'within_fence' => $within,
            'source' => $data['source'] ?? null,
        ]);
        $user->forceFill(['punch_status' => $data['type'], 'punched_at' => now()])->save();

        return $log;
    }

    /**
     * A company can turn off punching in on weekly offs and holidays. Technicians can be let through (emergency jobs
     * need a punch in); what they work that day then waits for the office's approval like any overtime.
     */
    private function assertMayPunchToday(Tenant $tenant, User $user, ?EmployeeProfile $profile): void
    {
        if ($tenant->setting('attendance.off_day_punch', 'allow') !== 'block') {
            return;
        }
        if ($user->role === Role::Technician && $tenant->setting('attendance.off_day_technicians', true)) {
            return;
        }
        $today = CarbonImmutable::now($tenant->timezone);
        $holiday = Holiday::where('is_active', true)->whereDate('date', $today->toDateString())->value('name');
        if ($holiday || in_array($today->isoWeekday(), $this->weeklyOffs($profile), true)) {
            $what = $holiday ? "a holiday ({$holiday})" : 'your day off';
            throw ValidationException::withMessages(['type' => "Today is {$what}, so punching in is turned off. Ask the office if you need to work today."]);
        }
    }

    /** The shift someone works now: their own, otherwise the company's default. */
    /**
     * Someone's own shift if active, else the company's default. A caller working through many people passes the
     * default it already looked up, null included ("the company has none"), so it isn't read again per person.
     */
    public function shiftFor(?EmployeeProfile $profile, Shift|false|null $default = false): ?Shift
    {
        $own = $profile?->shift;
        if ($own?->is_active) {
            return $own;
        }

        return $default === false ? $this->defaultShift() : $default;
    }

    /** Someone's days off: their own if set, else their shift's (own or the company default), else Sunday. */
    public function weeklyOffs(?EmployeeProfile $profile, Shift|false|null $shift = false): array
    {
        $shift = $shift === false ? $this->shiftFor($profile) : $shift;

        return $profile ? $profile->weeklyOffs($shift) : array_map('intval', $shift?->weekly_offs ?? [7]);
    }

    private function defaultShift(): ?Shift
    {
        return Shift::where('is_default', true)->where('is_active', true)->first();
    }

    /**
     * What an app tells someone about punching: whether the branch geofence applies to them
     * (off / flag / enforce), the office location and radius, whether technicians must be
     * punched in to start a visit, and their shift.
     */
    public function rules(User $user): array
    {
        $tenant = Tenant::cached($user->tenant_id);
        $mode = $tenant->setting('attendance.geofence', 'off');
        $applies = $mode !== 'off' && ($user->role !== Role::Technician || $tenant->setting('attendance.geofence_technicians', false));
        $branch = $user->branch_id ? Branch::find($user->branch_id) : null;
        $shift = $this->shiftFor(EmployeeProfile::with('shift')->where('user_id', $user->id)->first());

        return [
            'geofence' => $applies && $branch?->hasGeofence() ? $mode : 'off',
            'branch' => $branch ? ['name' => $branch->name, 'lat' => $branch->lat, 'lng' => $branch->lng, 'radius' => $branch->geofence_radius] : null,
            'require_location' => (bool) $tenant->setting('attendance.require_location', false),
            'require_punch_in' => (bool) $tenant->setting('jobs.require_punch_in', true),
            'auto_punch_out_at' => $tenant->setting('attendance.auto_punch_out_at'),
            'shift' => $shift ? ['name' => $shift->name, 'start' => $shift->start_time, 'end' => $shift->end_time, 'grace_minutes' => $shift->grace_minutes] : null,
        ];
    }

    private function human(int $metres): string
    {
        return $metres >= 1000 ? round($metres / 1000, 1).' km' : $metres.' m';
    }

    /**
     * Day-by-day attendance for users between local dates.
     *
     * @param  Collection<int, User>  $users
     * @return array<int, array<string, array{status: string, code: string, in: ?string, out: ?string, minutes: int, outside: bool, leave_type: ?string, adjusted: bool}>>
     */
    public function days(Tenant $tenant, Collection $users, string $from, string $to): array
    {
        $tz = $tenant->timezone;
        $ids = $users->pluck('id');
        $today = CarbonImmutable::now($tz)->toDateString();
        $start = CarbonImmutable::parse($from, $tz)->startOfDay()->utc();
        $end = CarbonImmutable::parse($to, $tz)->endOfDay()->utc();

        $punches = PunchLog::whereIn('user_id', $ids)->whereBetween('created_at', [$start, $end])->orderBy('created_at')->get()
            ->groupBy(fn (PunchLog $p) => $p->user_id.'|'.$p->created_at->timezone($tz)->toDateString());
        $adjustments = AttendanceAdjustment::whereIn('user_id', $ids)->whereBetween('date', [$from, $to])->get()
            ->keyBy(fn ($a) => $a->user_id.'|'.$a->date->toDateString());
        $leaves = LeaveRequest::with('type:id,name,is_paid')->whereIn('user_id', $ids)->where('status', 'approved')
            ->where('from_date', '<=', $to)->where('to_date', '>=', $from)->get()->groupBy('user_id');
        $holidays = Holiday::where('is_active', true)->whereBetween('date', [$from, $to])->pluck('name', 'date')
            ->mapWithKeys(fn ($name, $date) => [substr((string) $date, 0, 10) => $name]);
        $corrections = AttendanceRequest::whereIn('user_id', $ids)->where('kind', 'correction')->where('status', 'approved')
            ->whereBetween('date', [$from, $to])->latest('id')->get()->unique(fn ($r) => $r->user_id.'|'.$r->date->toDateString())
            ->keyBy(fn ($r) => $r->user_id.'|'.$r->date->toDateString());
        $profiles = EmployeeProfile::with('shift')->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $defaultShift = $this->defaultShift();
        $halfBelow = $tenant->setting('attendance.half_day_below');
        $absentBelow = $tenant->setting('attendance.absent_below');

        $out = [];
        foreach ($users as $user) {
            $profile = $profiles[$user->id] ?? null;
            $currentShift = $this->shiftFor($profile, $defaultShift);
            $offs = $this->weeklyOffs($profile, $currentShift);
            $joined = $profile?->date_of_joining?->toDateString();
            $left = $profile?->date_of_leaving?->toDateString();
            $userLeaves = $leaves[$user->id] ?? collect();

            foreach (CarbonPeriod::create($from, $to) as $day) {
                $d = $day->format('Y-m-d');
                $dayPunches = $punches[$user->id.'|'.$d] ?? collect();
                // An approved correction replaces the day's punches; the real punches stay in the log.
                $correction = $corrections[$user->id.'|'.$d] ?? null;
                if ($correction) {
                    $dayPunches = $this->correctedPunches($correction, $dayPunches->first(), $currentShift, $tz);
                }
                [$in, $outAt, $minutes, $outside] = $this->worked($dayPunches, $tz, $d === $today);
                // Forgot to punch out: the automatic punch out isn't when they left, so the day counts up to shift end only.
                $autoOut = ! $correction && $dayPunches->isNotEmpty() && $dayPunches->last()->source === 'auto';
                if ($autoOut) {
                    $minutes = $this->upToShiftEnd($dayPunches, $d, $tz, $minutes);
                }
                $offDay = isset($holidays[$d]) || in_array($day->isoWeekday(), $offs, true);
                $leave = $userLeaves->first(fn (LeaveRequest $l) => $l->from_date->toDateString() <= $d && $l->to_date->toDateString() >= $d);
                $adj = $adjustments[$user->id.'|'.$d] ?? null;

                $status = match (true) {
                    $d > $today => 'future',
                    ($joined && $d < $joined) || ($left && $d > $left) => 'not_joined',
                    $adj !== null => $adj->status,
                    $leave !== null => $leave->half_day && $dayPunches->isNotEmpty() ? 'half_day' : ($leave->type?->is_paid === false ? 'unpaid_leave' : 'leave'),
                    $dayPunches->isNotEmpty() => 'present',
                    isset($holidays[$d]) => 'holiday',
                    in_array($day->isoWeekday(), $offs, true) => 'weekly_off',
                    // Staff whose attendance isn't tracked are paid unless on leave.
                    $profile?->track_attendance === false => 'present',
                    default => 'absent',
                };
                // Only a normal working day is judged against the shift.
                $working = $adj === null && $leave === null && ! isset($holidays[$d]) && ! in_array($day->isoWeekday(), $offs, true);
                // Short-day rule: only a finished day. Today may go on, and a missing punch out is not a short day.
                $short = $status === 'present' && $working && $d !== $today && ! $autoOut && $dayPunches->last()?->type === 'out'
                    ? $this->shortDay($minutes, $halfBelow, $absentBelow) : null;
                $status = $short ?? $status;
                [$late, $early, $extra] = $this->timing($dayPunches, $d, $tz, $minutes, $working, $autoOut);
                $shiftPunch = $dayPunches->first(fn (PunchLog $p) => $p->shift_start !== null);

                $out[$user->id][$d] = [
                    'late_minutes' => $late,
                    'early_minutes' => $early,
                    'extra_minutes' => $extra,
                    'shift' => $shiftPunch
                        ? ['name' => $shiftPunch->shift_name, 'start' => $shiftPunch->shift_start, 'end' => $shiftPunch->shift_end]
                        : ($currentShift ? ['name' => $currentShift->name, 'start' => $currentShift->start_time, 'end' => $currentShift->end_time] : null),
                    'status' => $status,
                    'code' => self::CODES[$status] ?? '',
                    'in' => $in,
                    'out' => $outAt,
                    'minutes' => $minutes,
                    'outside' => $outside,
                    'leave_type' => $leave?->type?->name,
                    'half_day_leave' => (bool) $leave?->half_day,
                    'holiday' => $holidays[$d] ?? null,
                    'adjusted' => $adj !== null,
                    'note' => $adj?->note,
                    'short_day' => $short !== null,
                    'off_day' => $offDay,
                    'corrected' => $correction !== null,
                    'auto_out' => $autoOut,
                ];
            }
        }

        return $out;
    }

    /** 'absent' / 'half_day' when fewer hours were worked than the company's rule allows, else null. */
    private function shortDay(int $minutes, mixed $halfBelow, mixed $absentBelow): ?string
    {
        return match (true) {
            $absentBelow !== null && $minutes < $absentBelow * 60 => 'absent',
            $halfBelow !== null && $minutes < $halfBelow * 60 => 'half_day',
            default => null,
        };
    }

    /**
     * Late by, left early by and extra minutes, from the shift kept with the day's punches.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function timing(Collection $punches, string $date, string $tz, int $minutes, bool $working, bool $autoOut = false): array
    {
        $first = $punches->firstWhere('type', 'in');
        if (! $first?->shift_start || ! $first->shift_end) {
            return [0, 0, 0];
        }
        // A day off has no hours to keep: whatever was worked is extra (not when the punch out was automatic).
        if (! $working) {
            return [0, 0, $autoOut ? 0 : $minutes];
        }
        $start = CarbonImmutable::parse("{$date} {$first->shift_start}", $tz);
        $end = CarbonImmutable::parse("{$date} {$first->shift_end}", $tz);

        $lateBy = (int) floor(($first->created_at->getTimestamp() - $start->getTimestamp()) / 60);
        $last = $punches->last();
        // Still on duty, or back from a break, isn't leaving early.
        $earlyBy = $last->type === 'out' ? (int) floor(($end->getTimestamp() - $last->created_at->getTimestamp()) / 60) : 0;
        // Overtime is time after the shift ends; coming in early isn't. None when the punch out was automatic.
        $after = $last->type === 'out' && ! $autoOut ? (int) floor(($last->created_at->getTimestamp() - $end->getTimestamp()) / 60) : 0;

        return [$lateBy > (int) $first->shift_grace ? $lateBy : 0, $autoOut ? 0 : max(0, $earlyBy), max(0, $after)];
    }

    /** Minutes worked, counted no later than the shift's end. */
    private function upToShiftEnd(Collection $punches, string $date, string $tz, int $minutes): int
    {
        $first = $punches->firstWhere('type', 'in');
        if (! $first?->shift_end) {
            return $minutes;
        }
        $end = CarbonImmutable::parse("{$date} {$first->shift_end}", $tz);

        return max(0, min($minutes, (int) floor(($end->getTimestamp() - $first->created_at->getTimestamp()) / 60)));
    }

    /** The in and out an approved correction gives the day, carrying the shift the day was worked on. */
    private function correctedPunches(AttendanceRequest $correction, ?PunchLog $real, ?Shift $shift, string $tz): Collection
    {
        $date = $correction->date->toDateString();
        $make = fn (string $type, string $time) => tap(new PunchLog([
            'user_id' => $correction->user_id, 'type' => $type, 'source' => 'corrected',
            'shift_name' => $real?->shift_name ?? $shift?->name, 'shift_start' => $real?->shift_start ?? $shift?->start_time,
            'shift_end' => $real?->shift_end ?? $shift?->end_time, 'shift_grace' => $real?->shift_grace ?? $shift?->grace_minutes,
        ]), fn (PunchLog $p) => $p->created_at = CarbonImmutable::parse("{$date} {$time}", $tz)->utc());

        return collect([$make('in', $correction->in_time), $make('out', $correction->out_time)]);
    }

    /** @return array{0: ?string, 1: ?string, 2: int, 3: bool} first in, last out, minutes worked, any punch outside the fence */
    private function worked(Collection $punches, string $tz, bool $isToday): array
    {
        if ($punches->isEmpty()) {
            return [null, null, 0, false];
        }
        $minutes = 0;
        $openedAt = null;
        foreach ($punches as $p) {
            if ($p->type === 'in') {
                $openedAt ??= $p->created_at;
            } elseif ($openedAt) {
                $minutes += (int) $openedAt->diffInMinutes($p->created_at);
                $openedAt = null;
            }
        }
        if ($openedAt && $isToday) {
            $minutes += (int) $openedAt->diffInMinutes(now()); // still on duty
        }
        $firstIn = $punches->firstWhere('type', 'in');
        $lastOut = $punches->where('type', 'out')->last();

        return [
            $firstIn?->created_at->timezone($tz)->format('H:i'),
            $lastOut?->created_at->timezone($tz)->format('H:i'),
            $minutes,
            $punches->contains(fn ($p) => $p->within_fence === false),
        ];
    }

    /**
     * Totals for a set of days from days().
     *
     * @param  array<string, array{status: string}>  $days
     * @return array{present: float, half_days: int, absent: float, paid_leave: float, unpaid_leave: float, holidays: int, weekly_offs: int, not_joined: int, minutes: int, late_days: int, late_minutes: int, early_days: int, early_minutes: int, extra_minutes: int}
     */
    public function summarize(array $days): array
    {
        $s = ['present' => 0.0, 'half_days' => 0, 'absent' => 0.0, 'paid_leave' => 0.0, 'unpaid_leave' => 0.0, 'holidays' => 0, 'weekly_offs' => 0, 'not_joined' => 0, 'minutes' => 0, 'late_days' => 0, 'late_minutes' => 0, 'early_days' => 0, 'early_minutes' => 0, 'extra_minutes' => 0];
        foreach ($days as $day) {
            $s['minutes'] += $day['minutes'] ?? 0;
            $s['late_days'] += ($day['late_minutes'] ?? 0) > 0 ? 1 : 0;
            $s['late_minutes'] += $day['late_minutes'] ?? 0;
            $s['early_days'] += ($day['early_minutes'] ?? 0) > 0 ? 1 : 0;
            $s['early_minutes'] += $day['early_minutes'] ?? 0;
            $s['extra_minutes'] += $day['extra_minutes'] ?? 0;
            $halfLeave = ! empty($day['half_day_leave']);
            switch ($day['status']) {
                case 'present': $s['present'] += 1; break;
                case 'half_day':
                    $s['present'] += 0.5;
                    $s['half_days']++;
                    // The other half is the half-day leave if one was approved, else unpaid absence.
                    $halfLeave ? $s['paid_leave'] += 0.5 : $s['absent'] += 0.5;
                    break;
                case 'leave':
                    // A half-day leave with no punch that day: half paid leave, half absent.
                    $s['paid_leave'] += $halfLeave ? 0.5 : 1;
                    $s['absent'] += $halfLeave ? 0.5 : 0;
                    break;
                case 'unpaid_leave': $s['unpaid_leave'] += 1; break;
                case 'holiday': $s['holidays']++; break;
                case 'weekly_off': $s['weekly_offs']++; break;
                case 'not_joined': $s['not_joined']++; break;
                case 'absent': $s['absent'] += 1; break;
            }
        }

        return $s;
    }

    /** Working days in a range for one user's weekly offs, excluding company holidays. */
    public function workingDays(string $from, string $to, array $weeklyOffs): float
    {
        $holidays = Holiday::where('is_active', true)->whereBetween('date', [$from, $to])->pluck('date')
            ->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $n = 0;
        foreach (CarbonPeriod::create($from, $to) as $day) {
            if (! in_array($day->isoWeekday(), $weeklyOffs, true) && ! in_array($day->format('Y-m-d'), $holidays, true)) {
                $n++;
            }
        }

        return $n;
    }
}
