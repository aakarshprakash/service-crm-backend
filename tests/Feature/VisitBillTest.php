<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ActionTakenOption;
use App\Models\BillHead;
use App\Models\Invoice;
use App\Models\InventoryStock;
use App\Models\JobPart;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VisitCharge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The technician's bill as lines (bill heads, typed charges and parts), and bills and parts filled in before the visit. */
class VisitBillTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant, 'admin' => $this->admin] = $this->makeTenant();
        $this->tech = $this->punchIn($this->makeUser($this->tenant, Role::Technician));
        $this->settings(['resume_needs_approval' => false]);
    }

    private function settings(array $jobs): void
    {
        $this->tenant->update(['settings' => array_replace_recursive($this->tenant->fresh()->mergedSettings(), ['jobs' => $jobs])]);
    }

    private function as(User $user): static
    {
        $this->forgetGuards()->actingAsUser($user);

        return $this;
    }

    private function job(): ServiceJob
    {
        return $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech, ['scheduled_at' => now()]);
    }

    private function start(int $jobId): array
    {
        return $this->as($this->tech)->postJson("/api/v1/jobs/{$jobId}/visits/start", ['service_type' => 'office'])->assertCreated()->json('data');
    }

    private function billHead(string $name, int $amount): int
    {
        return $this->inTenant($this->tenant, fn () => BillHead::create(['name' => $name, 'amount' => $amount])->id);
    }

    private function close(int $visitId, array $data = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/visits/{$visitId}/complete", $data + [
            'status' => 'completed', 'service_summary' => 'Done', 'payment_method' => 'credit',
            'action_taken_id' => $this->inTenant($this->tenant, fn () => ActionTakenOption::where('name', 'not like', '%pending%')->value('id')),
        ]);
    }

    private function invoice(int $id): Invoice
    {
        return $this->inTenant($this->tenant, fn () => Invoice::with('items')->findOrFail($id));
    }

    public function test_bill_heads_are_managed_in_settings_and_offered_to_technicians(): void
    {
        $this->as($this->admin)->postJson('/api/v1/master/bill-heads', ['name' => 'Service charge', 'amount' => 80000])->assertCreated();
        $this->postJson('/api/v1/master/bill-heads', ['name' => 'Service charge', 'amount' => 100])->assertStatus(422);
        $id = $this->postJson('/api/v1/master/bill-heads', ['name' => 'Old head', 'amount' => 100])->json('data.id');
        $this->patchJson("/api/v1/master/bill-heads/{$id}", ['is_active' => false])->assertOk();

        $this->as($this->tech)->getJson('/api/v1/master/lookups')->assertOk()
            ->assertJsonCount(1, 'data.bill_heads')->assertJsonPath('data.bill_heads.0.amount', 80000);
        $this->postJson('/api/v1/master/bill-heads', ['name' => 'Mine', 'amount' => 1])->assertForbidden();
    }

    public function test_a_bill_of_heads_custom_charges_and_typed_parts(): void
    {
        $head = $this->billHead('Service charge', 80000);
        $visit = $this->start($this->job()->id)['id'];

        $part = $this->postJson("/api/v1/visits/{$visit}/parts", ['description' => 'Fan motor', 'quantity' => 2, 'unit_price' => 45000])
            ->assertCreated()->assertJsonPath('data.total_price', 90000)->json('data.id');
        $this->patchJson("/api/v1/visits/{$visit}/parts/{$part}", ['description' => 'Fan motor', 'quantity' => 1, 'unit_price' => 50000])
            ->assertOk()->assertJsonPath('data.total_price', 50000);
        $this->postJson("/api/v1/visits/{$visit}/parts", ['description' => '', 'quantity' => 0])
            ->assertStatus(422)->assertJsonValidationErrors(['description', 'quantity', 'unit_price']);

        // The technician charges less than the usual amount, and adds something that isn't in the list.
        $charges = [['bill_head_id' => $head, 'unit_price' => 70000], ['description' => 'Ladder hire', 'unit_price' => 15000]];
        $this->putJson("/api/v1/visits/{$visit}/charges", ['charges' => $charges])->assertOk()->assertJsonCount(2, 'data');
        $this->postJson("/api/v1/visits/{$visit}/bill-preview", ['charges' => $charges, 'new_invoice' => true, 'is_gst' => false])
            ->assertOk()->assertJsonPath('data.total', 135000)->assertJsonPath('data.due', 135000);

        $res = $this->close($visit, ['charges' => $charges, 'new_invoice' => true, 'is_gst' => false, 'payment_method' => 'cash', 'amount_collected' => 135000])->assertOk();
        $res->assertJsonPath('data.visit.labour_charge', 85000)->assertJsonPath('data.visit.spare_charge', 50000)
            ->assertJsonPath('data.invoice.total_amount', 135000)->assertJsonPath('data.invoice.payment_status', 'paid');

        $invoice = $this->invoice($res->json('data.invoice.id'));
        $lines = $this->inTenant($this->tenant, fn () => (new \ReflectionMethod(\App\Services\InvoiceService::class, 'gstLines'))
            ->invoke(app(\App\Services\InvoiceService::class), $invoice, $this->tenant->fresh()));
        $this->assertSame([['Service charge', 70000], ['Ladder hire', 15000], ['Fan motor', 50000]], array_map(fn ($l) => [$l['description'], $l['gross']], $lines));
        $this->get("/api/v1/invoices/{$invoice->id}/pdf")->assertOk();

        // Closed: nothing on it changes any more.
        $this->postJson("/api/v1/visits/{$visit}/parts", ['description' => 'Late', 'quantity' => 1, 'unit_price' => 1])->assertStatus(422);
        $this->deleteJson("/api/v1/visits/{$visit}/parts/{$part}")->assertStatus(422);
        $this->putJson("/api/v1/visits/{$visit}/charges", ['charges' => []])->assertStatus(422);
    }

    public function test_the_gst_on_top_preview_is_what_the_bill_comes_to(): void
    {
        $this->tenant->update(['gstin' => '32AAAAA0000A1Z5', 'state' => 'Kerala']);
        $visit = $this->start($this->job()->id)['id'];
        $this->postJson("/api/v1/visits/{$visit}/parts", ['description' => 'Capacitor', 'quantity' => 3, 'unit_price' => 3333])->assertCreated();
        $bill = ['charges' => [['description' => 'Service', 'unit_price' => 33333], ['description' => 'Visit', 'unit_price' => 11111]],
            'is_gst' => true, 'prices_include_gst' => false, 'new_invoice' => true];

        $total = $this->postJson("/api/v1/visits/{$visit}/bill-preview", $bill)->assertOk()->json('data.total');
        $this->assertGreaterThan(33333 + 11111 + 9999, $total);
        $this->close($visit, $bill)->assertOk()->assertJsonPath('data.invoice.total_amount', $total);
    }

    public function test_asking_to_cancel_bills_nothing_and_drops_the_lines(): void
    {
        $visit = $this->start($this->job()->id)['id'];
        $this->postJson("/api/v1/visits/{$visit}/parts", ['description' => 'Fan motor', 'quantity' => 1, 'unit_price' => 45000])->assertCreated();
        $this->close($visit, ['status' => 'cancelled', 'service_summary' => 'Customer bought a new one', 'payment_method' => null])
            ->assertOk()->assertJsonPath('data.invoice', null)->assertJsonPath('data.visit.total_charge', 0);
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => VisitCharge::count()));
    }

    public function test_an_invoice_made_before_the_visit_fills_in_the_technicians_bill_and_becomes_it(): void
    {
        $job = $this->job();
        $stocked = $this->makeItem($this->tenant, 1, ['name' => 'PCB', 'unit_price' => 120000]);
        $items = [['type' => 'service', 'description' => 'Service charge', 'quantity' => 1, 'unit_price' => 80000],
            ['type' => 'part', 'item_id' => $stocked->id, 'quantity' => 1],
            ['type' => 'part', 'description' => 'Copper pipe', 'quantity' => 2, 'unit_price' => 10000]];

        // Off until an admin switches it on, and not for technicians.
        $this->as($this->admin)->postJson("/api/v1/jobs/{$job->id}/pre-invoice", ['items' => $items])->assertStatus(422);
        $this->settings(['pre_invoice' => true]);
        $this->as($this->tech)->postJson("/api/v1/jobs/{$job->id}/pre-invoice", ['items' => $items])->assertForbidden();
        $pre = $this->as($this->admin)->postJson("/api/v1/jobs/{$job->id}/pre-invoice", ['items' => $items])->assertCreated()
            ->assertJsonPath('data.total_amount', 220000)->assertJsonPath('data.payment_status', 'unpaid')->json('data');
        $this->postJson("/api/v1/jobs/{$job->id}/pre-invoice", ['items' => $items])->assertStatus(422); // one at a time
        $this->assertSame(1.0, $this->available($stocked), 'Nothing leaves stock before the part is used');

        $visit = $this->start($job->id);
        $this->assertSame(['Service charge', 'Copper pipe'], array_column($visit['charges'], 'description'));
        $this->assertSame($stocked->id, $visit['inventory_usage'][0]['item_id']);
        $this->assertSame(0.0, $this->available($stocked));
        $this->as($this->admin)->patchJson("/api/v1/jobs/{$job->id}/pre-invoice", ['items' => $items])->assertStatus(422); // too late now

        // The technician changes the charge: the same invoice ends up with what they did, once.
        $this->as($this->tech);
        $charges = ['charges' => [['description' => 'Service charge', 'unit_price' => 90000]], 'new_invoice' => true];
        $this->postJson("/api/v1/visits/{$visit['id']}/bill-preview", $charges)->assertJsonPath('data.total', 230000)->assertJsonPath('data.due', 230000);
        $this->close($visit['id'], $charges)->assertOk()
            ->assertJsonPath('data.invoice.id', $pre['id'])->assertJsonPath('data.invoice.invoice_number', $pre['invoice_number'])
            ->assertJsonPath('data.invoice.total_amount', 230000)->assertJsonPath('data.invoice.is_prebill', false);
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Invoice::where('job_id', $job->id)->count()));
        $this->assertCount(0, $this->invoice($pre['id'])->items);
    }

    public function test_a_stock_part_on_the_early_invoice_that_is_out_of_stock_is_still_filled_in(): void
    {
        $this->settings(['pre_invoice' => true]);
        $job = $this->job();
        $item = $this->makeItem($this->tenant, 0, ['name' => 'PCB', 'unit_price' => 120000]);
        $this->as($this->admin)->postJson("/api/v1/jobs/{$job->id}/pre-invoice", ['items' => [['type' => 'part', 'item_id' => $item->id, 'quantity' => 1]]])->assertCreated();

        $visit = $this->start($job->id);
        $this->assertCount(0, $visit['inventory_usage']);
        $this->assertSame($item->id, $visit['charges'][0]['item_id']);
        $this->assertSame(120000, $visit['charges'][0]['unit_price']);
    }

    public function test_the_early_invoice_waits_for_a_visit_that_charges_and_goes_to_zero_when_the_job_is_cancelled(): void
    {
        $this->settings(['pre_invoice' => true]);
        $items = ['items' => [['type' => 'service', 'description' => 'Service charge', 'quantity' => 1, 'unit_price' => 80000]]];
        $job = $this->job();
        $pre = $this->as($this->admin)->postJson("/api/v1/jobs/{$job->id}/pre-invoice", $items)->assertCreated()->json('data.id');

        $visit = $this->start($job->id)['id'];
        $this->close($visit, ['status' => 'pending', 'charges' => [], 'payment_method' => null])->assertOk();
        $this->assertTrue($this->invoice($pre)->is_prebill);
        // Filled in again on the next visit.
        $visit = $this->start($job->id);
        $this->assertCount(1, $visit['charges']);
        $this->close($visit['id'], ['status' => 'cancelled', 'service_summary' => 'Customer bought a new one', 'payment_method' => null])->assertOk();
        $this->assertTrue($this->invoice($pre)->is_prebill, 'The office may still say no');

        $this->as($this->admin)->postJson("/api/v1/jobs/{$job->id}/cancel/approve", ['reason' => 'Agreed with the customer'])->assertOk();
        $this->assertSame([0, false, 'paid'], [$this->invoice($pre)->total_amount, $this->invoice($pre)->is_prebill, $this->invoice($pre)->payment_status]);
    }

    public function test_a_payment_on_the_early_invoice_stays_and_the_bill_cannot_go_below_it(): void
    {
        $this->settings(['pre_invoice' => true]);
        $job = $this->job();
        $pre = $this->as($this->admin)->postJson("/api/v1/jobs/{$job->id}/pre-invoice", ['items' => [['type' => 'service', 'description' => 'Service charge', 'quantity' => 1, 'unit_price' => 80000]]])->json('data.id');
        $this->postJson("/api/v1/invoices/{$pre}/pay", ['amount' => 50000, 'method' => 'cash'])->assertCreated();

        $visit = $this->start($job->id)['id'];
        $this->close($visit, ['charges' => [['description' => 'Service charge', 'unit_price' => 30000]]])->assertStatus(422)->assertJsonValidationErrors('charges');
        $this->close($visit, ['charges' => [['description' => 'Service charge', 'unit_price' => 80000]], 'payment_method' => 'cash', 'amount_collected' => 30000])
            ->assertOk()->assertJsonPath('data.invoice.payment_status', 'paid')->assertJsonPath('data.invoice.paid_amount', 80000);
    }

    public function test_a_visit_whose_bill_is_already_paid_closes_without_asking_how_the_customer_pays(): void
    {
        $this->settings(['pre_invoice' => true]);
        $job = $this->job();
        $items = [['type' => 'service', 'description' => 'Service charge', 'quantity' => 1, 'unit_price' => 80000]];
        $pre = $this->as($this->admin)->postJson("/api/v1/jobs/{$job->id}/pre-invoice", ['items' => $items])->json('data.id');
        $this->postJson("/api/v1/invoices/{$pre}/pay", ['amount' => 80000, 'method' => 'cash'])->assertSuccessful();

        // Nothing is left to pay, so the app has no payment to ask about.
        $visit = $this->start($job->id);
        $charge = fn (int $price) => ['charges' => [['description' => 'Service charge', 'unit_price' => $price]], 'new_invoice' => true, 'payment_method' => null, 'amount_collected' => 0];
        // More work than was paid for: there is something to collect, so they must say how.
        $this->close($visit['id'], $charge(90000))->assertStatus(422)->assertJsonValidationErrors('payment_method');
        $this->close($visit['id'], $charge(80000))->assertOk()
            ->assertJsonPath('data.invoice.id', $pre)->assertJsonPath('data.invoice.balance_amount', 0)->assertJsonPath('data.job.status', 'completed');
    }

    public function test_parts_that_arrived_for_the_job_are_filled_in_once(): void
    {
        $job = $this->job();
        $this->inTenant($this->tenant, function () use ($job) {
            foreach ([['Compressor', 'received', 'warranty', 1], ['Fan blade', 'received', 'non_warranty', 2], ['Remote', 'ordered', null, 1]] as [$name, $status, $coverage, $qty]) {
                JobPart::create(['job_id' => $job->id, 'part_name' => $name, 'status' => $status, 'coverage' => $coverage, 'quantity_needed' => $qty, 'quantity_received' => $status === 'received' ? $qty : 0, 'cost' => 5000]);
            }
        });
        // Off by default.
        $visit = $this->start($job->id);
        $this->assertCount(0, $visit['charges']);
        $this->close($visit['id'], ['status' => 'pending', 'payment_method' => null])->assertOk();

        $this->settings(['prefill_parts' => true]);
        $visit = $this->start($job->id);
        $this->assertSame([['Compressor', true, 1], ['Fan blade', false, 2]], array_map(fn ($c) => [$c['description'], $c['under_warranty'], $c['quantity']], $visit['charges']));
        $this->assertSame([0, 0], array_column($visit['charges'], 'unit_price'), 'What the order cost is not the price');
        $this->close($visit['id'], ['status' => 'pending', 'payment_method' => null])->assertOk();

        $this->assertCount(0, $this->start($job->id)['charges'], 'Already on the earlier visit');
    }

    public function test_an_arrived_part_the_office_already_billed_is_not_filled_in_again(): void
    {
        $this->settings(['prefill_parts' => true]);
        $job = $this->job();
        $this->inTenant($this->tenant, function () use ($job) {
            foreach (['Compressor', 'Fan blade'] as $name) {
                JobPart::create(['job_id' => $job->id, 'part_name' => $name, 'status' => 'received', 'quantity_needed' => 1, 'quantity_received' => 1]);
            }
        });
        $this->as($this->admin)->postJson("/api/v1/jobs/{$job->id}/invoice", ['is_gst' => false, 'payment_method' => 'credit',
            'items' => [['type' => 'part', 'description' => 'compressor ', 'quantity' => 1, 'unit_price' => 450000]]])->assertCreated();

        $this->assertSame(['Fan blade'], array_column($this->start($job->id)['charges'], 'description'));
    }

    public function test_app_versions_without_bill_lines_still_bill_one_amount(): void
    {
        $visit = $this->start($this->job()->id)['id'];
        $this->close($visit, ['labour_charge' => 60000, 'spare_charge' => 5000])->assertOk()
            ->assertJsonPath('data.invoice.total_service_charge', 60000)->assertJsonPath('data.invoice.total_spare_charge', 5000);
    }

    private function available($item): float
    {
        return (float) $this->inTenant($this->tenant, fn () => InventoryStock::where('item_id', $item->id)->sum('quantity_available'));
    }

    public function test_the_invoice_is_shared_with_the_jobs_details_and_a_public_pdf_link(): void
    {
        $job = $this->job();
        $visit = $this->start($job->id);
        $id = $this->close($visit['id'], ['charges' => [['description' => 'Service charge', 'unit_price' => 80000]], 'payment_method' => 'cash', 'amount_collected' => 50000])
            ->assertOk()->json('data.invoice.id');

        $data = $this->getJson("/api/v1/invoices/{$id}/share")->assertOk()->json('data');
        $this->assertStringContainsString($job->fresh()->crm_call_id, $data['message']);
        $this->assertStringContainsString($this->invoice($id)->invoice_number, $data['message']);
        $this->assertMatchesRegularExpression('/Total: .*800.*\nPaid: .*500.*\nBalance: .*300/', $data['message']);
        $this->assertMatchesRegularExpression('/^\d{11,}$/', $data['phone']);
        $this->forgetGuards();
        $this->get(parse_url($data['pdf_link'], PHP_URL_PATH))->assertOk()->assertHeader('content-type', 'application/pdf');

        // Another company's technician can't read it.
        ['tenant' => $other] = $this->makeTenant('other');
        $this->as($this->makeUser($other, Role::Technician))->getJson("/api/v1/invoices/{$id}/share")->assertNotFound();
    }
}
