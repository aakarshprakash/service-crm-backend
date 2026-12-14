<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ActionTakenOption;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CashClose;
use App\Models\CashDeposit;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Editing bills behind the password-protected Settings switch, billing a job under its technician, and
 * reverting a technician's cash handover made by mistake.
 */
class InvoiceEditTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant] = $this->makeTenant();
        $this->admin = $this->makeUser($this->tenant, Role::Admin);
        $this->tech = $this->makeUser($this->tenant, Role::Technician);
    }

    private function today(): string
    {
        return now($this->tenant->timezone)->toDateString();
    }

    private function switchEditing(bool $on): void
    {
        $this->actingAsUser($this->admin)->putJson('/api/v1/invoice-edit', ['enabled' => $on, 'password' => self::PASSWORD])->assertOk()->assertJsonPath('data.enabled', $on);
    }

    private function stockAt(int $itemId): float
    {
        return (float) $this->inTenant($this->tenant, fn () => InventoryStock::where('item_id', $itemId)->where('branch_id', Branch::first()->id)->value('quantity_available'));
    }

    /** A job the technician closed with a service charge, billed from the visit. */
    private function visitBilledJob(int $labour): ServiceJob
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
        $action = $this->inTenant($this->tenant, fn () => ActionTakenOption::create(['name' => 'SOLVED', 'is_active' => true])->id);
        $this->punchIn($this->tech);
        $this->forgetGuards()->actingAsUser($this->tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->json('data.id');
        $this->postJson("/api/v1/visits/{$visitId}/complete", [
            'status' => 'pending', 'action_taken_id' => $action, 'service_summary' => 'Done', 'labour_charge' => $labour, 'spare_charge' => 0, 'payment_method' => 'credit',
        ])->assertOk();
        $this->forgetGuards();

        return $job;
    }

    public function test_the_switch_needs_the_admins_password_and_guards_editing(): void
    {
        $item = $this->makeItem($this->tenant, 10);
        $bill = $this->actingAsUser($this->admin)->postJson('/api/v1/walk-in-bills', [
            'customer' => ['name' => 'Walk in', 'phone' => '9876500001'],
            'items' => [['type' => 'part', 'item_id' => $item->id, 'quantity' => 2], ['type' => 'service', 'description' => 'Fitting', 'quantity' => 1, 'unit_price' => 20000]],
            'is_gst' => false, 'payment_method' => 'cash', 'amount_paid' => 30000,
        ])->assertCreated()->json('data');
        $this->assertSame(8.0, $this->stockAt($item->id));
        $edit = ['invoice_date' => now($this->tenant->timezone)->subDays(3)->toDateString(), 'notes' => 'Fixed', 'discount' => 5000, 'items' => [
            ['type' => 'part', 'item_id' => $item->id, 'quantity' => 1, 'unit_price' => 50000],
            ['type' => 'service', 'description' => 'Fitting and gas', 'quantity' => 1, 'unit_price' => 40000],
        ]];

        // Off by default.
        $this->putJson("/api/v1/invoices/{$bill['id']}", $edit)->assertStatus(422)->assertJsonValidationErrors('invoice');
        // Switching needs the admin's own password, and only an admin can.
        $this->putJson('/api/v1/invoice-edit', ['enabled' => true, 'password' => 'wrong'])->assertStatus(422)->assertJsonValidationErrors('password');
        $accountant = $this->makeUser($this->tenant, Role::Accountant);
        $this->forgetGuards()->actingAsUser($accountant)->putJson('/api/v1/invoice-edit', ['enabled' => true, 'password' => self::PASSWORD])->assertForbidden();
        $this->forgetGuards();
        $this->switchEditing(true);
        $this->getJson('/api/v1/master/lookups')->assertOk()->assertJsonPath('data.invoice_edit', true);

        // Technicians can't edit; accountants can.
        $this->forgetGuards()->actingAsUser($this->tech)->putJson("/api/v1/invoices/{$bill['id']}", $edit)->assertForbidden();
        $this->forgetGuards()->actingAsUser($accountant);
        $this->putJson("/api/v1/invoices/{$bill['id']}", ['invoice_date' => now($this->tenant->timezone)->addDay()->toDateString()] + $edit)
            ->assertStatus(422)->assertJsonValidationErrors('invoice_date');
        // Not below what was already paid.
        $this->putJson("/api/v1/invoices/{$bill['id']}", ['discount' => 70000] + $edit)->assertStatus(422)->assertJsonValidationErrors('items');
        $this->assertSame(8.0, $this->stockAt($item->id));

        $this->putJson("/api/v1/invoices/{$bill['id']}", $edit)->assertOk()
            ->assertJsonPath('data.total_amount', 85000)->assertJsonPath('data.paid_amount', 30000)->assertJsonPath('data.balance_amount', 55000)
            ->assertJsonPath('data.notes', 'Fixed')->assertJsonCount(2, 'data.items');
        $invoice = $this->inTenant($this->tenant, fn () => Invoice::findOrFail($bill['id']));
        $this->assertSame($edit['invoice_date'], $invoice->generated_at->timezone($this->tenant->timezone)->toDateString());
        $this->assertSame($bill['invoice_number'], $invoice->invoice_number);
        // One part went back to stock.
        $this->assertSame(9.0, $this->stockAt($item->id));
        $this->assertTrue(AuditLog::where('action', 'invoice.edited')->exists());

        // Deleting it later returns only what it still holds.
        $this->forgetGuards();
        $this->actingAsUser($this->admin)->putJson('/api/v1/hard-delete', ['enabled' => true, 'password' => self::PASSWORD])->assertOk();
        $this->deleteJson("/api/v1/hard-delete/invoice/{$bill['id']}", ['confirm' => $bill['invoice_number']])->assertOk();
        $this->assertSame(10.0, $this->stockAt($item->id));

        // Switched off again: no more edits.
        $other = $this->postJson('/api/v1/walk-in-bills', ['customer' => ['name' => 'B', 'phone' => '9876500002'], 'items' => [['type' => 'service', 'description' => 'X', 'quantity' => 1, 'unit_price' => 100]], 'is_gst' => false, 'payment_method' => 'credit'])->json('data.id');
        $this->switchEditing(false);
        $this->putJson("/api/v1/invoices/{$other}", $edit)->assertStatus(422)->assertJsonValidationErrors('invoice');
    }

    public function test_a_bill_made_from_visits_becomes_the_offices_bill_when_edited(): void
    {
        $job = $this->visitBilledJob(60000);
        $invoiceId = $this->inTenant($this->tenant, fn () => Invoice::where('job_id', $job->id)->value('id'));
        $this->switchEditing(true);

        $this->putJson("/api/v1/invoices/{$invoiceId}", ['invoice_date' => $this->today(), 'items' => [
            ['type' => 'service', 'description' => 'Service charge – SOLVED', 'quantity' => 1, 'unit_price' => 45000],
        ]])->assertOk()->assertJsonPath('data.total_amount', 45000);

        // A later visit without charges still closes; one with charges is refused (it would be lost).
        $this->forgetGuards();
        $this->allowResume($job->id);
        $this->punchIn($this->tech);
        $this->actingAsUser($this->tech);
        $action = $this->inTenant($this->tenant, fn () => ActionTakenOption::where('name', 'SOLVED')->value('id'));
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->assertSuccessful()->json('data.id');
        $close = ['status' => 'completed', 'action_taken_id' => $action, 'service_summary' => 'Rechecked', 'spare_charge' => 0];
        $this->postJson("/api/v1/visits/{$visitId}/complete", $close + ['labour_charge' => 10000, 'payment_method' => 'credit'])->assertStatus(422)->assertJsonValidationErrors('labour_charge');
        $this->postJson("/api/v1/visits/{$visitId}/complete", $close + ['labour_charge' => 0])->assertOk();
        $this->assertSame(45000, (int) $this->inTenant($this->tenant, fn () => Invoice::findOrFail($invoiceId))->total_amount);
    }

    public function test_office_bills_a_job_under_its_technician(): void
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
        $bill = ['items' => [['type' => 'service', 'description' => 'Gas top-up', 'quantity' => 1, 'unit_price' => 50000]],
            'is_gst' => false, 'payment_method' => 'cash', 'amount_paid' => 50000, 'for_technician' => true];
        $id = $this->actingAsUser($this->admin)->postJson("/api/v1/jobs/{$job->id}/invoice", $bill)->assertCreated()->json('data.id');

        $invoice = $this->inTenant($this->tenant, fn () => Invoice::with('payments')->findOrFail($id));
        $this->assertSame($this->tech->id, $invoice->created_by);
        $this->assertSame($this->tech->id, $invoice->payments->first()->collected_by);
        // The money is the technician's to hand over.
        $this->getJson("/api/v1/accounts/cash-summary?technician_id={$this->tech->id}&date={$this->today()}")->assertOk()->assertJsonPath('data.expected_in_hand', 50000);

        // A job without a technician can't.
        $orphan = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant));
        $this->postJson("/api/v1/jobs/{$orphan->id}/invoice", $bill)->assertStatus(422)->assertJsonValidationErrors('for_technician');
        // Unticked: the office's own bill.
        $own = $this->postJson("/api/v1/jobs/{$orphan->id}/invoice", ['for_technician' => false] + $bill)->assertCreated()->json('data.id');
        $this->assertSame($this->admin->id, $this->inTenant($this->tenant, fn () => Invoice::findOrFail($own))->created_by);
    }

    public function test_a_handover_made_by_mistake_is_reverted_completely(): void
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
        $this->actingAsUser($this->admin)->postJson("/api/v1/jobs/{$job->id}/invoice", [
            'items' => [['type' => 'service', 'description' => 'Repair', 'quantity' => 1, 'unit_price' => 80000]],
            'is_gst' => false, 'payment_method' => 'cash', 'amount_paid' => 80000, 'for_technician' => true,
        ])->assertCreated();
        $closeId = $this->postJson('/api/v1/accounts/cash-close', ['technician_id' => $this->tech->id, 'date' => $this->today(), 'amount_confirmed' => 80000])->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/accounts/cash-close/{$closeId}/verify", ['amount_verified' => 80000])->assertOk();
        $this->postJson("/api/v1/accounts/cash-close/{$closeId}/deposit", ['amount' => 80000, 'deposited_to' => 'office', 'deposit_date' => $this->today()])->assertCreated();

        // Technicians can't revert, and a reason is needed.
        $this->forgetGuards()->actingAsUser($this->tech)->postJson("/api/v1/accounts/cash-close/{$closeId}/revert", ['reason' => 'x'])->assertForbidden();
        $this->forgetGuards()->actingAsUser($this->admin);
        $this->postJson("/api/v1/accounts/cash-close/{$closeId}/revert")->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->postJson("/api/v1/accounts/cash-close/{$closeId}/revert", ['reason' => 'Closed the wrong technician'])->assertOk();
        $this->inTenant($this->tenant, function () {
            $this->assertSame(0, CashClose::count());
            $this->assertSame(0, CashDeposit::count());
            $this->assertSame(0, Payment::whereNotNull('cash_close_id')->count());
        });
        $this->assertTrue(AuditLog::where('action', 'cash_close.reverted')->exists());
        // The cash is with the technician again, and the day can be closed afresh.
        $this->getJson("/api/v1/accounts/cash-summary?technician_id={$this->tech->id}&date={$this->today()}")->assertOk()
            ->assertJsonPath('data.close', null)->assertJsonPath('data.expected_in_hand', 80000);
        $this->postJson('/api/v1/accounts/cash-close', ['technician_id' => $this->tech->id, 'date' => $this->today(), 'amount_confirmed' => 80000])->assertCreated();
    }

    public function test_only_the_latest_handover_is_reverted_and_not_into_a_closed_office_day(): void
    {
        $yesterday = now($this->tenant->timezone)->subDay()->toDateString();
        $this->actingAsUser($this->admin);
        // Money the office gave yesterday: yesterday's handover takes it, today's carries it forward.
        $this->postJson('/api/v1/accounts/advances', ['technician_id' => $this->tech->id, 'amount' => 5000, 'given_on' => $yesterday, 'method' => 'cash'])->assertCreated();
        $older = $this->postJson('/api/v1/accounts/cash-close', ['technician_id' => $this->tech->id, 'date' => $yesterday, 'amount_confirmed' => 5000])->assertCreated()->json('data.id');
        $later = $this->postJson('/api/v1/accounts/cash-close', ['technician_id' => $this->tech->id, 'date' => $this->today(), 'amount_confirmed' => 5000])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/accounts/cash-close/{$older}/revert", ['reason' => 'Mistake'])->assertStatus(422)->assertJsonValidationErrors('cash_close');
        $this->postJson("/api/v1/accounts/cash-close/{$later}/revert", ['reason' => 'Mistake'])->assertOk();
        $this->postJson("/api/v1/accounts/cash-close/{$older}/revert", ['reason' => 'Mistake'])->assertOk();

        // Cash taken into the office on a day the office has since counted and closed: reopen that day first.
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
        $this->postJson("/api/v1/jobs/{$job->id}/invoice", [
            'items' => [['type' => 'service', 'description' => 'Repair', 'quantity' => 1, 'unit_price' => 30000]],
            'is_gst' => false, 'payment_method' => 'cash', 'amount_paid' => 30000, 'for_technician' => true,
        ])->assertCreated();
        $closeId = $this->postJson('/api/v1/accounts/cash-close', ['technician_id' => $this->tech->id, 'date' => $this->today(), 'amount_confirmed' => 35000])->json('data.id');
        $this->patchJson("/api/v1/accounts/cash-close/{$closeId}/verify", ['amount_verified' => 35000])->assertOk();
        $this->postJson("/api/v1/accounts/cash-close/{$closeId}/deposit", ['amount' => 35000, 'deposited_to' => 'office', 'deposit_date' => $this->today()])->assertCreated();
        $this->postJson('/api/v1/books/day-close', ['date' => $this->today(), 'counted_cash' => 35000, 'opening_cash' => 0])->assertCreated();
        $this->postJson("/api/v1/accounts/cash-close/{$closeId}/revert", ['reason' => 'Mistake'])->assertStatus(422)->assertJsonValidationErrors('cash_close');
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => CashClose::count()));
    }
}
