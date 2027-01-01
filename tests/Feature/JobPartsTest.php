<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\NotificationLog;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Order part on a job: parts ordered and received, with the technician and office told. */
class JobPartsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $tech;

    private ServiceJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant, 'admin' => $this->admin] = $this->makeTenant();
        $this->tech = $this->makeUser($this->tenant, Role::Technician);
        $this->job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
    }

    private function sent(string $type, User $to): ?NotificationLog
    {
        return NotificationLog::withoutGlobalScopes()->where('type', $type)->where('user_id', $to->id)->where('channel', 'in_app')->latest('id')->first();
    }

    public function test_only_the_part_name_is_required(): void
    {
        $this->actingAsUser($this->admin);
        $this->postJson("/api/v1/jobs/{$this->job->id}/parts", [])->assertStatus(422)->assertJsonValidationErrors('part_name');

        $this->postJson("/api/v1/jobs/{$this->job->id}/parts", ['part_name' => ' PCB '])->assertCreated()
            ->assertJsonPath('data.part_name', 'PCB')->assertJsonPath('data.status', 'to_order');

        // Not ordered yet: nobody is told, but the job's activity shows it.
        $this->assertNull($this->sent('part_ordered', $this->tech));
        $job = $this->getJson("/api/v1/jobs/{$this->job->id}")->assertJsonCount(1, 'data.parts')->json('data');
        $this->assertContains('Part added: PCB', array_column($job['status_history'], 'remarks'));
    }

    public function test_a_job_is_found_by_the_part_code_of_a_part_ordered_for_it(): void
    {
        $other = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
        $this->actingAsUser($this->admin);
        $id = $this->postJson("/api/v1/jobs/{$this->job->id}/parts", ['part_name' => 'PCB', 'part_code' => ' LW-PCB/1200 '])->assertCreated()
            ->assertJsonPath('data.part_code', 'LW-PCB/1200')->json('data.id');
        $this->postJson("/api/v1/jobs/{$other->id}/parts", ['part_name' => 'Fan motor', 'part_code' => 'FM-88'])->assertCreated();

        // Any part of the code, with or without its separators, in the office's list and the technician's app.
        foreach (['LW-PCB/1200', 'pcb/12', 'LWPCB1200'] as $term) {
            $this->assertSame([$this->job->id], array_column($this->getJson('/api/v1/jobs?search='.urlencode($term))->assertOk()->json('data'), 'id'), $term);
        }
        $this->assertSame([$this->job->id], array_column($this->actingAsUser($this->tech)->getJson('/api/v1/jobs?search=LWPCB')->assertOk()->json('data'), 'id'));

        // An app that doesn't send the code (older Manager app) keeps it; an empty one clears it.
        $this->actingAsUser($this->admin)->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$id}", ['part_name' => 'PCB board'])->assertOk()->assertJsonPath('data.part_code', 'LW-PCB/1200');
        $this->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$id}", ['part_name' => 'PCB board', 'part_code' => ''])->assertOk()->assertJsonPath('data.part_code', null);
    }

    public function test_ordering_then_receiving_tells_the_technician_and_office_but_leaves_the_job_waiting(): void
    {
        $keeper = $this->makeUser($this->tenant, Role::StoreKeeper);
        $this->actingAsUser($this->admin)->postJson("/api/v1/jobs/{$this->job->id}/part-pending", ['note' => 'Fan motor'])->assertOk();

        $part = [
            'part_name' => 'Fan motor', 'quantity_needed' => 2, 'quantity_ordered' => 2,
            'ordered_on' => '2026-12-03', 'expected_on' => '2026-12-10', 'supplier' => 'Lloyd depot', 'reference' => 'PO-77',
        ];
        $id = $this->postJson("/api/v1/jobs/{$this->job->id}/parts", $part)->assertCreated()
            ->assertJsonPath('data.status', 'ordered')->assertJsonPath('data.expected_on', '2026-12-10')->json('data.id');
        $this->assertStringContainsString('Ordered: Fan motor × 2, expected 10 Dec', $this->sent('part_ordered', $this->tech)->message);
        $this->assertNotNull($this->sent('part_ordered', $keeper));
        $this->assertNull($this->sent('part_ordered', $this->admin), 'whoever made the change is not told');

        // Saving again without a change sends nothing new.
        $this->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$id}", $part)->assertOk();
        $this->assertSame(1, NotificationLog::withoutGlobalScopes()->where('type', 'part_ordered')->where('user_id', $this->tech->id)->where('channel', 'in_app')->count());

        $this->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$id}", $part + ['quantity_received' => 3])->assertStatus(422)->assertJsonValidationErrors('quantity_received');
        $this->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$id}", $part + ['quantity_received' => 1])->assertOk()->assertJsonPath('data.status', 'partly_received');
        $arrived = $this->sent('part_arrived', $this->tech);
        $this->assertSame('Part arrived', $arrived->title);
        $this->assertStringContainsString('1 of 2 received', $arrived->message);

        $this->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$id}", $part + ['quantity_received' => 2])->assertOk()->assertJsonPath('data.status', 'received');
        $this->assertSame('All parts arrived', $this->sent('part_arrived', $keeper)->title);

        // Releasing the job stays the admin's own "Part received".
        $this->getJson("/api/v1/jobs/{$this->job->id}")->assertJsonPath('data.status', 'part_pending');
        $this->postJson("/api/v1/jobs/{$this->job->id}/part-received")->assertOk()->assertJsonPath('data.status', 'open');
    }

    public function test_status_can_be_set_by_hand_and_changed_later(): void
    {
        $this->actingAsUser($this->admin);
        $url = "/api/v1/jobs/{$this->job->id}/parts";
        $this->postJson($url, ['part_name' => 'PCB', 'status' => 'shipped'])->assertStatus(422)->assertJsonValidationErrors('status');

        $id = $this->postJson($url, ['part_name' => 'PCB', 'status' => 'ordered'])->assertCreated()->assertJsonPath('data.status', 'ordered')->json('data.id');
        $this->assertSame('Part ordered', $this->sent('part_ordered', $this->tech)->title);

        // Marked arrived with no quantities: still arrived, and everyone is told it was the last part.
        $this->patchJson("{$url}/{$id}", ['part_name' => 'PCB', 'received_on' => now()->addDay()->toDateString()])->assertStatus(422)->assertJsonValidationErrors('received_on');
        $this->patchJson("{$url}/{$id}", ['part_name' => 'PCB', 'status' => 'received'])->assertOk()->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.received_on', now()->toDateString());
        $arrived = $this->sent('part_arrived', $this->tech);
        $this->assertSame('All parts arrived', $arrived->title);
        $this->assertStringContainsString('Arrived: PCB.', $arrived->message);

        // Changed back later: a status set by hand stays as chosen.
        $this->patchJson("{$url}/{$id}", ['part_name' => 'PCB', 'status' => 'ordered', 'quantity_received' => 1])->assertOk()->assertJsonPath('data.status', 'ordered');
    }

    public function test_job_list_filters_part_pending_jobs_by_part_order(): void
    {
        $this->actingAsUser($this->admin);
        $customer = $this->makeCustomer($this->tenant, ['phone' => '9811100077']);
        [$none, $toOrder, $ordered, $arrived] = collect(range(1, 4))->map(function () use ($customer) {
            $job = $this->makeJob($this->tenant, $customer, $this->tech);
            $this->postJson("/api/v1/jobs/{$job->id}/part-pending", ['note' => 'PCB'])->assertOk();

            return $job;
        })->all();
        $this->postJson("/api/v1/jobs/{$toOrder->id}/parts", ['part_name' => 'PCB'])->assertCreated();
        $this->postJson("/api/v1/jobs/{$ordered->id}/parts", ['part_name' => 'PCB', 'status' => 'ordered'])->assertCreated();
        $this->postJson("/api/v1/jobs/{$arrived->id}/parts", ['part_name' => 'PCB', 'status' => 'received'])->assertCreated();

        $ids = fn (string $state) => collect($this->getJson("/api/v1/jobs?part_order={$state}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$none->id, $toOrder->id], $ids('not_ordered'));
        $this->assertSame([$ordered->id], $ids('ordered'));
        $this->assertSame([$arrived->id], $ids('arrived'));
        $this->getJson('/api/v1/jobs/quick-counts')->assertJsonPath('data.part_to_order', 2);

        $row = collect($this->getJson('/api/v1/jobs')->json('data'))->firstWhere('id', $ordered->id);
        $this->assertSame([1, 0, 1], [$row['parts_count'], $row['parts_to_order_count'], $row['parts_waiting_count']]);
    }

    public function test_store_keeper_can_order_but_technician_cannot(): void
    {
        $this->actingAsUser($this->makeUser($this->tenant, Role::StoreKeeper))
            ->postJson("/api/v1/jobs/{$this->job->id}/parts", ['part_name' => 'PCB'])->assertCreated();

        $this->forgetGuards();
        $this->actingAsUser($this->tech)->postJson("/api/v1/jobs/{$this->job->id}/parts", ['part_name' => 'PCB'])->assertForbidden();
    }

    public function test_parts_of_closed_jobs_and_other_jobs_cannot_be_touched(): void
    {
        $other = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant, ['phone' => '9811100055']), $this->tech);
        $this->actingAsUser($this->admin);
        $id = $this->postJson("/api/v1/jobs/{$other->id}/parts", ['part_name' => 'PCB'])->json('data.id');
        $this->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$id}", ['part_name' => 'PCB'])->assertNotFound();
        $this->deleteJson("/api/v1/jobs/{$this->job->id}/parts/{$id}")->assertNotFound();

        $this->deleteJson("/api/v1/jobs/{$other->id}/parts/{$id}")->assertOk();
        $this->getJson("/api/v1/jobs/{$other->id}")->assertJsonCount(0, 'data.parts');

        $this->postJson("/api/v1/jobs/{$this->job->id}/cancel", ['reason' => 'Customer declined'])->assertOk();
        $this->postJson("/api/v1/jobs/{$this->job->id}/parts", ['part_name' => 'PCB'])->assertStatus(422);
    }

    public function test_warranty_cost_and_the_reordered_returned_cancelled_statuses(): void
    {
        $this->actingAsUser($this->admin)->postJson("/api/v1/jobs/{$this->job->id}/part-pending", ['note' => 'PCB'])->assertOk();
        $this->postJson("/api/v1/jobs/{$this->job->id}/parts", ['part_name' => 'PCB', 'coverage' => 'maybe'])->assertStatus(422)->assertJsonValidationErrors('coverage');
        $this->postJson("/api/v1/jobs/{$this->job->id}/parts", ['part_name' => 'PCB', 'cost' => -1])->assertStatus(422)->assertJsonValidationErrors('cost');

        $id = $this->postJson("/api/v1/jobs/{$this->job->id}/parts", ['part_name' => 'PCB', 'status' => 'ordered', 'coverage' => 'non_warranty', 'cost' => 245000])
            ->assertCreated()->assertJsonPath('data.coverage', 'non_warranty')->assertJsonPath('data.cost', 245000)->json('data.id');

        // An older app that doesn't send coverage or cost leaves them as they are.
        $this->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$id}", ['part_name' => 'PCB', 'status' => 'returned'])->assertOk()
            ->assertJsonPath('data.coverage', 'non_warranty')->assertJsonPath('data.cost', 245000);

        // Returned: not coming, so the list counts nothing and the job shows as "not ordered" again.
        $row = collect($this->getJson('/api/v1/jobs')->json('data'))->firstWhere('id', $this->job->id);
        $this->assertSame([0, 0, 0], [$row['parts_count'], $row['parts_to_order_count'], $row['parts_waiting_count']]);
        $this->assertContains($this->job->id, array_column($this->getJson('/api/v1/jobs?part_order=not_ordered')->json('data'), 'id'));

        // Re-ordered: waiting again, and the technician is told.
        $this->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$id}", ['part_name' => 'PCB', 'status' => 'reordered', 'coverage' => 'warranty', 'cost' => null])->assertOk()
            ->assertJsonPath('data.coverage', 'warranty')->assertJsonPath('data.cost', null);
        $this->assertSame('Part re-ordered', $this->sent('part_ordered', $this->tech)?->title);
        $this->assertContains($this->job->id, array_column($this->getJson('/api/v1/jobs?part_order=ordered')->json('data'), 'id'));

        // A second part cancelled doesn't hold up "all parts arrived" once the first one is in.
        $other = $this->postJson("/api/v1/jobs/{$this->job->id}/parts", ['part_name' => 'Sensor'])->json('data.id');
        $this->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$other}", ['part_name' => 'Sensor', 'status' => 'cancelled'])->assertOk();
        $this->patchJson("/api/v1/jobs/{$this->job->id}/parts/{$id}", ['part_name' => 'PCB', 'status' => 'received'])->assertOk();
        $this->assertSame('All parts arrived', $this->sent('part_arrived', $this->tech)?->title);
        $this->assertContains($this->job->id, array_column($this->getJson('/api/v1/jobs?part_order=arrived')->json('data'), 'id'));

        $remarks = array_column($this->getJson("/api/v1/jobs/{$this->job->id}")->json('data.status_history'), 'remarks');
        $this->assertContains('Part returned: PCB', $remarks);
        $this->assertContains('Part order cancelled: Sensor', $remarks);
    }
}
