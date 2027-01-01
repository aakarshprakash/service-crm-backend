<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\JobPart;
use App\Models\ServiceJob;
use App\Services\JobPartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Order part on the job page: the office records parts ordered for a job and what has arrived. */
class JobPartController extends Controller
{
    public function __construct(private JobPartService $parts) {}

    public function store(Request $request, int $id): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);

        return $this->created($this->parts->add($job, $this->validated($request), $request->user()), 'Part added.');
    }

    public function update(Request $request, int $id, int $partId): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        $part = $job->parts()->findOrFail($partId);

        return $this->ok($this->parts->update($job, $part, $this->validated($request), $request->user()), 'Part updated.');
    }

    public function destroy(Request $request, int $id, int $partId): JsonResponse
    {
        $job = ServiceJob::findOrFail($id);
        $this->parts->remove($job, $job->parts()->findOrFail($partId), $request->user());

        return $this->ok(null, 'Part removed.');
    }

    /** The whole form is sent every time; only the part name is required. */
    private function validated(Request $request): array
    {
        $qty = ['nullable', 'numeric', 'min:0', 'max:99999'];
        $data = $request->validate([
            'part_name' => ['required', 'string', 'max:150'],
            // The brand's or supplier's code; the job search finds the job by it.
            'part_code' => ['nullable', 'string', 'max:60'],
            // Left out, it is worked out from the quantities.
            'status' => ['nullable', Rule::in(JobPart::STATUSES)],
            'coverage' => ['nullable', Rule::in(JobPart::COVERAGES)],
            'quantity_needed' => $qty,
            'quantity_ordered' => $qty,
            'quantity_received' => $qty,
            // What the order cost, in paise.
            'cost' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'ordered_on' => ['nullable', 'date'],
            'expected_on' => ['nullable', 'date'],
            'received_on' => ['nullable', 'date', 'before_or_equal:today'],
            'supplier' => ['nullable', 'string', 'max:150'],
            'reference' => ['nullable', 'string', 'max:100'],
        ], ['part_name.required' => 'Write which part is needed.']);
        $data['part_name'] = trim($data['part_name']);
        if (array_key_exists('part_code', $data)) {
            $data['part_code'] = trim((string) $data['part_code']) ?: null;
        }

        // Coverage, cost and part code are left as they are when not sent: older Servon Manager apps don't have those fields.
        return $data + array_fill_keys(['status', 'quantity_needed', 'quantity_ordered', 'quantity_received', 'ordered_on', 'expected_on', 'received_on', 'supplier', 'reference'], null);
    }
}
