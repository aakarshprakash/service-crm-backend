<?php

namespace Tests\Feature;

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
    public function test_the_crm_call_id_can_be_corrected_on_an_open_job(): void
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant, ['phone' => '9811100003']), null, ['crm_call_id' => 'SC-2611-00071']);
        $this->makeJob($this->tenant, $this->makeCustomer($this->tenant, ['phone' => '9811100004']), null, ['crm_call_id' => 'LG-555']);

        $this->patchJson("/api/v1/jobs/{$job->id}", ['crm_call_id' => '  LG-SR/2611-4587 '])->assertOk()->assertJsonPath('data.crm_call_id', 'LG-SR/2611-4587');
        $this->assertSame([$job->id], $this->found('4587'));

        // Its own number again is fine; another job's number, or an empty one, is not.
        $this->patchJson("/api/v1/jobs/{$job->id}", ['crm_call_id' => 'LG-SR/2611-4587'])->assertOk();
        $this->patchJson("/api/v1/jobs/{$job->id}", ['crm_call_id' => 'LG-555'])->assertStatus(422)->assertJsonValidationErrors('crm_call_id');
        $this->patchJson("/api/v1/jobs/{$job->id}", ['crm_call_id' => ''])->assertStatus(422)->assertJsonValidationErrors('crm_call_id');

        // Editing other details leaves it as it was.
        $this->patchJson("/api/v1/jobs/{$job->id}", ['priority' => 'high'])->assertOk()->assertJsonPath('data.crm_call_id', 'LG-SR/2611-4587');
    }
}
