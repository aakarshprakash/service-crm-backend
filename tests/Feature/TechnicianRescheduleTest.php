<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\JobVisit;
use App\Models\NotificationLog;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Customer not available: the technician moves the visit instead of asking to cancel the job. */
class TechnicianRescheduleTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $tech;

    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant()['tenant'];
        $this->coordinator = $this->makeUser($this->tenant, Role::Coordinator);
        $this->tech = $this->punchIn($this->makeUser($this->tenant, Role::Technician));
    }

    private function job(): ServiceJob
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
        $this->forgetGuards()->actingAsUser($this->tech);

        return $job;
    }

    private function when(string $offset = '+1 day'): string
    {
        return now()->modify($offset)->setTime(10, 30)->toIso8601String();
    }

    public function test_the_technician_moves_an_open_job_and_the_office_is_told(): void
    {
        $job = $this->job();

        $this->postJson("/api/v1/jobs/{$job->id}/reschedule-visit", ['scheduled_at' => $this->when(), 'reason' => 'Customer not available'])
            ->assertOk()->assertJsonPath('data.status', 'open');

        $job->refresh();
        $this->assertSame(now()->addDay()->setTime(10, 30)->format('Y-m-d H:i'), $job->scheduled_at->format('Y-m-d H:i'));
        $this->assertSame($this->tech->id, $job->assigned_technician_id);
        $this->assertDatabaseHas('job_status_history', ['job_id' => $job->id, 'changed_by' => $this->tech->id]);
        $this->assertStringContainsString('Customer not available', $job->statusHistory()->latest('id')->value('remarks'));
        $this->assertTrue(NotificationLog::where('user_id', $this->coordinator->id)->where('type', 'job_rescheduled_by_technician')->exists());
    }

    public function test_a_running_visit_closes_unbilled_and_the_job_waits_again_without_approval(): void
    {
        $job = $this->job();
        $visit = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'office'])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/jobs/{$job->id}/reschedule-visit", ['scheduled_at' => $this->when('+2 days'), 'reason' => 'House locked'])->assertOk();

        $this->assertSame('rescheduled', JobVisit::find($visit)->status);
        $this->assertSame(0, (int) JobVisit::find($visit)->total_charge);
        $this->getJson("/api/v1/jobs/{$job->id}")->assertJsonPath('data.status', 'open')->assertJsonPath('data.needs_resume_approval', false);
        // The technician can start again on the new day without asking the office.
        $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'office'])->assertCreated();
    }

    public function test_a_pending_job_stays_pending_and_keeps_its_go_ahead(): void
    {
        $job = $this->job();
        $first = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'office'])->json('data.id');
        $this->postJson("/api/v1/visits/{$first}/complete", ['status' => 'pending', 'service_summary' => 'Needs another look'])->assertOk();
        $this->forgetGuards()->actingAsUser($this->coordinator);
        $this->postJson("/api/v1/jobs/{$job->id}/resume/approve")->assertOk();
        $this->forgetGuards()->actingAsUser($this->tech);
        $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'office'])->assertCreated();

        $this->postJson("/api/v1/jobs/{$job->id}/reschedule-visit", ['scheduled_at' => $this->when(), 'reason' => 'Customer not available'])->assertOk();

        $this->getJson("/api/v1/jobs/{$job->id}")->assertJsonPath('data.status', 'pending')->assertJsonPath('data.needs_resume_approval', false);
    }

    public function test_it_needs_a_future_time_a_reason_and_the_technicians_own_open_job(): void
    {
        $job = $this->job();
        $url = "/api/v1/jobs/{$job->id}/reschedule-visit";

        $this->postJson($url, ['scheduled_at' => now()->subHour()->toIso8601String(), 'reason' => 'Customer not available'])->assertJsonValidationErrors('scheduled_at');
        $this->postJson($url, ['scheduled_at' => $this->when('+90 days'), 'reason' => 'Customer not available'])->assertJsonValidationErrors('scheduled_at');
        $this->postJson($url, ['scheduled_at' => $this->when()])->assertJsonValidationErrors('reason');

        $other = $this->punchIn($this->makeUser($this->tenant, Role::Technician));
        $this->forgetGuards()->actingAsUser($other);
        $this->postJson($url, ['scheduled_at' => $this->when(), 'reason' => 'Customer not available'])->assertJsonValidationErrors('job');

        $this->forgetGuards()->actingAsUser($this->coordinator);
        $this->postJson($url, ['scheduled_at' => $this->when(), 'reason' => 'Customer not available'])->assertForbidden();

        $job->update(['status' => 'completed']);
        $this->forgetGuards()->actingAsUser($this->tech);
        $this->postJson($url, ['scheduled_at' => $this->when(), 'reason' => 'Customer not available'])->assertJsonValidationErrors('job');
    }
}
