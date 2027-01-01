<?php

namespace Tests\Feature;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The employee list downloads as Excel or PDF, with the screen's filters, for payroll people only. */
class EmployeeExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_list_exports_as_excel_and_pdf(): void
    {
        $ctx = $this->makeTenant();
        $tech = $this->makeUser($ctx['tenant'], Role::Technician);
        $coordinator = $this->makeUser($ctx['tenant'], Role::Coordinator);
        $this->forgetGuards()->actingAsUser($ctx['admin'])->putJson("/api/v1/hr/employees/{$tech->id}", ['monthly_salary' => 1500000])->assertOk();

        $xlsx = $this->get('/api/v1/hr/employees/export?format=xlsx&stage=current')->assertOk();
        $this->assertStringContainsString('spreadsheetml', $xlsx->headers->get('Content-Type'));
        $this->assertStringStartsWith('PK', $xlsx->getContent()); // an .xlsx is a zip

        $pdf = $this->get('/api/v1/hr/employees/export?format=pdf&role=technician')->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->getJson('/api/v1/hr/employees/export?format=csv')->assertStatus(422);
        $this->forgetGuards()->actingAsUser($coordinator)->getJson('/api/v1/hr/employees/export?format=xlsx')->assertForbidden();
    }

    public function test_employee_list_shows_login_details_and_filters_by_them(): void
    {
        $ctx = $this->makeTenant();
        $coordinator = $this->makeUser($ctx['tenant'], Role::Coordinator);
        $coordinator->update(['extra_roles' => ['accountant'], 'email' => 'findme@example.test']);
        $invited = $this->makeUser($ctx['tenant'], Role::Technician);
        $invited->update(['status' => 'invited']);
        $this->forgetGuards()->actingAsUser($ctx['admin']);

        $this->getJson('/api/v1/hr/employees?stage=current&search=findme')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.extra_roles', ['accountant'])
            ->assertJsonPath('data.0.service_locations', [])
            ->assertJsonStructure(['data' => [['punch_status', 'last_login_at']]]);

        $this->getJson('/api/v1/hr/employees?stage=current&status=invited')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $invited->id);
        $this->getJson('/api/v1/hr/employees?status=nonsense')->assertStatus(422);
    }
}
