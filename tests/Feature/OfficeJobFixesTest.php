<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ActionTakenOption;
use App\Models\Invoice;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Office bills a job in any status (closed without charges, cancelled, not yet visited); "Part pending" can't be closed as completed; reopening a completed job. */
class OfficeJobFixesTest extends TestCase
{
    use RefreshDatabase;

    /** A job the technician closed with the given action, status and charges. */
    private function closedJob(Tenant $tenant, User $tech, string $action = 'SOLVED', string $status = 'completed', int $labour = 0)
    {
        $job = $this->makeJob($tenant, $this->makeCustomer($tenant), $tech);
        $actionId = $this->inTenant($tenant, fn () => ActionTakenOption::create(['name' => $action, 'is_active' => true])->id);
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->json('data.id');
        $response = $this->postJson("/api/v1/visits/{$visitId}/complete", array_filter([
            'status' => $status, 'action_taken_id' => $actionId, 'service_summary' => 'Done',
            'labour_charge' => $labour, 'spare_charge' => 0, 'payment_method' => $labour ? 'credit' : null,
        ], fn ($v) => $v !== null));

        return [$job, $response];
    }

    public function test_office_bills_a_job_closed_without_charges_once(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $admin = $this->makeUser($tenant, Role::Admin);
        [$job] = $this->closedJob($tenant, $tech);
        $this->assertSame(0, $this->inTenant($tenant, fn () => Invoice::count()));

        $bill = ['items' => [
            ['type' => 'service', 'description' => 'Gas top-up', 'quantity' => 1, 'unit_price' => 50000],
            ['type' => 'part', 'description' => 'Capacitor', 'quantity' => 1, 'unit_price' => 25000],
        ], 'is_gst' => false, 'payment_method' => 'credit'];

        // The technician can't, and an empty bill is refused.
        $this->actingAsUser($tech)->postJson("/api/v1/jobs/{$job->id}/invoice", $bill)->assertForbidden();
        $this->actingAsUser($admin)->postJson("/api/v1/jobs/{$job->id}/invoice", ['items' => []])->assertStatus(422);

        $this->postJson("/api/v1/jobs/{$job->id}/invoice", $bill)->assertCreated()->assertJsonPath('data.job_id', $job->id);
        $invoice = $this->inTenant($tenant, fn () => Invoice::where('job_id', $job->id)->firstOrFail());
        $this->assertSame([50000, 25000, 75000, 'job', $job->customer_id], [(int) $invoice->total_service_charge, (int) $invoice->total_spare_charge, (int) $invoice->total_amount, $invoice->source, $invoice->customer_id]);
        $this->assertSame(75000, (int) $invoice->balance_amount);
        $this->getJson("/api/v1/invoices/{$invoice->id}/pdf")->assertOk();

        // A second bill for the same job is refused.
        $this->postJson("/api/v1/jobs/{$job->id}/invoice", $bill)->assertStatus(422);
        $this->assertSame(1, $this->inTenant($tenant, fn () => Invoice::count()));

        // A later visit can't put charges on the office's bill (they would be lost), but can close without them.
        $this->postJson("/api/v1/jobs/{$job->id}/reopen", ['status' => 'pending', 'note' => 'Recheck', 'password' => self::PASSWORD])->assertOk();
        $this->actingAsUser($tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->assertSuccessful()->json('data.id');
        $action = $this->inTenant($tenant, fn () => ActionTakenOption::where('name', 'SOLVED')->value('id'));
        $close = ['status' => 'completed', 'action_taken_id' => $action, 'service_summary' => 'Rechecked', 'spare_charge' => 0];
        $this->postJson("/api/v1/visits/{$visitId}/complete", $close + ['labour_charge' => 10000, 'payment_method' => 'credit'])
            ->assertStatus(422)->assertJsonValidationErrors('labour_charge');
        $this->postJson("/api/v1/visits/{$visitId}/complete", $close + ['labour_charge' => 0])->assertOk();
        $this->assertSame(75000, (int) $invoice->fresh()->total_amount);
    }

    public function test_office_bills_a_job_in_any_status_even_cancelled_or_unvisited(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $admin = $this->makeUser($tenant, Role::Admin);
        $bill = ['items' => [['type' => 'service', 'description' => 'Site inspection', 'quantity' => 1, 'unit_price' => 30000]], 'is_gst' => false, 'payment_method' => 'credit'];

        // No visit at all yet.
        $open = $this->makeJob($tenant, $this->makeCustomer($tenant), $tech);
        $this->actingAsUser($admin)->postJson("/api/v1/jobs/{$open->id}/invoice", $bill)->assertCreated();

        // Cancelled.
        $cancelled = $this->makeJob($tenant, $this->makeCustomer($tenant), $tech);
        $this->postJson("/api/v1/jobs/{$cancelled->id}/cancel", ['reason' => 'Customer declined after inspection'])->assertOk();
        $this->assertSame('cancelled', $cancelled->fresh()->status->value);
        $this->postJson("/api/v1/jobs/{$cancelled->id}/invoice", $bill)->assertCreated()->assertJsonPath('data.job_id', $cancelled->id);

        // Still one bill per job.
        $this->postJson("/api/v1/jobs/{$cancelled->id}/invoice", $bill)->assertStatus(422);
        $this->assertSame(2, $this->inTenant($tenant, fn () => Invoice::count()));
    }

    public function test_jobs_list_filters_by_brand(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $admin = $this->makeUser($tenant, Role::Admin);
        [$lloyd, $voltas] = $this->inTenant($tenant, fn () => [\App\Models\Brand::create(['name' => 'LLOYD']), \App\Models\Brand::create(['name' => 'VOLTAS'])]);
        $jobFor = function ($brand) use ($tenant) {
            $job = $this->makeJob($tenant, $customer = $this->makeCustomer($tenant));
            $unit = $this->inTenant($tenant, fn () => \App\Models\CustomerProduct::create(['customer_id' => $customer->id, 'brand_id' => $brand->id]));
            $this->inTenant($tenant, fn () => $job->update(['customer_product_id' => $unit->id]));

            return $job;
        };
        $a = $jobFor($lloyd);
        $jobFor($voltas);

        $this->actingAsUser($admin)->getJson("/api/v1/jobs?brand_id={$lloyd->id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $a->id);
        $this->getJson('/api/v1/jobs')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_assigning_the_same_technician_again_logs_once(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $admin = $this->makeUser($tenant, Role::Admin);
        $tech = $this->makeUser($tenant, Role::Technician);
        $job = $this->makeJob($tenant, $this->makeCustomer($tenant));
        $assigned = fn () => $this->inTenant($tenant, fn () => \App\Models\JobStatusHistory::where('job_id', $job->id)->where('remarks', 'like', 'Assigned%')->count());
        $when = now()->addDay()->startOfHour()->toIso8601String();

        $this->actingAsUser($admin);
        $this->patchJson("/api/v1/jobs/{$job->id}/assign", ['technician_id' => $tech->id, 'scheduled_at' => $when])->assertOk();
        $this->patchJson("/api/v1/jobs/{$job->id}/assign", ['technician_id' => $tech->id, 'scheduled_at' => $when])->assertOk();
        $this->patchJson("/api/v1/jobs/{$job->id}/assign", ['technician_id' => $tech->id])->assertOk();
        $this->assertSame(1, $assigned());

        // A new visit time is a real change and is recorded.
        $this->patchJson("/api/v1/jobs/{$job->id}/assign", ['technician_id' => $tech->id, 'scheduled_at' => now()->addDays(2)->startOfHour()->toIso8601String()])->assertOk();
        $this->assertSame(2, $assigned());
    }

    public function test_visit_with_part_pending_action_cannot_be_closed_as_completed(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);

        [$job, $response] = $this->closedJob($tenant, $tech, 'PART PENDING');
        $response->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertNotSame('completed', $job->fresh()->status->value);
    }

    public function test_office_edits_a_completed_job_and_sets_status_only_while_switched_on(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $admin = $this->makeUser($tenant, Role::Admin);
        [$job] = $this->closedJob($tenant, $tech);
        $finished = $job->fresh()->completed_at->toIso8601String();
        $set = fn (string $status) => $this->postJson("/api/v1/jobs/{$job->id}/status", ['status' => $status, 'reason' => 'Office check']);
        $edit = ['priority' => 'high', 'reason' => 'Serial number mismatch'];

        // Both switches start off.
        $this->actingAsUser($admin)->patchJson("/api/v1/jobs/{$job->id}", $edit)->assertStatus(422);
        $set('pending')->assertStatus(422);

        $this->putJson('/api/v1/settings/preferences', ['jobs' => ['edit_completed' => true, 'manual_status' => true]])->assertOk();
        $this->patchJson("/api/v1/jobs/{$job->id}", ['priority' => 'high'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->patchJson("/api/v1/jobs/{$job->id}", $edit)->assertOk();
        $this->assertSame(['completed', $finished], [$job->fresh()->status->value, $job->fresh()->completed_at->toIso8601String()]);
        $this->assertDatabaseHas('job_status_history', ['job_id' => $job->id, 'remarks' => 'Edited after completion: Serial number mismatch']);

        // Reopened and completed again by the office: the technician's finishing time comes back.
        $set('pending')->assertOk();
        $this->assertNull($job->fresh()->completed_at);
        $this->travel(2)->hours();
        $this->postJson("/api/v1/jobs/{$job->id}/status", ['status' => 'completed'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $set('completed')->assertOk();
        $this->assertEqualsWithDelta(strtotime($finished), $job->fresh()->completed_at->timestamp, 2);

        // Technicians can't, and a running visit is the technician's to close.
        $this->actingAsUser($tech);
        $set('pending')->assertForbidden();
        $this->actingAsUser($admin);
        $set('pending')->assertOk();
        $this->actingAsUser($tech)->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->assertSuccessful();
        $this->actingAsUser($admin);
        $set('completed')->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_completed_job_reopens_as_part_pending_only_with_the_password(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $admin = $this->makeUser($tenant, Role::Admin);
        [$job] = $this->closedJob($tenant, $tech);
        $this->assertSame('completed', $job->fresh()->status->value);

        $this->actingAsUser($admin);
        $this->postJson("/api/v1/jobs/{$job->id}/reopen", ['status' => 'part_pending', 'note' => 'Compressor awaited', 'password' => 'wrong'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->assertSame('completed', $job->fresh()->status->value);

        $this->postJson("/api/v1/jobs/{$job->id}/reopen", ['status' => 'part_pending', 'note' => 'Compressor awaited', 'password' => self::PASSWORD])->assertOk();
        $job = $job->fresh();
        $this->assertSame(['part_pending', 'Compressor awaited', null], [$job->status->value, $job->part_pending_note, $job->completed_at]);

        // Only completed jobs reopen.
        $this->postJson("/api/v1/jobs/{$job->id}/reopen", ['status' => 'pending', 'note' => 'x', 'password' => self::PASSWORD])->assertStatus(422);
        // The part arriving puts it back in the technician's queue as usual.
        $this->partArrived($job->id);
        $this->postJson("/api/v1/jobs/{$job->id}/part-received")->assertOk();
        $this->assertSame('pending', ServiceJob::find($job->id)->status->value);
    }
}
