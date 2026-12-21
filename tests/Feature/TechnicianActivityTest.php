<?php

namespace Tests\Feature;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TechnicianActivityTest extends TestCase
{
    use RefreshDatabase;

    /** "Today's activity" in the technician app counts the jobs of today's list and what was finished today. */
    public function test_todays_activity_matches_todays_list(): void
    {
        $this->travelTo(now('Asia/Kolkata')->setTime(12, 0));
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $other = $this->makeUser($tenant, Role::Technician);
        $customer = $this->makeCustomer($tenant);
        $add = function (string $status, $scheduled, $completed = null, $who = null) use ($tenant, $customer, $tech) {
            $job = $this->makeJob($tenant, $customer, $who ?? $tech);
            $job->forceFill(['status' => $status, 'scheduled_at' => $scheduled, 'completed_at' => $completed])->saveQuietly();
        };
        $add('open', now());
        $add('open', now()->subDays(3));         // overdue: still to visit
        $add('in_progress', now());
        $add('pending', now());
        $add('part_pending', now());             // waits for a part, not on today's list
        $add('open', now()->addDay());           // tomorrow
        $add('completed', now(), now());
        $add('completed', now()->subDays(5), now()); // an old job finished today
        $add('completed', now()->subDay(), now()->subDay());
        $add('cancelled', now());
        $add('open', now(), null, $other);

        $data = $this->actingAsUser($tech->fresh())->getJson('/api/v1/dashboard/technician')->assertOk()->json('data');
        $this->assertSame(['completed' => 2, 'left' => 3, 'pending' => 1], $data['activity']);
        $this->assertCount(4, $data['today']);

        // The app's "All" list: everything that isn't finished.
        $this->getJson('/api/v1/jobs?status=open,in_progress,pending,part_pending,cancel_requested')->assertOk()->assertJsonPath('meta.total', 6);
    }
}
