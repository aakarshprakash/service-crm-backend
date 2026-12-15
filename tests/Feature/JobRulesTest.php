<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\JobPart;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Part received" needs the parts to be in; a technician is never assigned without a visit date. */
class JobRulesTest extends TestCase
{
    use RefreshDatabase;

    private array $ctx;

    private Tenant $tenant;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->makeTenant();
        $this->tenant = $this->ctx['tenant'];
        $this->tech = $this->makeUser($this->tenant, Role::Technician);
    }

    private function part(ServiceJob $job, string $name, string $status): void
    {
        $this->inTenant($this->tenant, fn () => JobPart::create(['job_id' => $job->id, 'part_name' => $name, 'status' => $status, 'quantity_needed' => 1]));
    }

    public function test_part_received_needs_every_recorded_part_to_have_arrived(): void
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech, ['scheduled_at' => now()]);
        $this->actingAsUser($this->ctx['admin']);
        $this->postJson("/api/v1/jobs/{$job->id}/part-pending", ['note' => 'PCB and fan motor'])->assertOk();

        // Nothing recorded: refused, so a job can't be released by a click alone.
        $this->postJson("/api/v1/jobs/{$job->id}/part-received")->assertStatus(422)->assertJsonValidationErrors('status');

        // One still on order: refused, naming it.
        $this->part($job, 'IDU PCB', 'received');
        $this->part($job, 'Fan motor', 'ordered');
        $this->part($job, 'Wrong sensor', 'returned'); // not coming: doesn't hold it up
        $msg = $this->postJson("/api/v1/jobs/{$job->id}/part-received")->assertStatus(422)->json('errors.status.0');
        $this->assertStringContainsString('Fan motor', $msg);
        $this->assertStringNotContainsString('IDU PCB', $msg);

        // Partly in still counts as waiting.
        JobPart::withoutGlobalScopes()->where('part_name', 'Fan motor')->update(['status' => 'partly_received']);
        $this->postJson("/api/v1/jobs/{$job->id}/part-received")->assertStatus(422);

        JobPart::withoutGlobalScopes()->where('part_name', 'Fan motor')->update(['status' => 'received']);
        $this->postJson("/api/v1/jobs/{$job->id}/part-received")->assertOk()->assertJsonPath('data.status', 'open');
    }

    public function test_assigning_needs_a_visit_date(): void
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant));
        $this->actingAsUser($this->ctx['admin']);

        $this->patchJson("/api/v1/jobs/{$job->id}/assign", ['technician_id' => $this->tech->id])->assertStatus(422)->assertJsonValidationErrors('scheduled_at');
        $this->assertNull($job->fresh()->assigned_technician_id);

        $this->patchJson("/api/v1/jobs/{$job->id}/assign", ['technician_id' => $this->tech->id, 'scheduled_at' => now()->addDay()->toDateTimeString()])->assertOk();

        // With a date on the job, another technician can be given it without repeating the date.
        $other = $this->makeUser($this->tenant, Role::Technician);
        $this->patchJson("/api/v1/jobs/{$job->id}/assign", ['technician_id' => $other->id])->assertOk()->assertJsonPath('data.assigned_technician_id', $other->id);

        // The date can't be cleared while a technician has the job.
        $this->patchJson("/api/v1/jobs/{$job->id}", ['scheduled_at' => null])->assertStatus(422)->assertJsonValidationErrors('scheduled_at');
    }

    public function test_a_new_job_with_a_technician_needs_a_date_and_logs_the_assignment(): void
    {
        $customer = $this->makeCustomer($this->tenant);
        $this->actingAsUser($this->ctx['admin']);
        $base = ['customer_id' => $customer->id, 'priority' => 'medium', 'call_type' => 'crm_call', 'assigned_technician_id' => $this->tech->id];

        $this->postJson('/api/v1/jobs', $base)->assertStatus(422)->assertJsonValidationErrors('scheduled_at');
        $this->assertSame(0, ServiceJob::withoutGlobalScopes()->count());

        $id = $this->postJson('/api/v1/jobs', $base + ['scheduled_at' => now()->toDateTimeString()])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('job_status_history', ['job_id' => $id, 'remarks' => "Assigned to {$this->tech->name}"]);

        // Logged without a technician: no date needed.
        $this->postJson('/api/v1/jobs', ['assigned_technician_id' => null] + $base)->assertCreated();

        // Auto-assign waits for a date instead of failing the new job.
        $this->postJson('/api/v1/jobs', ['assigned_technician_id' => null, 'auto_assign' => true] + $base)->assertCreated()
            ->assertJsonPath('meta.auto_assign.assigned', false);
    }

    public function test_a_follow_up_set_to_assign_later_does_not_take_the_original_technician(): void
    {
        $parent = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech, ['scheduled_at' => now(), 'status' => 'completed']);
        $this->actingAsUser($this->ctx['admin']);

        $this->postJson("/api/v1/jobs/{$parent->id}/follow-up", ['assigned_technician_id' => null])->assertCreated()
            ->assertJsonPath('data.assigned_technician_id', null);

        // Keeping the original technician needs a visit date, like any assignment.
        $this->postJson("/api/v1/jobs/{$parent->id}/follow-up", [])->assertStatus(422)->assertJsonValidationErrors('scheduled_at');
        $this->postJson("/api/v1/jobs/{$parent->id}/follow-up", ['scheduled_at' => now()->addDay()->toDateTimeString()])->assertCreated()
            ->assertJsonPath('data.assigned_technician_id', $this->tech->id);
    }
}
