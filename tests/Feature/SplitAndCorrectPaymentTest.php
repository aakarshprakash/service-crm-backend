<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ActionTakenOption;
use App\Models\AuditLog;
use App\Models\CashClose;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\OfficeDayClose;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\NotificationService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A customer paying part cash, part UPI at the visit (two receipts, one message), and accounts correcting a receipt
 * that was recorded wrongly instead of deleting and re-entering it.
 */
class SplitAndCorrectPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $tech;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant] = $this->makeTenant();
        $this->tech = $this->makeUser($this->tenant, Role::Technician);
        $this->accountant = $this->makeUser($this->tenant, Role::Accountant);
    }

    /** Start a visit as the technician and return its id. */
    private function openVisit(): int
    {
        $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
        $this->punchIn($this->tech);

        return $this->actingAsUser($this->tech)->postJson("/api/v1/jobs/{$job->id}/visits/start", ['service_type' => 'tele_call'])->assertCreated()->json('data.id');
    }

    private function close(int $visitId, array $payment)
    {
        $action = $this->inTenant($this->tenant, fn () => ActionTakenOption::first());

        return $this->postJson("/api/v1/visits/{$visitId}/complete", [
            'status' => 'completed', 'action_taken_id' => $action->id, 'service_summary' => 'Gas top-up', 'labour_charge' => 250000,
        ] + $payment);
    }

    /** An invoice of $total with a receipt the technician collected. */
    private function receipt(int $total, string $method, int $amount, ?User $by = null, $at = null): Payment
    {
        return $this->inTenant($this->tenant, function () use ($total, $method, $amount, $by, $at) {
            $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
            $job->visits()->create(['technician_id' => $this->tech->id, 'visit_date' => now()->toDateString(), 'service_type' => 'on_site',
                'start_time' => now(), 'end_time' => now(), 'status' => 'completed', 'labour_charge' => $total, 'total_charge' => $total]);
            $invoice = app(InvoiceService::class)->syncForJob($job);

            return app(PaymentService::class)->recordOffline($invoice, $amount, $method, [
                'collected_by' => ($by ?? $this->tech)->id, 'reference_no' => $method === 'cash' ? null : 'REF1', 'paid_at' => $at ?? now(),
            ]);
        });
    }

    private function localDay(int $offset = 0): string
    {
        return now($this->tenant->timezone)->addDays($offset)->toDateString();
    }

    public function test_lookups_tell_the_app_the_server_takes_split_payments(): void
    {
        $this->actingAsUser($this->tech)->getJson('/api/v1/master/lookups')->assertOk()->assertJsonPath('data.billing.split_payments', true);
    }

    public function test_visit_closes_with_part_cash_part_upi_as_two_receipts_and_one_message(): void
    {
        $visitId = $this->openVisit();
        $notifications = $this->spy(NotificationService::class);

        $this->close($visitId, ['payment_method' => 'cash', 'amount_collected' => 20000, 'split_method' => 'upi', 'split_amount' => 230000])
            ->assertOk()
            ->assertJsonPath('data.invoice.payment_status', 'paid')
            ->assertJsonPath('data.invoice.paid_amount', 250000)
            ->assertJsonCount(2, 'data.payments')
            ->assertJsonPath('data.payment.method', 'cash');

        $rows = $this->inTenant($this->tenant, fn () => Payment::where('job_visit_id', $visitId)->orderBy('id')->get());
        $this->assertSame([['cash', 20000], ['upi', 230000]], $rows->map(fn ($p) => [$p->method, $p->amount])->all());
        $this->assertTrue($rows->every(fn ($p) => $p->collected_by === $this->tech->id));
        $this->assertSame(250000, $this->inTenant($this->tenant, fn () => JobVisit::find($visitId)->amount_collected));

        // One "payment received" message for both parts: the total, quoting both receipts.
        $notifications->shouldHaveReceived('notifyInvoiceCustomer')->once()->withArgs(fn ($invoice, $event, $vars) => $event === 'payment_received'
            && str_contains($vars['amount'], '2,500')
            && $vars['receipt_number'] === $rows[0]->receipt_number.', '.$rows[1]->receipt_number);

        // Only the cash part is with the technician for the cash close.
        $this->getJson('/api/v1/accounts/cash-summary?date='.$this->localDay())
            ->assertOk()->assertJsonPath('data.cash', 20000)->assertJsonPath('data.digital', 230000);
    }

    public function test_split_is_refused_when_it_does_not_add_up(): void
    {
        $visitId = $this->openVisit();

        $this->close($visitId, ['payment_method' => 'cash', 'amount_collected' => 20000, 'split_method' => 'cash', 'split_amount' => 1000])
            ->assertStatus(422)->assertJsonValidationErrors('split_method');
        $this->close($visitId, ['payment_method' => 'cash', 'amount_collected' => 200000, 'split_method' => 'upi', 'split_amount' => 100000])
            ->assertStatus(422)->assertJsonValidationErrors('amount_collected');
        $this->close($visitId, ['payment_method' => 'credit', 'split_method' => 'upi', 'split_amount' => 100000])
            ->assertStatus(422)->assertJsonValidationErrors('split_amount');
        $this->close($visitId, ['payment_method' => 'cash', 'amount_collected' => 20000, 'split_method' => 'cheque', 'split_amount' => 100000])
            ->assertStatus(422)->assertJsonValidationErrors('split_reference');

        // Nothing was saved by the refusals: the visit is still open and has no receipts.
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Payment::count()));
        $this->close($visitId, ['payment_method' => 'cash', 'amount_collected' => 250000])->assertOk()->assertJsonCount(1, 'data.payments');
    }

    public function test_accounts_correct_method_collector_date_and_amount_with_a_reason(): void
    {
        // Entered by the office as its own cash the next day; really ₹2,500 by UPI to the technician yesterday.
        $payment = $this->receipt(270000, 'cash', 270000, $this->accountant);
        $receipt = $payment->receipt_number;
        $this->actingAsUser($this->accountant);

        $this->patchJson("/api/v1/payments/{$payment->id}", ['method' => 'upi'])->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->patchJson("/api/v1/payments/{$payment->id}", [
            'method' => 'upi', 'amount' => 250000, 'collected_by' => $this->tech->id, 'paid_on' => $this->localDay(-1), 'reason' => 'Day book: GPay to Shameem on 1 Dec',
        ])->assertOk()
            ->assertJsonPath('data.receipt_number', $receipt)
            ->assertJsonPath('data.method', 'upi')
            ->assertJsonPath('data.collector.id', $this->tech->id)
            ->assertJsonPath('data.corrector.id', $this->accountant->id)
            ->assertJsonPath('data.correction_note', 'Day book: GPay to Shameem on 1 Dec');

        $this->inTenant($this->tenant, function () use ($payment) {
            $p = Payment::find($payment->id);
            $this->assertSame($this->localDay(-1), $p->paid_at->timezone($this->tenant->timezone)->toDateString());
            $invoice = Invoice::find($p->invoice_id);
            $this->assertSame(250000, $invoice->paid_amount);
            $this->assertSame('partial', $invoice->payment_status);
            $audit = AuditLog::where('model', 'Payment')->where('model_id', $p->id)->where('action', 'updated')->latest('id')->first();
            $this->assertSame('cash', $audit->changes['old']['method']);
            $this->assertSame('upi', $audit->changes['new']['method']);
        });

        // Listed with who corrected it.
        $this->getJson('/api/v1/payments?from='.$this->localDay(-2))->assertOk()->assertJsonPath('data.0.corrector.id', $this->accountant->id);
    }

    public function test_correction_guards(): void
    {
        $payment = $this->receipt(100000, 'cash', 60000);
        $this->actingAsUser($this->accountant);
        $reason = 'Recorded wrongly';

        // Technicians can't correct receipts.
        $this->actingAsUser($this->tech)->patchJson("/api/v1/payments/{$payment->id}", ['method' => 'upi', 'reason' => $reason])->assertForbidden();
        $this->actingAsUser($this->accountant);

        $this->patchJson("/api/v1/payments/{$payment->id}", ['method' => 'cash', 'reason' => $reason])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->patchJson("/api/v1/payments/{$payment->id}", ['amount' => 100001, 'reason' => $reason])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->patchJson("/api/v1/payments/{$payment->id}", ['method' => 'cheque', 'reason' => $reason])->assertStatus(422)->assertJsonValidationErrors('reference_no');
        $this->patchJson("/api/v1/payments/{$payment->id}", ['paid_on' => $this->localDay(1), 'reason' => $reason])->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $other = $this->makeTenant('other')['admin'];
        $this->patchJson("/api/v1/payments/{$payment->id}", ['collected_by' => $other->id, 'reason' => $reason])->assertStatus(422)->assertJsonValidationErrors('collected_by');

        // Back to the office counter, and a reference-only fix, both fine.
        $this->patchJson("/api/v1/payments/{$payment->id}", ['collected_by' => null, 'reason' => $reason])->assertOk()->assertJsonPath('data.collector', null);
        $this->patchJson("/api/v1/payments/{$payment->id}", ['method' => 'upi', 'reference_no' => 'UTR1', 'reason' => $reason])->assertOk();
    }

    public function test_receipt_in_a_cash_close_or_a_closed_day_cannot_change(): void
    {
        $closed = $this->receipt(100000, 'cash', 100000);
        $this->actingAsUser($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->localDay(), 'amount_confirmed' => 100000])->assertCreated();
        $this->actingAsUser($this->accountant);

        $this->patchJson("/api/v1/payments/{$closed->id}", ['method' => 'upi', 'reason' => 'GPay really'])
            ->assertStatus(422)->assertJsonValidationErrors('payment');

        // Moving another receipt onto a day the technician has already closed would leave it out of every close.
        $later = $this->receipt(50000, 'cash', 50000, $this->accountant);
        $this->patchJson("/api/v1/payments/{$later->id}", ['collected_by' => $this->tech->id, 'reason' => 'Was the technician'])
            ->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => CashClose::count()));

        // A closed office day locks money changes on it.
        $this->inTenant($this->tenant, fn () => OfficeDayClose::create([
            'close_date' => $this->localDay(), 'period_from' => $this->localDay(), 'opening_cash' => 0, 'counter_receipts' => 0, 'other_income' => 0,
            'from_technicians' => 0, 'from_bank' => 0, 'cash_expenses' => 0, 'to_bank' => 0, 'expected_cash' => 0, 'counted_cash' => 0, 'difference' => 0,
        ]));
        $this->patchJson("/api/v1/payments/{$later->id}", ['method' => 'upi', 'reason' => 'GPay really'])
            ->assertStatus(422)->assertJsonValidationErrors('paid_on');
    }
}
