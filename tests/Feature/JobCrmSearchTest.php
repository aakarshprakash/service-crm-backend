<?php

namespace Tests\Feature;

use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Finding a job by its CRM call number or the customer's CRM ID, typed in part or without separators. */
class JobCrmSearchTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant, 'admin' => $this->admin] = $this->makeTenant();
        $this->actingAsUser($this->admin);
    }

    private function found(string $term): array
    {
        return array_column($this->getJson('/api/v1/jobs?search='.urlencode($term))->assertOk()->json('data'), 'id');
    }

    public function test_a_job_is_found_by_any_form_of_its_crm_numbers(): void
    {
        $customer = $this->makeCustomer($this->tenant, ['crm_id' => 'LG/CRM-5001', 'phone' => '9811100001']);
        $job = $this->makeJob($this->tenant, $customer, null, ['crm_call_id' => 'SC-2611-00069'])->id;
        $other = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant, ['crm_id' => 'CRM7002', 'phone' => '9811100002']), null, ['crm_call_id' => 'SC-2611-00070'])->id;

        // The job's CRM call number: in full, in part, or without its dashes.
        $this->assertSame([$job], $this->found('SC-2611-00069'));
        $this->assertSame([$job], $this->found('00069'));
        $this->assertSame([$job], $this->found('SC261100069'));
        $this->assertSame([$job], $this->found('sc 2611 00069'));
        $this->assertEqualsCanonicalizing([$job, $other], $this->found('SC-2611'));

        // The customer's CRM ID: in full, in part, or without its separators.
        $this->assertSame([$job], $this->found('LG/CRM-5001'));
        $this->assertSame([$job], $this->found('5001'));
        $this->assertSame([$job], $this->found('LGCRM5001'));
        $this->assertSame([$other], $this->found('crm7002'));

        $this->assertSame([], $this->found('99999'));
    }

    public function test_the_external_crm_call_id_is_kept_apart_from_the_job_number_and_is_searchable(): void
    {
        $id = $this->postJson('/api/v1/jobs', ['customer_id' => $this->makeCustomer($this->tenant, ['phone' => '9811100005'])->id, 'priority' => 'low', 'call_type' => 'crm_call',
            'external_call_id' => '01122657688296', 'crm_call_id' => 'TYPED-1'])->assertCreated()
            ->assertJsonPath('data.external_call_id', '01122657688296')->json('data.id');
        $number = ServiceJob::withoutGlobalScopes()->findOrFail($id)->crm_call_id;
        // The job always gets the company's own number, whatever is sent.
        $this->assertNotSame('TYPED-1', $number);
        $this->assertNotSame('01122657688296', $number);

        // Found by the brand's number, in full or in part, and still by its own number.
        $this->assertSame([$id], $this->found('01122657688296'));
        $this->assertSame([$id], $this->found('57688296'));
        $this->assertSame([$id], $this->found($number));
    }

    public function test_the_external_crm_call_id_can_be_added_or_corrected_but_the_job_number_never_changes(): void
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant, ['phone' => '9811100003']), null, ['crm_call_id' => 'SC-2611-00071']);
        $this->makeJob($this->tenant, $this->makeCustomer($this->tenant, ['phone' => '9811100004']), null, ['external_call_id' => 'LG-555']);

        $this->patchJson("/api/v1/jobs/{$job->id}", ['external_call_id' => '  LG-SR/2611-4587 ', 'crm_call_id' => 'NEW-NO'])->assertOk()
            ->assertJsonPath('data.external_call_id', 'LG-SR/2611-4587')->assertJsonPath('data.crm_call_id', 'SC-2611-00071');
        $this->assertSame([$job->id], $this->found('4587'));

        // Its own number again is fine; another job's number is not; it can be cleared.
        $this->patchJson("/api/v1/jobs/{$job->id}", ['external_call_id' => 'LG-SR/2611-4587'])->assertOk();
        $this->patchJson("/api/v1/jobs/{$job->id}", ['external_call_id' => 'LG-555'])->assertStatus(422)->assertJsonValidationErrors('external_call_id');

        // Editing other details leaves it as it was.
        $this->patchJson("/api/v1/jobs/{$job->id}", ['priority' => 'high'])->assertOk()->assertJsonPath('data.external_call_id', 'LG-SR/2611-4587');
        $this->patchJson("/api/v1/jobs/{$job->id}", ['external_call_id' => ''])->assertOk()->assertJsonPath('data.external_call_id', null);
    }

    public function test_jobs_booked_under_a_brand_number_get_a_company_number(): void
    {
        $this->tenant->forceFill(['settings' => ['job_prefix' => 'AJ', 'numbering' => ['job' => ['date' => 'ym', 'digits' => 4, 'ending' => 'counter', 'separator' => 'none']]]])->save();
        $customer = $this->makeCustomer($this->tenant, ['phone' => '9811100006']);
        $own = $this->makeJob($this->tenant, $customer, null, ['crm_call_id' => 'AJ26120001']);
        $brand = $this->makeJob($this->tenant, $customer, null, ['crm_call_id' => '01122657688296']);
        ServiceJob::withoutGlobalScopes()->whereKey($brand->id)->update(['created_at' => '2026-11-20 10:00:00']);

        // The preview changes nothing.
        $this->artisan('app:split-external-call-ids')->assertSuccessful();
        $this->assertSame('01122657688296', $brand->fresh()->crm_call_id);

        $this->artisan('app:split-external-call-ids', ['--run' => true])->assertSuccessful();
        $brand = ServiceJob::withoutGlobalScopes()->findOrFail($brand->id);
        $this->assertSame('01122657688296', $brand->external_call_id);
        $this->assertMatchesRegularExpression('/^AJ2611\d{4}$/', $brand->crm_call_id);
        $this->assertSame('AJ26120001', ServiceJob::withoutGlobalScopes()->findOrFail($own->id)->crm_call_id);

        // Running it again finds nothing more to do.
        $this->artisan('app:split-external-call-ids', ['--run' => true])->assertSuccessful();
        $this->assertSame($brand->crm_call_id, $brand->fresh()->crm_call_id);
    }
}
