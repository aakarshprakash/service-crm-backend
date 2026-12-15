<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ApprovalQueue;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The office's approvals page: what waits for whom, oldest first, and the morning reminder. */
class ApprovalQueueTest extends TestCase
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
        $this->tech = $this->punchIn($this->makeUser($this->tenant, Role::Technician));
    }

    /** A job with one visit the technician closed as $status. */
    private function leftAs(string $status): ServiceJob
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
        $this->forgetGuards()->actingAsUser($this->tech);
        $visit = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'office'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/visits/{$visit}/complete", ['status' => $status, 'service_summary' => 'Needs another look'])->assertOk();

        return $job->fresh();
    }

    private function cancelRequested(string $since): ServiceJob
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
        ServiceJob::withoutGlobalScopes()->whereKey($job->id)->update([
            'status' => 'cancel_requested', 'cancel_reason' => 'Customer sold the unit', 'cancel_requested_by' => $this->tech->id, 'cancel_requested_at' => $since,
        ]);

        return $job;
    }

    private function claim(string $since): ExpenseClaim
    {
        return $this->inTenant($this->tenant, function () use ($since) {
            $claim = ExpenseClaim::create([
                'user_id' => $this->tech->id, 'expense_category_id' => ExpenseCategory::create(['name' => 'Fuel', 'is_active' => true])->id,
                'claim_date' => now()->toDateString(), 'amount' => 25000, 'paid_from' => 'cash_in_hand', 'status' => 'pending', 'description' => 'Petrol',
            ]);
            $claim->forceFill(['created_at' => $since])->save();

            return $claim;
        });
    }

    public function test_each_role_sees_what_it_decides_oldest_first(): void
    {
        $asked = $this->leftAs('pending');
        $this->forgetGuards()->actingAsUser($this->tech);
        $this->postJson("/api/v1/jobs/{$asked->id}/resume-request", ['note' => 'Customer is home now'])->assertOk();
        $blocked = $this->leftAs('pending');
        $this->leftAs('part_pending'); // waits for a part, not for the office
        $newer = $this->cancelRequested(now()->subHours(2)->toDateTimeString());
        $older = $this->cancelRequested(now()->subDays(3)->toDateTimeString());
        $this->claim(now()->subDays(2)->toDateTimeString());

        $this->forgetGuards()->actingAsUser($this->ctx['admin']);
        $data = $this->getJson('/api/v1/approvals')->assertOk()->json('data');

        $this->assertSame(['cancel', 'resume', 'blocked', 'claims', 'cash', 'leave'], array_keys($data['kinds']));
        $this->assertSame([$older->id, $newer->id], array_column($data['kinds']['cancel']['items'], 'id'));
        $this->assertSame('Customer sold the unit', $data['kinds']['cancel']['items'][0]['note']);
        $this->assertSame([$asked->id], array_column($data['kinds']['resume']['items'], 'id'));
        $this->assertSame('Customer is home now', $data['kinds']['resume']['items'][0]['note']);
        $this->assertSame([$blocked->id], array_column($data['kinds']['blocked']['items'], 'id'));
        $this->assertSame(1, $data['kinds']['claims']['count']);
        $this->assertSame(25000, $data['kinds']['claims']['items'][0]['amount']);
        $this->assertSame(5, $data['total']);
        $this->assertSame($data['kinds']['cancel']['oldest'], $data['oldest']);

        // A coordinator decides jobs and leave, not money.
        $this->forgetGuards()->actingAsUser($this->makeUser($this->tenant, Role::Coordinator));
        $this->assertSame(['cancel', 'resume', 'blocked', 'leave'], array_keys($this->getJson('/api/v1/approvals')->assertOk()->json('data.kinds')));

        // An accountant decides money, not jobs.
        $this->forgetGuards()->actingAsUser($this->makeUser($this->tenant, Role::Accountant));
        $this->assertSame(['claims', 'cash'], array_keys($this->getJson('/api/v1/approvals')->assertOk()->json('data.kinds')));

        $this->forgetGuards()->actingAsUser($this->tech);
        $this->getJson('/api/v1/approvals')->assertForbidden();
    }

    public function test_a_decision_takes_the_job_off_the_page(): void
    {
        $job = $this->leftAs('pending');
        $this->forgetGuards()->actingAsUser($this->ctx['admin']);
        $this->assertSame(1, $this->getJson('/api/v1/approvals')->json('data.kinds.blocked.count'));

        $this->postJson("/api/v1/jobs/{$job->id}/resume/approve")->assertOk();
        $this->assertSame(0, $this->getJson('/api/v1/approvals')->json('data.kinds.blocked.count'));
    }

    public function test_no_resume_rows_when_the_company_does_not_ask_for_approval(): void
    {
        $this->leftAs('pending');
        $this->tenant->update(['settings' => array_replace_recursive($this->tenant->fresh()->mergedSettings(), ['jobs' => ['resume_needs_approval' => false]])]);

        $this->forgetGuards()->actingAsUser($this->ctx['admin']);
        $data = $this->getJson('/api/v1/approvals')->assertOk()->json('data.kinds');
        $this->assertSame(0, $data['resume']['count']);
        $this->assertSame(0, $data['blocked']['count']);
    }

    public function test_the_morning_reminder_names_only_what_waited_over_a_day(): void
    {
        $this->cancelRequested(now()->subDays(2)->toDateTimeString());
        $this->cancelRequested(now()->subHours(3)->toDateTimeString());
        $this->claim(now()->subHours(3)->toDateTimeString());
        $accountant = $this->makeUser($this->tenant, Role::Accountant);

        $told = $this->inTenant($this->tenant, fn () => app(ApprovalQueue::class)->remindApprovers(app(NotificationService::class)));

        $this->assertGreaterThanOrEqual(1, $told);
        $this->assertDatabaseHas('notification_logs', [
            'user_id' => $this->ctx['admin']->id, 'type' => 'approvals_waiting', 'channel' => 'in_app',
            'message' => 'Waiting over a day: 1 cancellation(s).',
        ]);
        // The accountant's only item is a few hours old.
        $this->assertDatabaseMissing('notification_logs', ['user_id' => $accountant->id, 'type' => 'approvals_waiting']);
        $this->assertDatabaseMissing('notification_logs', ['user_id' => $this->tech->id, 'type' => 'approvals_waiting']);
    }
}
