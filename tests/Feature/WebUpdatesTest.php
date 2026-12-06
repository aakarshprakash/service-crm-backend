<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ActionTakenOption;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\Invoice;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Counter-bill customer details, no ₹0 bill message, group approval of claims, office job notices. */
class WebUpdatesTest extends TestCase
{
    use RefreshDatabase;

    private const GSTIN = '29ABCDE1234F1ZW'; // Karnataka, valid check digit

    private function bill(User $by, array $customer)
    {
        return $this->actingAsUser($by)->postJson('/api/v1/walk-in-bills', [
            'customer' => $customer,
            'items' => [['type' => 'service', 'description' => 'Check-up', 'quantity' => 1, 'unit_price' => 10000]],
        ]);
    }

    public function test_counter_bill_saves_optional_customer_details_and_only_fills_blanks_on_existing(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $admin = $this->makeUser($tenant, Role::Admin);

        // Only name and phone are required.
        $this->bill($admin, ['name' => 'Plain', 'phone' => '9811100001'])->assertCreated();

        $this->bill($admin, [
            'name' => 'Ravi Traders', 'phone' => '9811100002', 'address' => '12 MG Road', 'city' => 'Bengaluru',
            'pincode' => '560001', 'state' => 'Karnataka', 'gstin' => self::GSTIN,
        ])->assertCreated();
        $c = $this->inTenant($tenant, fn () => Customer::where('phone', '9811100002')->firstOrFail());
        $this->assertSame(['12 MG Road', 'Bengaluru', '560001', 'Karnataka', self::GSTIN], [$c->address, $c->city, $c->pincode, $c->state, $c->gstin]);

        // Same phone again: the city on file stays, the empty address gets filled.
        $this->inTenant($tenant, fn () => $c->update(['address' => null]));
        $this->bill($admin, ['name' => 'Ravi', 'phone' => '9811100002', 'address' => 'New shop', 'city' => 'Mysuru'])->assertCreated();
        $c->refresh();
        $this->assertSame(['New shop', 'Bengaluru'], [$c->address, $c->city]);
        $this->assertSame(1, $this->inTenant($tenant, fn () => Customer::where('phone', '9811100002')->count()));

        // A GSTIN from another state is refused.
        $this->bill($admin, ['name' => 'X', 'phone' => '9811100003', 'state' => 'Kerala', 'gstin' => self::GSTIN])
            ->assertStatus(422)->assertJsonValidationErrors('customer.gstin');
    }

    public function test_warranty_job_completed_without_charges_makes_no_bill_and_says_nothing_to_pay(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tenant->update(['settings' => array_replace_recursive($tenant->mergedSettings(), ['notifications' => ['sms' => true]])]);
        $tech = $this->makeUser($tenant, Role::Technician);
        $job = $this->makeJob($tenant, $this->makeCustomer($tenant), $tech);
        $action = $this->inTenant($tenant, fn () => ActionTakenOption::first());

        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->json('data.id');
        $this->postJson("/api/v1/visits/{$visitId}/complete", [
            'status' => 'completed', 'action_taken_id' => $action->id, 'service_summary' => 'Repaired under warranty',
            'labour_charge' => 0, 'spare_charge' => 0,
        ])->assertOk()->assertJsonPath('data.invoice', null);

        $this->assertSame(0, $this->inTenant($tenant, fn () => Invoice::count()));
        $sms = NotificationLog::where('type', 'job_completed_no_charge')->firstOrFail();
        $this->assertStringContainsString('nothing to pay', $sms->message);
        $this->assertStringNotContainsString('Invoice', $sms->message);
        $this->assertFalse(NotificationLog::where('type', 'job_completed')->exists());
    }

    public function test_group_approval_books_every_claim_or_none(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $admin = $this->makeUser($tenant, Role::Admin);
        $tech = $this->makeUser($tenant, Role::Technician);
        $claim = fn (int $amount, string $status = 'pending') => $this->inTenant($tenant, fn () => ExpenseClaim::create([
            'user_id' => $tech->id, 'expense_category_id' => ExpenseCategory::firstOrFail()->id, 'amount' => $amount,
            'claim_date' => now($tenant->timezone)->toDateString(), 'paid_from' => 'own_money', 'status' => $status,
        ]))->id;
        $a = $claim(10000);
        $b = $claim(25000);
        $decided = $claim(5000, 'rejected');

        // A notification opens one claim, whatever its status.
        $this->actingAsUser($admin)->getJson("/api/v1/expense-claims?id={$decided}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $decided);

        $this->actingAsUser($tech)->postJson('/api/v1/expense-claims/approve-group', ['ids' => [$a, $b], 'payment_method' => 'cash'])->assertForbidden();

        $this->actingAsUser($admin);
        // Own-money claims need to say how they were paid back.
        $this->postJson('/api/v1/expense-claims/approve-group', ['ids' => [$a, $b]])->assertStatus(422)->assertJsonValidationErrors('payment_method');
        // One already decided: nothing is booked.
        $this->postJson('/api/v1/expense-claims/approve-group', ['ids' => [$a, $decided], 'payment_method' => 'cash'])->assertStatus(422);
        $this->assertSame(0, $this->inTenant($tenant, fn () => Expense::count()));
        $this->assertSame('pending', $this->inTenant($tenant, fn () => ExpenseClaim::find($a))->status);

        $this->postJson('/api/v1/expense-claims/approve-group', ['ids' => [$a, $b], 'payment_method' => 'upi'])
            ->assertOk()->assertJsonPath('data.approved', 2);
        $this->assertSame(35000, (int) $this->inTenant($tenant, fn () => Expense::where('payment_method', 'upi')->sum('amount')));
        $this->assertSame(2, $this->inTenant($tenant, fn () => ExpenseClaim::where('status', 'approved')->count()));
    }

    public function test_office_is_notified_when_a_technician_starts_and_completes_a_job(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $coordinator = $this->makeUser($tenant, Role::Coordinator);
        $accountant = $this->makeUser($tenant, Role::Accountant);
        $tech = $this->makeUser($tenant, Role::Technician);
        $job = $this->makeJob($tenant, $this->makeCustomer($tenant), $tech);
        $action = $this->inTenant($tenant, fn () => ActionTakenOption::first());

        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->json('data.id');
        $this->postJson("/api/v1/visits/{$visitId}/complete", [
            'status' => 'completed', 'action_taken_id' => $action->id, 'service_summary' => 'Done', 'labour_charge' => 0,
        ])->assertOk();

        $notices = fn (User $u) => NotificationLog::where('user_id', $u->id)->where('type', 'job_status')->orderBy('id')->pluck('title')->all();
        $this->assertSame(['Service started', 'Job completed'], $notices($coordinator));
        $this->assertSame([], $notices($tech)); // not told about their own change
        $this->assertSame([], $notices($accountant)); // doesn't manage jobs

        $this->actingAsUser($coordinator)->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonPath('data.0.title', 'Job completed')->assertJsonPath('data.0.data.job_id', $job->id);
    }

    public function test_clearing_removes_only_your_own_bell_notifications(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $me = $this->makeUser($tenant, Role::Coordinator);
        $other = $this->makeUser($tenant, Role::Coordinator);
        $bell = fn (User $u, string $title) => NotificationLog::create(['tenant_id' => $tenant->id, 'user_id' => $u->id, 'type' => 'job_status',
            'channel' => 'in_app', 'title' => $title, 'message' => 'x', 'status' => 'sent'])->id;
        $one = $bell($me, 'One');
        $bell($me, 'Two');
        $theirs = $bell($other, 'Theirs');
        $sms = NotificationLog::create(['tenant_id' => $tenant->id, 'user_id' => $me->id, 'type' => 'job_completed', 'channel' => 'sms',
            'recipient' => '9800000000', 'message' => 'x', 'status' => 'sent'])->id;

        $this->actingAsUser($me);
        // Someone else's id is ignored.
        $this->postJson('/api/v1/notifications/clear', ['ids' => [$one, $theirs]])->assertOk()->assertJsonPath('data.cleared', 1);
        $this->getJson('/api/v1/notifications')->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Two');

        $this->postJson('/api/v1/notifications/clear')->assertOk()->assertJsonPath('data.cleared', 1);
        $this->getJson('/api/v1/notifications')->assertJsonCount(0, 'data')->assertJsonPath('meta.unread', 0);
        $this->assertNotNull(NotificationLog::find($theirs));
        $this->assertNotNull(NotificationLog::find($sms)); // delivery log kept
    }
}
