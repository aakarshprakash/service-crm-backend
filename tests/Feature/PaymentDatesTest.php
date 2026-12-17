<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\CashClose;
use App\Models\Invoice;
use App\Models\OfficeDayClose;
use App\Models\Payment;
use App\Models\ServiceJob;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Money sits on the day it was received, under whoever collected it, and a receipt typed wrong can be corrected. */
class PaymentDatesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $accountant;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        // 2:00 in the morning in India, still the evening before in UTC: the hours where the two disagree on the day.
        $this->travelTo('2026-12-16 20:30:00');
        ['tenant' => $this->tenant] = $this->makeTenant();
        $this->tenant->update(['timezone' => 'Asia/Kolkata']);
        $this->accountant = $this->makeUser($this->tenant, Role::Accountant);
        $this->tech = $this->makeUser($this->tenant, Role::Technician);
        $this->actingAsUser($this->accountant);
    }

    /** A job whose visit was closed at a UTC time, with or without charges. */
    private function job(string $closedAt = '2026-12-01 12:00:00', int $labour = 0, string $status = 'part_pending'): ServiceJob
    {
        return $this->inTenant($this->tenant, function () use ($closedAt, $labour, $status) {
            $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
            $job->visits()->create(['technician_id' => $this->tech->id, 'visit_date' => substr($closedAt, 0, 10), 'service_type' => 'on_site',
                'start_time' => $closedAt, 'end_time' => $closedAt, 'status' => $status, 'labour_charge' => $labour, 'total_charge' => $labour]);

            return $job;
        });
    }

    private function invoice(int $total = 100000): Invoice
    {
        $job = $this->job(labour: $total, status: 'completed');

        return $this->inTenant($this->tenant, fn () => app(InvoiceService::class)->syncForJob($job));
    }

    private function localDay(mixed $at): string
    {
        return $at->copy()->timezone('Asia/Kolkata')->toDateString();
    }

    private function payment(int $id): Payment
    {
        return $this->inTenant($this->tenant, fn () => Payment::findOrFail($id));
    }

    private function pay(Invoice $invoice, array $data): int
    {
        return $this->postJson("/api/v1/invoices/{$invoice->id}/pay", $data)->assertCreated()->json('data.id');
    }

    private function handedOver(string $day): void
    {
        $this->inTenant($this->tenant, fn () => CashClose::create(['technician_id' => $this->tech->id, 'close_date' => $day, 'status' => 'submitted', 'submitted_at' => now()]));
    }

    public function test_a_blank_collector_stays_blank_and_who_typed_it_is_kept(): void
    {
        $payment = $this->payment($this->pay($this->invoice(), ['amount' => 1000, 'method' => 'cash']));

        $this->assertNull($payment->collected_by);
        $this->assertSame($this->accountant->id, $payment->entered_by);
        $this->assertSame('2026-12-17', $this->localDay($payment->paid_at));
    }

    public function test_a_payment_goes_on_the_day_and_technician_chosen_and_the_register_says_it_was_entered_later(): void
    {
        $this->pay($this->invoice(), ['amount' => 1000, 'method' => 'cash', 'paid_at' => '2026-12-01', 'collected_by' => $this->tech->id]);

        $day = $this->getJson('/api/v1/books/register?from=2026-12-01&to=2026-12-01')->assertOk()->json('data.days.0');
        $this->assertSame($this->tech->id, $day['receipts'][0]['user_id']);
        $this->assertSame(1000, $day['totals']['cash_in']);
        $this->assertSame('2026-12-17', $day['receipts'][0]['lines'][0]['entered_on']);
        $this->assertSame($this->accountant->name, $day['receipts'][0]['lines'][0]['entered_by']);
    }

    public function test_today_is_the_companys_day_and_the_future_is_refused(): void
    {
        $invoice = $this->invoice();
        $today = $this->payment($this->pay($invoice, ['amount' => 1000, 'method' => 'cash', 'paid_at' => '2026-12-17']));
        $this->assertSame('2026-12-17', $this->localDay($today->paid_at));
        $this->postJson("/api/v1/invoices/{$invoice->id}/pay", ['amount' => 1000, 'method' => 'cash', 'paid_at' => '2026-12-18'])
            ->assertStatus(422)->assertJsonValidationErrors('paid_at');
    }

    public function test_the_collector_must_be_a_technician_of_this_company(): void
    {
        $invoice = $this->invoice();
        ['tenant' => $other] = $this->makeTenant('other');
        foreach ([$this->accountant->id, $this->makeUser($other, Role::Technician)->id] as $id) {
            $this->postJson("/api/v1/invoices/{$invoice->id}/pay", ['amount' => 1000, 'method' => 'cash', 'collected_by' => $id])
                ->assertStatus(422)->assertJsonValidationErrors('collected_by');
        }
    }

    public function test_money_cannot_go_on_a_past_day_the_technician_has_handed_over(): void
    {
        $this->handedOver('2026-12-05');
        $invoice = $this->invoice();
        $body = ['amount' => 1000, 'method' => 'cash', 'collected_by' => $this->tech->id];

        $this->postJson("/api/v1/invoices/{$invoice->id}/pay", $body + ['paid_at' => '2026-12-01'])->assertStatus(422)->assertJsonValidationErrors('paid_at');
        $this->pay($invoice, $body + ['paid_at' => '2026-12-06']);
        // The office's own money that day isn't part of the technician's handover.
        $this->pay($invoice, ['amount' => 1000, 'method' => 'cash', 'paid_at' => '2026-12-01']);
    }

    public function test_cash_and_upi_make_a_receipt_each_or_nothing_at_all(): void
    {
        $invoice = $this->invoice(250000);
        $body = ['amount' => 250000, 'method' => 'cash', 'upi_reference' => 'GPAY1'];

        foreach ([['upi_amount' => 250000], ['upi_amount' => 100000, 'method' => 'upi']] as $bad) {
            $this->postJson("/api/v1/invoices/{$invoice->id}/pay", $bad + $body)->assertStatus(422)->assertJsonValidationErrors('upi_amount');
        }
        $this->postJson("/api/v1/invoices/{$invoice->id}/pay", ['amount' => 260000, 'upi_amount' => 100000] + $body)->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Payment::count()));

        $this->actingAsUser($this->tech)->postJson("/api/v1/invoices/{$invoice->id}/collect", $body + ['upi_amount' => 230000])->assertCreated();
        $rows = $this->inTenant($this->tenant, fn () => Payment::orderBy('id')->get());
        $this->assertSame([['cash', 20000, null], ['upi', 230000, 'GPAY1']], $rows->map(fn ($p) => [$p->method, $p->amount, $p->reference_no])->all());
        $this->assertSame([$this->tech->id], $rows->pluck('collected_by')->unique()->all());
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => $invoice->fresh()->balance_amount));
    }

    public function test_a_technician_closes_a_visit_paid_part_cash_part_upi(): void
    {
        $job = $this->inTenant($this->tenant, fn () => $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech));
        $this->punchIn($this->tech);
        $this->actingAsUser($this->tech);
        $visit = $this->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/visits/{$visit}/complete", ['status' => 'part_pending', 'service_summary' => 'Inspected', 'labour_charge' => 30000,
            'payment_method' => 'cash', 'amount_collected' => 30000, 'upi_amount' => 10000])
            ->assertOk()->assertJsonPath('data.invoice.balance_amount', 0)->assertJsonPath('data.payment.method', 'cash')
            ->assertJsonPath('data.payments.0.amount', 20000)->assertJsonPath('data.payments.1.method', 'upi')->assertJsonPath('data.payments.1.amount', 10000);
    }

    public function test_a_job_bill_is_dated_the_day_its_visit_closed_whatever_the_result(): void
    {
        $items = ['items' => [['type' => 'service', 'description' => 'Site visit charge', 'quantity' => 1, 'unit_price' => 30000]]];
        $made = fn (ServiceJob $job, array $data) => $this->postJson("/api/v1/jobs/{$job->id}/invoice", $items + $data)->assertCreated()->json('data');

        // Under the technician: the bill and the money are both from the visit.
        $bill = $made($this->job(), ['for_technician' => true, 'payment_method' => 'cash', 'amount_paid' => 30000]);
        $this->assertSame('2026-12-01', substr($bill['generated_at'], 0, 10));
        $this->assertSame('2026-12-01', $this->localDay($this->payment($bill['payments'][0]['id'])->paid_at));

        // Paid at the office: the bill is from the visit, the money from today.
        $bill = $made($this->job(), ['payment_method' => 'cash', 'amount_paid' => 30000]);
        $this->assertSame('2026-12-01', substr($bill['generated_at'], 0, 10));
        $this->assertSame('2026-12-17', $this->localDay($this->payment($bill['payments'][0]['id'])->paid_at));

        // Both can be chosen.
        $bill = $made($this->job(), ['invoice_date' => '2026-12-03', 'paid_on' => '2026-12-04', 'payment_method' => 'cash', 'amount_paid' => 30000]);
        $invoice = $this->inTenant($this->tenant, fn () => Invoice::findOrFail($bill['id']));
        $this->assertSame('2026-12-03', $this->localDay($invoice->generated_at));
        $this->assertSame('2026-12-04', $this->localDay($this->payment($bill['payments'][0]['id'])->paid_at));
    }

    public function test_a_receipt_can_be_corrected_and_split_without_changing_the_balance(): void
    {
        $invoice = $this->invoice(250000);
        $id = $this->pay($invoice, ['amount' => 250000, 'method' => 'cash', 'paid_at' => '2026-12-02']);

        $this->patchJson("/api/v1/payments/{$id}", ['paid_on' => '2026-12-01', 'collected_by' => $this->tech->id, 'method' => 'cash',
            'split_amount' => 230000, 'split_method' => 'upi', 'split_reference' => 'GPAY1', 'reason' => 'Part was GPay'])->assertOk();

        $rows = $this->inTenant($this->tenant, fn () => Payment::orderBy('id')->get());
        $this->assertSame([['cash', 20000], ['upi', 230000]], $rows->map(fn ($p) => [$p->method, $p->amount])->all());
        $this->assertCount(2, $rows->pluck('receipt_number')->filter()->unique());
        foreach ($rows as $p) {
            $this->assertSame('2026-12-01', $this->localDay($p->paid_at));
            $this->assertSame($this->tech->id, $p->collected_by);
        }
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => $invoice->fresh()->balance_amount));
        $log = $this->inTenant($this->tenant, fn () => AuditLog::where('action', 'payment.corrected')->firstOrFail());
        $this->assertSame('Part was GPay', $log->changes['reason']);
        $this->assertSame(250000, $log->changes['before']['amount']);
    }

    public function test_correcting_a_receipt_needs_a_reason_a_role_and_an_open_day(): void
    {
        $id = $this->pay($this->invoice(), ['amount' => 1000, 'method' => 'cash', 'paid_at' => '2026-12-06']);
        $body = ['paid_on' => '2026-12-06', 'collected_by' => null, 'method' => 'upi', 'reason' => 'It was GPay'];

        $this->patchJson("/api/v1/payments/{$id}", ['reason' => ''] + $body)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->patchJson("/api/v1/payments/{$id}", ['paid_on' => '2026-12-18'] + $body)->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->patchJson("/api/v1/payments/{$id}", ['split_amount' => 1000, 'split_method' => 'cash'] + $body)->assertStatus(422)->assertJsonValidationErrors('split_amount');
        $this->handedOver('2026-12-07');
        $this->patchJson("/api/v1/payments/{$id}", ['collected_by' => $this->tech->id] + $body)->assertStatus(422)->assertJsonValidationErrors('paid_on');
        foreach ([Role::Coordinator, Role::Technician] as $role) {
            $this->actingAsUser($this->makeUser($this->tenant, $role))->patchJson("/api/v1/payments/{$id}", $body)->assertForbidden();
        }

        $this->inTenant($this->tenant, fn () => Payment::whereKey($id)->update(['cash_close_id' => CashClose::value('id')]));
        $this->actingAsUser($this->accountant)->patchJson("/api/v1/payments/{$id}", $body)->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('cash', $this->payment($id)->method);
    }

    public function test_a_closed_office_day_locks_its_own_receipts_but_not_what_technicians_took_today(): void
    {
        $invoice = $this->invoice();
        $office = $this->pay($invoice, ['amount' => 1000, 'method' => 'cash']);
        $theirs = $this->pay($invoice, ['amount' => 1000, 'method' => 'cash', 'collected_by' => $this->tech->id]);
        $this->inTenant($this->tenant, fn () => OfficeDayClose::create(['close_date' => '2026-12-17', 'period_from' => '2026-12-17', 'closed_by' => $this->accountant->id]
            + array_fill_keys(['opening_cash', 'counter_receipts', 'other_income', 'from_technicians', 'from_bank', 'cash_expenses', 'to_bank', 'expected_cash', 'counted_cash', 'difference'], 0)));
        $body = ['paid_on' => '2026-12-17', 'method' => 'upi', 'reason' => 'It was GPay'];

        $this->patchJson("/api/v1/payments/{$office}", ['collected_by' => null] + $body)->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->patchJson("/api/v1/payments/{$theirs}", ['collected_by' => null] + $body)->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->patchJson("/api/v1/payments/{$theirs}", ['collected_by' => $this->tech->id] + $body)->assertOk()->assertJsonPath('data.method', 'upi');
    }

    public function test_only_the_date_of_a_bill_changes_and_only_while_editing_is_on(): void
    {
        $invoice = $this->invoice();
        $this->patchJson("/api/v1/invoices/{$invoice->id}/date", ['invoice_date' => '2026-11-30'])->assertStatus(422)->assertJsonValidationErrors('invoice');

        $admin = $this->makeUser($this->tenant, Role::Admin);
        $this->actingAsUser($admin)->putJson('/api/v1/invoice-edit', ['enabled' => true, 'password' => self::PASSWORD])->assertOk();
        $this->patchJson("/api/v1/invoices/{$invoice->id}/date", ['invoice_date' => '2026-12-18'])->assertStatus(422)->assertJsonValidationErrors('invoice_date');
        $this->patchJson("/api/v1/invoices/{$invoice->id}/date", ['invoice_date' => '2026-11-30'])->assertOk();

        $fresh = $this->inTenant($this->tenant, fn () => $invoice->fresh());
        $this->assertSame('2026-11-30', $this->localDay($fresh->generated_at));
        $this->assertSame([$invoice->total_amount, $invoice->invoice_number], [$fresh->total_amount, $fresh->invoice_number]);
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => $fresh->items()->count()));
    }
}
