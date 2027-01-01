<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRequest;
use App\Services\AttendanceRequestService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Punch corrections (asked for by staff, decided by HR) and overtime approval (decided by whoever runs payroll). */
class AttendanceRequestController extends Controller
{
    public function __construct(private AttendanceRequestService $requests) {}

    public function mine(Request $request): JsonResponse
    {
        return $this->ok(AttendanceRequest::with('decider:id,name')->where('user_id', $request->user()->id)->where('kind', 'correction')
            ->orderByDesc('date')->limit(50)->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::now($this->tenant()->timezone)->toDateString(), 'after_or_equal:'.CarbonImmutable::now($this->tenant()->timezone)->subDays(45)->toDateString()],
            'in_time' => ['required', 'date_format:H:i'],
            'out_time' => ['required', 'date_format:H:i', 'after:in_time'],
            'reason' => ['required', Rule::in(AttendanceRequest::REASONS)],
            'note' => ['nullable', 'string', 'max:300', 'required_if:reason,other'],
        ], [
            'date.after_or_equal' => 'Only the last 45 days can be corrected.',
            'out_time.after' => 'Punch out must be after punch in.',
            'note.required_if' => 'Say what happened.',
        ]);

        return $this->created($this->requests->requestCorrection($request->user(), $data), 'Correction sent to the office for approval.');
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        return $this->ok($this->requests->cancel($request->user(), $id), 'Request cancelled.');
    }

    public function corrections(Request $request): JsonResponse
    {
        $rows = AttendanceRequest::with(['user:id,name,role', 'decider:id,name'])->where('kind', 'correction')
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', explode(',', $request->string('status'))))
            ->orderByRaw("status = 'pending' desc")->orderByDesc('date')
            ->paginate($this->perPage($request));

        return $this->paginated($rows, null, ['pending' => AttendanceRequest::where('kind', 'correction')->where('status', 'pending')->count()]);
    }

    public function decideCorrection(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['nullable', 'string', 'max:500', 'required_if:status,rejected'],
        ], ['note.required_if' => 'Give a reason for rejecting.']);
        $row = $this->requests->decideCorrection(AttendanceRequest::where('kind', 'correction')->findOrFail($id), $data['status'], $data['note'] ?? null, $request->user());

        return $this->ok($row->load(['user:id,name', 'decider:id,name']), 'Correction '.$data['status'].'.');
    }

    public function overtime(Request $request): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = $request->input('month') ?? CarbonImmutable::now($this->tenant()->timezone)->format('Y-m');

        return $this->ok(['month' => $month, 'days' => $this->requests->overtimeDays($this->tenant(), $month)]);
    }

    public function decideOvertime(Request $request): JsonResponse
    {
        $data = $request->validate([
            'days' => ['required', 'array', 'min:1', 'max:500'],
            'days.*.user_id' => ['required', 'integer'],
            'days.*.date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', Rule::in(['approved', 'rejected'])],
        ]);
        foreach ($data['days'] as $day) {
            $this->requests->decideOvertime($this->tenant(), $day['user_id'], $day['date'], $data['status'], $request->user());
        }

        return $this->ok(null, count($data['days']).' day(s) '.$data['status'].'.');
    }

    /** What is waiting before payroll: punch corrections, and overtime not yet decided for a month. */
    public function waiting(Request $request): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return $this->ok($this->requests->waiting($this->tenant(), $request->input('month')));
    }

    private function tenant()
    {
        return app(TenantContext::class)->tenant();
    }
}
