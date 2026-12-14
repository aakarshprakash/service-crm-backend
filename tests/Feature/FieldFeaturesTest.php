<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ActionTakenOption;
use App\Models\CashClose;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\NotificationLog;
use App\Models\ServiceJob;
use App\Support\GeoLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Technician expense claims (with the cash close), voice notes, customer location
 * sharing and the optional UPI reference.
 */
class FieldFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function setUpField(): array
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $admin = $this->makeUser($tenant, Role::Admin);
        $customer = $this->makeCustomer($tenant);
        $job = $this->makeJob($tenant, $customer, $tech);
        $category = $this->inTenant($tenant, fn () => ExpenseCategory::first());

        return compact('tenant', 'tech', 'admin', 'customer', 'job', 'category');
    }

    /** Completes a visit with a cash collection so the technician has cash in hand. */
    private function collectCash($tenant, $tech, ServiceJob $job, int $amount): void
    {
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'office'])->assertCreated()->json('data.id');
        $action = $this->inTenant($tenant, fn () => ActionTakenOption::first());
        $this->postJson("/api/v1/visits/{$visitId}/complete", [
            'status' => 'completed', 'action_taken_id' => $action->id, 'service_summary' => 'Done',
            'labour_charge' => $amount, 'payment_method' => 'cash', 'amount_collected' => $amount,
        ])->assertOk();
    }

    public function test_cash_in_hand_claim_reduces_cash_close_and_books_expense_on_approval(): void
    {
        Storage::fake('private');
        ['tenant' => $tenant, 'tech' => $tech, 'admin' => $admin, 'job' => $job, 'category' => $category] = $this->setUpField();
        $this->collectCash($tenant, $tech, $job, 150000);
        $today = now($tenant->timezone)->toDateString();

        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $claimId = $this->postJson('/api/v1/my/expenses', [
            'expense_category_id' => $category->id, 'amount' => 20000, 'claim_date' => $today,
            'paid_from' => 'cash_in_hand', 'job_id' => $job->id, 'description' => 'Fuel',
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertTrue(NotificationLog::where('user_id', $admin->id)->where('type', 'expense_claim')->exists());

        $this->postJson("/api/v1/my/expenses/{$claimId}/receipt", ['receipt' => UploadedFile::fake()->image('bill.jpg', 800, 1000)])
            ->assertOk()->assertJsonStructure(['data' => ['receipt_url']]);

        // Expected cash = 1500 collected − 200 spent.
        $this->getJson('/api/v1/accounts/cash-summary?date='.$today)->assertOk()
            ->assertJsonPath('data.expenses', 20000)->assertJsonPath('data.expected_in_hand', 130000)
            ->assertJsonCount(1, 'data.expense_claims');
        $this->getJson('/api/v1/my/expenses')->assertOk()->assertJsonPath('meta.pending_amount', 20000);

        $this->postJson('/api/v1/accounts/cash-close', ['date' => $today, 'amount_confirmed' => 130000])->assertCreated()
            ->assertJsonPath('data.total_expenses', 20000)->assertJsonPath('data.expected_in_hand', 130000);
        $this->assertNotNull($this->inTenant($tenant, fn () => ExpenseClaim::find($claimId))->cash_close_id);
        // Locked into the close: can't be withdrawn any more.
        $this->deleteJson("/api/v1/my/expenses/{$claimId}")->assertStatus(422);

        // Technicians can't approve.
        $this->postJson("/api/v1/expense-claims/{$claimId}/approve")->assertForbidden();

        $this->actingAsUser($admin);
        $this->getJson('/api/v1/expense-claims')->assertOk()->assertJsonPath('meta.pending_count', 1);
        $this->postJson("/api/v1/expense-claims/{$claimId}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        // The manager app's "Decided" list asks for several statuses at once.
        $this->getJson('/api/v1/expense-claims?status=approved,rejected')->assertOk()->assertJsonCount(1, 'data');
        $expense = $this->inTenant($tenant, fn () => Expense::firstOrFail());
        $this->assertSame([20000, 'cash', $tech->id], [$expense->amount, $expense->payment_method, $expense->user_id]);
        $this->assertTrue(NotificationLog::where('user_id', $tech->id)->where('type', 'expense_claim_decided')->exists());
        $this->postJson("/api/v1/expense-claims/{$claimId}/approve")->assertStatus(422);
    }

    public function test_a_technicians_expenses_go_on_their_balance_whatever_they_hold(): void
    {
        ['tenant' => $tenant, 'tech' => $tech, 'job' => $job, 'category' => $category] = $this->setUpField();
        $today = now($tenant->timezone)->toDateString();
        $claim = fn (int $amount, array $extra = []) => $this->postJson('/api/v1/my/expenses', $extra + [
            'expense_category_id' => $category->id, 'amount' => $amount, 'claim_date' => $today,
        ]);

        // Nothing collected yet: the office owes them. An older app still sending "own money" is the same.
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $claim(50000)->assertCreated()->assertJsonPath('data.paid_from', 'cash_in_hand');
        $claim(10000, ['paid_from' => 'own_money'])->assertCreated()->assertJsonPath('data.paid_from', 'cash_in_hand');
        $this->getJson('/api/v1/accounts/cash-summary?date='.$today)->assertJsonPath('data.expected_in_hand', -60000);

        $this->collectCash($tenant, $tech, $job, 100000);
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $this->getJson('/api/v1/accounts/cash-summary?date='.$today)->assertJsonPath('data.expected_in_hand', 40000);
    }

    public function test_a_technician_closes_a_day_when_the_office_owes_them_and_the_office_pays_it(): void
    {
        ['tenant' => $tenant, 'tech' => $tech, 'admin' => $admin, 'category' => $category] = $this->setUpField();
        $today = now($tenant->timezone)->toDateString();
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $claimId = $this->postJson('/api/v1/my/expenses', ['expense_category_id' => $category->id, 'amount' => 50000, 'claim_date' => $today])->json('data.id');

        // Nothing to hand over.
        $closeId = $this->postJson('/api/v1/accounts/cash-close', ['date' => $today, 'amount_confirmed' => 0])
            ->assertCreated()->assertJsonPath('data.expected_in_hand', -50000)->json('data.id');

        $this->forgetGuards()->actingAsUser($admin);
        $this->postJson("/api/v1/expense-claims/{$claimId}/approve")->assertOk();
        $this->patchJson("/api/v1/accounts/cash-close/{$closeId}/verify", ['amount_verified' => 0])
            ->assertOk()->assertJsonPath('data.discrepancy_amount', 0)->assertJsonPath('data.closing_balance', -50000);
        $this->postJson('/api/v1/accounts/advances', ['technician_id' => $tech->id, 'amount' => 50000, 'given_on' => $today, 'method' => 'upi'])->assertCreated();
        $this->getJson('/api/v1/accounts/ledger?technician_id='.$tech->id)->assertJsonPath('data.cash_in_hand', 0);
    }

    public function test_office_can_edit_a_pending_claim_and_the_cash_close_follows(): void
    {
        ['tenant' => $tenant, 'tech' => $tech, 'admin' => $admin, 'job' => $job, 'category' => $category] = $this->setUpField();
        $this->collectCash($tenant, $tech, $job, 100000);
        $today = now($tenant->timezone)->toDateString();
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $claim = ['expense_category_id' => $category->id, 'amount' => 30000, 'claim_date' => $today, 'paid_from' => 'cash_in_hand'];
        $claimId = $this->postJson('/api/v1/my/expenses', $claim)->json('data.id');
        $closeId = $this->postJson('/api/v1/accounts/cash-close', ['date' => $today, 'amount_confirmed' => 70000])->json('data.id');
        $this->patchJson("/api/v1/expense-claims/{$claimId}", $claim)->assertForbidden();

        $this->forgetGuards()->actingAsUser($admin);
        $edit = fn (array $changes) => $this->patchJson("/api/v1/expense-claims/{$claimId}", $changes + $claim);
        $close = fn () => $this->inTenant($tenant, fn () => CashClose::find($closeId));

        $edit(['amount' => 100000])->assertOk()->assertJsonPath('data.amount', 100000);
        $this->assertSame([100000, 0], [$close()->total_expenses, $close()->expected_in_hand]);

        // More than they collected: the office owes them the difference. "Paid from" can't be changed.
        $edit(['amount' => 120000, 'paid_from' => 'own_money'])->assertOk()->assertJsonPath('data.paid_from', 'cash_in_hand');
        $this->assertSame([120000, -20000, -20000], [$close()->total_expenses, $close()->expected_in_hand, $close()->closing_balance]);
        $this->assertTrue($this->inTenant($tenant, fn () => \App\Models\AuditLog::where('action', 'expense_claim.edited')->where('model_id', $claimId)->exists()));
        $this->assertTrue(NotificationLog::where('user_id', $tech->id)->where('type', 'expense_claim_decided')->exists());

        $this->postJson("/api/v1/expense-claims/{$claimId}/approve")->assertOk();
        $edit([])->assertStatus(422)->assertJsonValidationErrors('claim');
    }

    public function test_the_technician_edits_or_withdraws_their_own_claim_until_it_is_decided_or_closed(): void
    {
        ['tenant' => $tenant, 'tech' => $tech, 'admin' => $admin, 'job' => $job, 'category' => $category] = $this->setUpField();
        $today = now($tenant->timezone)->toDateString();
        $this->actingAsUser($tech);
        $claim = ['expense_category_id' => $category->id, 'amount' => 30000, 'claim_date' => $today];
        $claimId = $this->postJson('/api/v1/my/expenses', $claim)->json('data.id');

        $this->patchJson("/api/v1/my/expenses/{$claimId}", ['amount' => 45000, 'job_id' => $job->id, 'description' => 'Parking too'] + $claim)->assertOk()
            ->assertJsonPath('data.amount', 45000)->assertJsonPath('data.job.id', $job->id)->assertJsonPath('data.description', 'Parking too');
        $this->getJson('/api/v1/my/expenses')->assertJsonPath('meta.pending_amount', 45000);
        $this->assertTrue($this->inTenant($tenant, fn () => \App\Models\AuditLog::where('action', 'expense_claim.edited_by_claimant')->where('model_id', $claimId)->exists()));
        $this->patchJson("/api/v1/my/expenses/{$claimId}", ['amount' => 0] + $claim)->assertStatus(422)->assertJsonValidationErrors('amount');

        // Someone else's claim isn't theirs to change, nor is a job that isn't theirs.
        $other = $this->makeUser($tenant, Role::Technician);
        $this->forgetGuards()->actingAsUser($other)->patchJson("/api/v1/my/expenses/{$claimId}", $claim)->assertNotFound();
        $otherJob = $this->makeJob($tenant, $this->makeCustomer($tenant), $other);
        $this->forgetGuards()->actingAsUser($tech)->patchJson("/api/v1/my/expenses/{$claimId}", ['job_id' => $otherJob->id] + $claim)->assertStatus(422)->assertJsonValidationErrors('job_id');

        // Once decided it can't change.
        $this->forgetGuards()->actingAsUser($admin)->postJson("/api/v1/expense-claims/{$claimId}/approve")->assertOk();
        $this->forgetGuards()->actingAsUser($tech)->patchJson("/api/v1/my/expenses/{$claimId}", $claim)->assertStatus(422)->assertJsonValidationErrors('claim');
        $this->deleteJson("/api/v1/my/expenses/{$claimId}")->assertStatus(422);

        // A pending one in a submitted cash close is the office's to correct.
        $this->collectCash($tenant, $tech, $job, 100000);
        $this->punchIn($tech);
        $this->forgetGuards()->actingAsUser($tech);
        $inClose = $this->postJson('/api/v1/my/expenses', $claim)->json('data.id');
        $this->postJson('/api/v1/accounts/cash-close', ['date' => $today, 'amount_confirmed' => 25000])->assertCreated();
        $this->patchJson("/api/v1/my/expenses/{$inClose}", ['amount' => 1000] + $claim)->assertStatus(422)->assertJsonValidationErrors('claim');

        // A pending one outside a close can be withdrawn.
        $loose = $this->postJson('/api/v1/my/expenses', ['claim_date' => now($tenant->timezone)->toDateString()] + $claim)->json('data.id');
        $this->deleteJson("/api/v1/my/expenses/{$loose}")->assertOk();
    }

    public function test_rejecting_a_claim_in_a_submitted_close_puts_the_cash_back(): void
    {
        ['tenant' => $tenant, 'tech' => $tech, 'admin' => $admin, 'job' => $job, 'category' => $category] = $this->setUpField();
        $this->collectCash($tenant, $tech, $job, 100000);
        $today = now($tenant->timezone)->toDateString();
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $claimId = $this->postJson('/api/v1/my/expenses', ['expense_category_id' => $category->id, 'amount' => 30000, 'claim_date' => $today, 'paid_from' => 'cash_in_hand'])->json('data.id');
        $closeId = $this->postJson('/api/v1/accounts/cash-close', ['date' => $today, 'amount_confirmed' => 70000])->json('data.id');

        $this->actingAsUser($admin);
        $this->postJson("/api/v1/expense-claims/{$claimId}/reject")->assertStatus(422)->assertJsonValidationErrors('note');
        $this->postJson("/api/v1/expense-claims/{$claimId}/reject", ['note' => 'No bill'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->getJson("/api/v1/accounts/cash-close/{$closeId}")->assertOk()
            ->assertJsonPath('data.close.expected_in_hand', 100000)->assertJsonPath('data.close.total_expenses', 0);
        $this->assertSame(0, $this->inTenant($tenant, fn () => Expense::count()));
    }

    public function test_office_decides_pending_claims_before_taking_the_cash(): void
    {
        ['tenant' => $tenant, 'tech' => $tech, 'admin' => $admin, 'job' => $job, 'category' => $category] = $this->setUpField();
        $this->collectCash($tenant, $tech, $job, 100000);
        $today = now($tenant->timezone)->toDateString();
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $claim = ['expense_category_id' => $category->id, 'amount' => 30000, 'claim_date' => $today, 'paid_from' => 'cash_in_hand'];
        $claimId = $this->postJson('/api/v1/my/expenses', $claim)->json('data.id');

        // On the technician's behalf: not while the claim is undecided.
        $this->actingAsUser($admin);
        $onBehalf = ['date' => $today, 'amount_confirmed' => 70000, 'technician_id' => $tech->id];
        $this->postJson('/api/v1/accounts/cash-close', $onBehalf)->assertStatus(422)->assertJsonValidationErrors('date');
        $this->assertSame(0, $this->inTenant($tenant, fn () => CashClose::count()));
        $this->postJson("/api/v1/expense-claims/{$claimId}/approve")->assertOk();
        $this->postJson('/api/v1/accounts/cash-close', $onBehalf)->assertCreated()->assertJsonPath('data.expected_in_hand', 70000);

        // The technician can still submit with a pending claim; verifying it waits for the decision.
        $other = $this->makeUser($tenant, Role::Technician);
        $this->collectCash($tenant, $other, $this->makeJob($tenant, $this->makeCustomer($tenant, ['phone' => '9822222222']), $other), 100000);
        $this->punchIn($other);
        $this->forgetGuards()->actingAsUser($other);
        $otherClaim = $this->postJson('/api/v1/my/expenses', $claim)->assertCreated()->json('data.id');
        $closeId = $this->postJson('/api/v1/accounts/cash-close', ['date' => $today, 'amount_confirmed' => 70000])->assertCreated()->json('data.id');

        $this->forgetGuards()->actingAsUser($admin);
        $this->patchJson("/api/v1/accounts/cash-close/{$closeId}/verify", ['amount_verified' => 70000])
            ->assertStatus(422)->assertJsonValidationErrors('amount_verified');
        // Rejected: the money is owed again.
        $this->postJson("/api/v1/expense-claims/{$otherClaim}/reject", ['note' => 'No bill'])->assertOk();
        $this->patchJson("/api/v1/accounts/cash-close/{$closeId}/verify", ['amount_verified' => 100000])->assertOk()->assertJsonPath('data.discrepancy_amount', 0);
    }

    public function test_an_approved_claim_can_be_reverted_and_decided_again(): void
    {
        ['tenant' => $tenant, 'tech' => $tech, 'admin' => $admin, 'job' => $job, 'category' => $category] = $this->setUpField();
        $this->collectCash($tenant, $tech, $job, 100000);
        $today = now($tenant->timezone)->toDateString();
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $cashClaim = $this->postJson('/api/v1/my/expenses', ['expense_category_id' => $category->id, 'amount' => 30000, 'claim_date' => $today, 'paid_from' => 'cash_in_hand'])->json('data.id');
        $ownClaim = $this->postJson('/api/v1/my/expenses', ['expense_category_id' => $category->id, 'amount' => 5000, 'claim_date' => $today])->json('data.id');

        $this->forgetGuards()->actingAsUser($admin);
        $this->postJson("/api/v1/expense-claims/{$cashClaim}/approve")->assertOk();
        $this->assertSame(1, $this->inTenant($tenant, fn () => Expense::count()));

        // A reason is needed, and only approved claims can be reverted.
        $this->postJson("/api/v1/expense-claims/{$cashClaim}/revert")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/expense-claims/{$ownClaim}/revert", ['reason' => 'Wrong one'])->assertStatus(422)->assertJsonValidationErrors('claim');

        $this->postJson("/api/v1/expense-claims/{$cashClaim}/revert", ['reason' => 'Approved by mistake'])->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertSame(0, $this->inTenant($tenant, fn () => Expense::count()));
        $this->assertTrue($this->inTenant($tenant, fn () => \App\Models\AuditLog::where('action', 'expense_claim.reverted')->where('model_id', $cashClaim)->exists()));
        // Still on their balance (waiting claims count too), so what the technician hands over doesn't change.
        $this->getJson("/api/v1/accounts/cash-summary?technician_id={$tech->id}&date={$today}")->assertOk()->assertJsonPath('data.expected_in_hand', 65000);
        $this->postJson("/api/v1/expense-claims/{$cashClaim}/revert", ['reason' => 'Again'])->assertStatus(422);

        // Filters for the cash screen: technicians, dates; totals per status follow them.
        $this->getJson('/api/v1/expense-claims?role=technician')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.totals.pending.count', 2)->assertJsonPath('meta.totals.pending.amount', 35000);
        $this->getJson('/api/v1/expense-claims?from='.now($tenant->timezone)->addDay()->toDateString())->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/expense-claims?role=accountant')->assertOk()->assertJsonCount(0, 'data');

        $this->postJson("/api/v1/expense-claims/{$cashClaim}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(1, $this->inTenant($tenant, fn () => Expense::count()));
    }

    public function test_claim_rules_and_office_staff_are_paid_back_on_approval(): void
    {
        ['tenant' => $tenant, 'tech' => $tech, 'admin' => $admin, 'category' => $category] = $this->setUpField();
        $other = $this->makeUser($tenant, Role::Technician);
        $otherJob = $this->makeJob($tenant, $this->makeCustomer($tenant, ['phone' => '9811111111']), $other);
        $today = now($tenant->timezone)->toDateString();

        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $this->postJson('/api/v1/my/expenses', ['expense_category_id' => $category->id, 'amount' => 5000, 'claim_date' => $today, 'job_id' => $otherJob->id])
            ->assertStatus(422)->assertJsonValidationErrors('job_id');
        $this->postJson('/api/v1/my/expenses', ['expense_category_id' => $category->id, 'amount' => 5000, 'claim_date' => now()->addDays(3)->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('claim_date');

        // Office staff hold no company cash: theirs is paid back when approved, a way to pay it is needed.
        $this->actingAsUser($admin);
        $claimId = $this->postJson('/api/v1/my/expenses', ['expense_category_id' => $category->id, 'amount' => 5000, 'claim_date' => $today, 'paid_from' => 'cash_in_hand'])
            ->assertCreated()->assertJsonPath('data.paid_from', 'own_money')->json('data.id');
        $this->postJson("/api/v1/expense-claims/{$claimId}/approve")->assertStatus(422)->assertJsonValidationErrors('payment_method');
        $this->postJson("/api/v1/expense-claims/{$claimId}/approve", ['payment_method' => 'upi'])->assertOk();
        $this->assertSame('upi', $this->inTenant($tenant, fn () => Expense::firstOrFail())->payment_method);
    }

    public function test_voice_notes_upload_play_and_delete(): void
    {
        Storage::fake('private');
        ['tenant' => $tenant, 'tech' => $tech, 'job' => $job] = $this->setUpField();
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'office'])->json('data.id');

        $this->postJson("/api/v1/visits/{$visitId}/voice-notes", ['audio' => UploadedFile::fake()->create('x.exe', 10, 'application/x-msdownload')])
            ->assertStatus(422)->assertJsonValidationErrors('audio');
        $note = $this->postJson("/api/v1/visits/{$visitId}/voice-notes", ['audio' => UploadedFile::fake()->create('note.m4a', 120, 'audio/mp4'), 'duration' => 14])
            ->assertCreated()->assertJsonPath('data.duration_seconds', 14)->json('data');

        $this->getJson("/api/v1/visits/{$visitId}")->assertJsonCount(1, 'data.voice_notes');
        $this->getJson("/api/v1/jobs/{$job->id}")->assertJsonCount(1, 'data.voice_notes');
        $this->get($note['url'])->assertOk();

        $this->deleteJson("/api/v1/visits/{$visitId}/voice-notes/{$note['id']}")->assertOk();
        $this->assertCount(0, Storage::disk('private')->allFiles());
    }

    public function test_customer_location_from_link_office_and_technician(): void
    {
        ['tenant' => $tenant, 'tech' => $tech, 'admin' => $admin, 'customer' => $customer, 'job' => $job] = $this->setUpField();

        $this->actingAsUser($admin);
        $this->postJson("/api/v1/jobs/{$job->id}/location", ['link' => 'hello there'])->assertStatus(422)->assertJsonValidationErrors('link');
        $this->postJson("/api/v1/jobs/{$job->id}/location", ['link' => 'https://maps.google.com/?q=12.9716,77.5946'])
            ->assertOk()->assertJsonPath('data.lat', 12.9716)->assertJsonPath('data.location_source', 'office');
        $this->assertTrue(NotificationLog::where('user_id', $tech->id)->where('type', 'job_location')->exists());

        // Link for the customer to share their live location.
        $link = $this->postJson("/api/v1/jobs/{$job->id}/location-request", ['send' => true])->assertOk()->json('data.link');
        $token = basename($link);
        $this->getJson("/api/v1/jobs/{$job->id}")->assertJsonMissingPath('data.location_token');

        $this->forgetGuards();
        $this->getJson("/api/v1/share-location/{$token}")->assertOk()->assertJsonPath('data.call_id', $job->crm_call_id);
        $this->postJson("/api/v1/share-location/{$token}", ['lat' => 13.0, 'lng' => 77.6, 'accuracy' => 12])->assertOk();
        $fresh = $this->inTenant($tenant, fn () => Customer::find($customer->id));
        $this->assertSame([13.0, 77.6, 'customer'], [$fresh->lat, $fresh->lng, $fresh->location_source]);
        $this->getJson('/api/v1/share-location/'.str_repeat('a', 40))->assertNotFound();

        // Technician on site.
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'office'])->json('data.id');
        $this->postJson("/api/v1/visits/{$visitId}/customer-location", ['lat' => 12.5, 'lng' => 77.1])->assertOk()->assertJsonPath('data.location_source', 'technician');
    }

    public function test_geo_link_parsing_and_short_link_expansion(): void
    {
        $this->assertSame(['lat' => 12.9716, 'lng' => 77.5946], GeoLink::parse('https://maps.google.com/?q=12.9716,77.5946'));
        $this->assertSame(['lat' => 12.97, 'lng' => 77.59], GeoLink::parse('https://www.google.com/maps/place/Shop/@12.9,77.5,17z/data=!3m1!4b1!4m5!3m4!1s0x0:0x0!8m2!3d12.97!4d77.59'));
        $this->assertSame(['lat' => 12.9, 'lng' => 77.5], GeoLink::parse(' 12.9 , 77.5 '));
        $this->assertNull(GeoLink::parse('https://example.com/?q=hello'));

        Http::fake([
            'maps.app.goo.gl/*' => Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/X/data=!3d12.95!4d77.61']),
        ]);
        $this->assertSame(['lat' => 12.95, 'lng' => 77.61], GeoLink::resolve('https://maps.app.goo.gl/abc123'));
        // Never follows links to other hosts.
        $this->assertNull(GeoLink::resolve('https://evil.example.com/redirect'));
    }

    public function test_upi_payment_without_reference_is_accepted(): void
    {
        ['tenant' => $tenant, 'tech' => $tech, 'job' => $job] = $this->setUpField();
        $this->punchIn($tech);
        $this->actingAsUser($tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'office'])->json('data.id');
        $action = $this->inTenant($tenant, fn () => ActionTakenOption::first());
        $this->postJson("/api/v1/visits/{$visitId}/complete", [
            'status' => 'completed', 'action_taken_id' => $action->id, 'service_summary' => 'Done',
            'labour_charge' => 50000, 'payment_method' => 'upi', 'amount_collected' => 50000,
        ])->assertOk()->assertJsonPath('data.payment.method', 'upi');
    }

    public function test_failed_notification_does_not_fail_the_save(): void
    {
        // UAT 2026-12-01: notification_logs was missing, so saves returned 500 after saving and users re-submitted.
        ['tenant' => $tenant, 'tech' => $tech, 'job' => $job, 'category' => $category] = $this->setUpField();
        $failures = 0;
        NotificationLog::creating(function () use (&$failures) {
            $failures++;
            throw new \RuntimeException('notification_logs is missing');
        });

        $this->punchIn($tech);
        $this->actingAsUser($tech)->postJson('/api/v1/my/expenses', [
            'expense_category_id' => $category->id, 'amount' => 20000, 'claim_date' => now($tenant->timezone)->toDateString(),
            'paid_from' => 'own_money', 'job_id' => $job->id,
        ])->assertCreated();

        $this->assertGreaterThan(0, $failures);
        $this->assertSame(1, ExpenseClaim::count());
    }
}
