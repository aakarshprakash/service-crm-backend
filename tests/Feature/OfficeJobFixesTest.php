<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ActionTakenOption;
use App\Models\Invoice;
use App\Models\NotificationLog;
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

    public function test_office_bills_a_job_closed_without_charges(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tenant->update(['settings' => array_replace_recursive($tenant->mergedSettings(), ['notifications' => ['sms' => true]])]);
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

        // A later visit's charges go on the technician's own bill; the office's bill stays as it is.
        $this->postJson("/api/v1/jobs/{$job->id}/reopen", ['status' => 'pending', 'note' => 'Recheck', 'password' => self::PASSWORD])->assertOk();
        $this->actingAsUser($tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->assertSuccessful()->json('data.id');
        $action = $this->inTenant($tenant, fn () => ActionTakenOption::where('name', 'SOLVED')->value('id'));
        $close = ['status' => 'completed', 'action_taken_id' => $action, 'service_summary' => 'Rechecked', 'spare_charge' => 0];
        $this->getJson("/api/v1/jobs/{$job->id}")->assertOk()->assertJsonPath('data.invoices.0.by_office', true);
        // They may collect both at once: this visit's bill is paid first, the rest goes on the office's bill.
        $this->postJson("/api/v1/visits/{$visitId}/bill-preview", ['labour_charge' => 10000])->assertOk()->assertJsonPath('data.total', 10000)->assertJsonPath('data.due', 85000);
        $tooMuch = $close + ['labour_charge' => 10000, 'payment_method' => 'cash', 'amount_collected' => 85001];
        $this->postJson("/api/v1/visits/{$visitId}/complete", $tooMuch)->assertStatus(422)->assertJsonValidationErrors('amount');
        $paid = $this->postJson("/api/v1/visits/{$visitId}/complete", ['amount_collected' => 50000, 'upi_amount' => 30000] + $tooMuch)->assertOk()
            ->assertJsonPath('data.invoice.total_amount', 10000)->assertJsonPath('data.invoice.balance_amount', 0)->json('data.payments');
        $this->assertSame([['cash', 10000], ['cash', 10000], ['upi', 30000]], array_map(fn ($p) => [$p['method'], $p['amount']], $paid));
        $invoice->refresh();
        $this->assertSame([75000, 35000], [(int) $invoice->total_amount, (int) $invoice->balance_amount]);
        // One collection, one message, with everything in it.
        $sent = $this->inTenant($tenant, fn () => NotificationLog::where('type', 'payment_received')->pluck('message'));
        $this->assertCount(1, $sent);
        foreach (['500', '200', 'cash + ', '300', 'UPI)', $invoice->invoice_number, ...array_column($paid, 'receipt_number')] as $part) {
            $this->assertStringContainsString($part, $sent[0]);
        }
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

        $this->assertSame(2, $this->inTenant($tenant, fn () => Invoice::count()));
    }

    public function test_a_job_takes_several_office_bills_next_to_the_one_from_its_visits(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $admin = $this->makeUser($tenant, Role::Admin);
        $bill = fn (int $price, array $more = []) => $more + ['items' => [['type' => 'service', 'description' => 'Extra work', 'quantity' => 1, 'unit_price' => $price]], 'is_gst' => false, 'payment_method' => 'credit'];
        $totals = fn (ServiceJob $job) => $this->inTenant($tenant, fn () => $job->invoices()->pluck('total_amount')->map(fn ($v) => (int) $v)->all());

        // The technician's bill, then two from the office: one unpaid, one paid.
        [$job] = $this->closedJob($tenant, $tech, 'SOLVED', 'completed', 40000);
        $this->actingAsUser($admin)->postJson("/api/v1/jobs/{$job->id}/invoice", $bill(30000))->assertCreated();
        $paid = $this->postJson("/api/v1/jobs/{$job->id}/invoice", $bill(20000, ['payment_method' => 'upi', 'amount_paid' => 20000]))->assertCreated()->json('data');
        $this->assertSame([40000, 30000, 20000], $totals($job));
        $this->assertSame(0, $paid['balance_amount']);

        // The job page gets them all; the job's customer owes the two unpaid ones.
        $show = $this->getJson("/api/v1/jobs/{$job->id}")->assertOk()->assertJsonCount(3, 'data.invoices')->json('data');
        $this->assertSame(40000, $show['invoice']['total_amount']);
        $this->getJson("/api/v1/customers/{$job->customer_id}")->assertOk()->assertJsonPath('data.outstanding', 70000)->assertJsonCount(3, 'data.jobs.0.invoices');
        $this->get("/api/v1/jobs/{$job->id}/job-card")->assertOk();

        // Charges on a later visit go on the technician's bill; the office's bills stay as they are.
        $this->postJson("/api/v1/jobs/{$job->id}/reopen", ['status' => 'pending', 'note' => 'Recheck', 'password' => self::PASSWORD])->assertOk();
        $this->actingAsUser($tech);
        $visitId = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->assertSuccessful()->json('data.id');
        $action = $this->inTenant($tenant, fn () => ActionTakenOption::where('name', 'SOLVED')->value('id'));
        $this->postJson("/api/v1/visits/{$visitId}/bill-preview", ['labour_charge' => 10000])->assertOk()->assertJsonPath('data.total', 50000);
        $this->postJson("/api/v1/visits/{$visitId}/complete", ['status' => 'completed', 'action_taken_id' => $action, 'service_summary' => 'Rechecked',
            'labour_charge' => 10000, 'spare_charge' => 0, 'payment_method' => 'cash', 'amount_collected' => 50000])->assertOk()->assertJsonPath('data.invoice.balance_amount', 0);
        $this->assertSame([50000, 30000, 20000], $totals($job));
        $this->assertSame(30000, (int) $this->inTenant($tenant, fn () => Invoice::where('job_id', $job->id)->sum('balance_amount')));
    }

    public function test_a_part_pending_job_is_billed_once_for_the_visit_and_again_when_the_part_is_fitted(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        [$job, $first] = $this->closedJob($tenant, $tech, 'INSPECTED', 'part_pending', 30000);
        $first->assertOk()->assertJsonPath('data.invoice.total_amount', 30000);

        $this->allowResume($job->id);
        $this->forgetGuards()->actingAsUser($tech);
        $visit = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'office'])->assertSuccessful()->json('data.id');
        $action = $this->inTenant($tenant, fn () => ActionTakenOption::where('name', 'INSPECTED')->value('id'));
        $this->postJson("/api/v1/visits/{$visit}/complete", ['status' => 'completed', 'action_taken_id' => $action, 'service_summary' => 'Part fitted', 'new_invoice' => true,
            'labour_charge' => 20000, 'spare_charge' => 150000, 'payment_method' => 'cash', 'amount_collected' => 170000])->assertOk()
            ->assertJsonPath('data.invoice.total_amount', 170000)->assertJsonPath('data.invoice.balance_amount', 0);

        $this->getJson("/api/v1/jobs/{$job->id}")->assertOk()->assertJsonCount(2, 'data.invoices')
            ->assertJsonPath('data.invoices.0.total_amount', 30000)->assertJsonPath('data.invoices.0.balance_amount', 30000);
    }

    public function test_a_technician_can_put_a_later_visit_on_a_bill_of_its_own(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $admin = $this->makeUser($tenant, Role::Admin);
        [$job] = $this->closedJob($tenant, $tech, 'SOLVED', 'completed', 40000);
        $action = $this->inTenant($tenant, fn () => ActionTakenOption::where('name', 'SOLVED')->value('id'));
        $revisit = function (int $labour, array $more) use ($job, $tech, $admin, $action): array {
            $this->forgetGuards()->actingAsUser($admin)->postJson("/api/v1/jobs/{$job->id}/reopen", ['status' => 'pending', 'note' => 'Recheck', 'password' => self::PASSWORD])->assertOk();
            $this->forgetGuards()->actingAsUser($tech);
            $visit = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->assertSuccessful()->json('data.id');
            $preview = $this->postJson("/api/v1/visits/{$visit}/bill-preview", ['labour_charge' => $labour] + $more)->assertOk()->json('data.total');
            $bill = $this->postJson("/api/v1/visits/{$visit}/complete", ['status' => 'completed', 'action_taken_id' => $action, 'service_summary' => 'Again',
                'labour_charge' => $labour, 'spare_charge' => 0, 'payment_method' => 'credit'] + $more)->assertOk()->json('data.invoice');
            $this->assertSame($bill['total_amount'], $preview);

            return $bill;
        };

        $second = $revisit(10000, ['new_invoice' => true]);
        $this->assertSame(10000, $second['total_amount']);
        // Not asked for: the next visit adds to the latest bill. The first one never changes.
        $this->assertSame($second['id'], $revisit(5000, [])['id']);
        $this->assertSame([40000, 15000], $this->inTenant($tenant, fn () => $job->invoices()->pluck('total_amount')->map(fn ($v) => (int) $v)->all()));

        // Each bill lists only its own visits, on screen and in print.
        $first = $this->inTenant($tenant, fn () => $job->invoices()->first());
        $this->forgetGuards()->actingAsUser($admin)->getJson("/api/v1/invoices/{$first->id}")->assertOk()->assertJsonCount(1, 'data.job.visits');
        $this->getJson("/api/v1/invoices/{$second['id']}")->assertOk()->assertJsonCount(2, 'data.job.visits');
        $this->get("/api/v1/invoices/{$second['id']}/pdf")->assertOk();

        // Both bills in one file, for the office and for the technician on the job, in either design.
        foreach (['classic', 'modern'] as $design) {
            $this->inTenant($tenant, fn () => $tenant->fresh()->update(['settings' => ['invoice_template' => $design] + (array) $tenant->fresh()->settings]));
            $pdf = $this->get("/api/v1/jobs/{$job->id}/invoices/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->assertSame(3, preg_match_all('#/Type\s*/Page\b#', $pdf->getContent()), "A summary page and two invoices ({$design}).");
        }
        $this->forgetGuards()->actingAsUser($tech)->get("/api/v1/jobs/{$job->id}/invoices/pdf")->assertOk();
        $share = $this->getJson("/api/v1/jobs/{$job->id}/invoices/share")->assertOk()->json('data');
        $this->assertStringContainsString('2 invoices', $share['message']);
        $this->assertStringContainsString($first->invoice_number, $share['message']);

        // The link in the message opens without signing in. The link to one invoice can't be turned into it.
        $link = parse_url($share['pdf_link'], PHP_URL_PATH);
        $this->forgetGuards();
        $this->get($link)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(dirname($link).'/'.str_repeat('a', 40))->assertNotFound();
        $this->forgetGuards()->actingAsUser($this->makeUser($tenant, Role::Technician))->get("/api/v1/jobs/{$job->id}/invoices/pdf")->assertNotFound();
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

    public function test_office_corrects_a_completed_job_and_sets_status_only_while_switched_on(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $admin = $this->makeUser($tenant, Role::Admin);
        [$job] = $this->closedJob($tenant, $tech);
        $finished = $job->fresh()->completed_at->toIso8601String();
        $set = fn (string $status) => $this->postJson("/api/v1/jobs/{$job->id}/status", ['status' => $status, 'reason' => 'Office check']);
        $edit = ['priority' => 'high', 'reason' => 'Serial number mismatch'];

        // Setting the status needs its switch; correcting details never does, but needs a reason.
        $this->actingAsUser($admin);
        $set('pending')->assertStatus(422);
        $this->patchJson("/api/v1/jobs/{$job->id}", ['priority' => 'high'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->patchJson("/api/v1/jobs/{$job->id}", $edit)->assertOk();
        $this->putJson('/api/v1/settings/preferences', ['jobs' => ['manual_status' => true]])->assertOk();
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
