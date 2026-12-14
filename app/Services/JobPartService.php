<?php

namespace App\Services;

use App\Models\JobPart;
use App\Models\ServiceJob;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Parts ordered for a job. Ordering and receiving are written to the job's activity and the
 * technician and office are told. The job itself is released only by "Part received" (JobService).
 */
class JobPartService
{
    public function __construct(private JobService $jobs, private NotificationService $notifications) {}

    public function add(ServiceJob $job, array $data, User $by): JobPart
    {
        $this->ensureOpen($job);
        $part = new JobPart(['job_id' => $job->id, 'created_by' => $by->id]);

        return $this->save($job, $part, $data, $by);
    }

    public function update(ServiceJob $job, JobPart $part, array $data, User $by): JobPart
    {
        $this->ensureOpen($job);

        return $this->save($job, $part, $data, $by);
    }

    public function remove(ServiceJob $job, JobPart $part, User $by): void
    {
        $this->ensureOpen($job);
        DB::transaction(function () use ($job, $part, $by) {
            $part->delete();
            $this->jobs->history($job, $job->status, $by->id, "Part removed: {$part->part_name}");
        });
    }

    private function save(ServiceJob $job, JobPart $part, array $data, User $by): JobPart
    {
        $before = $part->exists ? $part->status : 'to_order';
        $hadReceived = (float) $part->quantity_received;
        $part->fill($data);
        $part->status = $data['status'] ?? $part->statusFromQuantities();
        if (in_array($part->status, JobPart::ARRIVED, true) && ! $part->received_on) {
            $part->received_on = now()->toDateString();
        }

        $needed = $part->quantity_needed;
        if ($needed > 0) {
            foreach (['quantity_ordered' => 'ordered', 'quantity_received' => 'received'] as $field => $word) {
                if ($part->{$field} > $needed) {
                    throw ValidationException::withMessages([$field => "Quantity {$word} can't be more than the quantity needed ({$this->qty($needed)})."]);
                }
            }
        }

        $events = [];
        $expected = $part->expected_on ? ', expected '.$part->expected_on->format('d M') : '';
        if ($part->status === 'ordered' && $before === 'to_order') {
            $events[] = ['part_ordered', 'Part ordered', 'Ordered: '.$this->describe($part, 'quantity_ordered').$expected];
        }
        // Ordered again, e.g. after a wrong or faulty part went back.
        if ($part->status === 'reordered' && $before !== 'reordered') {
            $events[] = ['part_ordered', 'Part re-ordered', 'Re-ordered: '.$this->describe($part, 'quantity_ordered').$expected];
        }
        // Written to the job's activity only: nobody has to act on it.
        $closedLine = $part->status !== $before ? match ($part->status) {
            'returned' => "Part returned: {$part->part_name}",
            'cancelled' => "Part order cancelled: {$part->part_name}",
            default => null,
        } : null;
        $moreArrived = $part->status !== $before || (float) $part->quantity_received > $hadReceived;
        if (in_array($part->status, JobPart::ARRIVED, true) && $moreArrived) {
            $events[] = ['part_arrived', 'Part arrived', 'Arrived: '.$part->part_name
                .($part->quantity_received > 0 ? ' – '.$this->receivedText($part) : '')];
        }

        DB::transaction(function () use ($job, $part, $by, $events, $closedLine) {
            $isNew = ! $part->exists;
            $part->save();
            if ($isNew) {
                $this->jobs->history($job, $job->status, $by->id, 'Part added: '.$this->describe($part, 'quantity_needed'));
            }
            foreach ($events as [, , $line]) {
                $this->jobs->history($job, $job->status, $by->id, $line);
            }
            if ($closedLine) {
                $this->jobs->history($job, $job->status, $by->id, $closedLine);
            }
        });

        foreach ($events as [$type, $title, $line]) {
            $this->notify($job, $type, $title, $line, $by);
        }

        return $part;
    }

    /** The technician on the job and the people who order parts, except whoever made the change. */
    private function notify(ServiceJob $job, string $type, string $title, string $line, User $by): void
    {
        $job->loadMissing('customer:id,name');
        // Returned and cancelled parts aren't coming, so they don't hold up "all arrived".
        $allReceived = $type === 'part_arrived' && $job->parts()->whereNotIn('status', JobPart::CLOSED)->get()->every(fn (JobPart $p) => $p->status === 'received');
        if ($allReceived) {
            $title = 'All parts arrived';
            $line .= '. Mark "Part received" on the job when it can go ahead.';
        }
        $message = "{$job->crm_call_id}".($job->customer ? " · {$job->customer->name}" : '')." · {$line}";

        User::inTenant($job->tenant_id)->where('status', 'active')->whereKeyNot($by->id)
            ->where(fn ($q) => $q->whereIn('role', config('permissions')['jobs.parts'])
                ->when($job->assigned_technician_id, fn ($q) => $q->orWhere('id', $job->assigned_technician_id)))
            ->get()
            ->each(fn (User $u) => $this->notifications->notifyUser($u, $type, $title, $message, ['job_id' => $job->id]));
    }

    private function ensureOpen(ServiceJob $job): void
    {
        if ($job->status->isFinal()) {
            throw ValidationException::withMessages(['status' => 'This job is already '.$job->status->value.'. Its parts can no longer be changed.']);
        }
    }

    private function describe(JobPart $part, string $quantityField): string
    {
        return $part->part_name.($part->{$quantityField} > 0 ? ' × '.$this->qty($part->{$quantityField}) : '');
    }

    private function receivedText(JobPart $part): string
    {
        $got = $this->qty((float) $part->quantity_received);

        return $part->quantity_needed > 0 ? "{$got} of {$this->qty($part->quantity_needed)} received" : "{$got} received";
    }

    private function qty(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
