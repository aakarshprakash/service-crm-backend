<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\CashAdvance;
use App\Models\CashClose;
use App\Models\User;
use App\Services\CashCloseService;
use App\Services\OfficeDayCloseService;
use App\Support\Audit;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Money the office pays a technician: for job expenses before they spend it, or to settle what the office owes
 * them. It goes on their running balance with the company, against their collections and approved expenses.
 */
class CashAdvanceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $data = $request->validate([
            'technician_id' => ['required', 'integer', Rule::exists('users', 'id')->where('tenant_id', $tenant->id)->where('role', Role::Technician->value)],
            'amount' => ['required', 'integer', 'min:100', 'max:100000000'],
            'given_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now($tenant->timezone)->toDateString()],
            'method' => ['required', Rule::in(CashAdvance::METHODS)],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:300'],
            // Settles what this checked handover says the office owes them: the payment joins that handover.
            'cash_close_id' => ['nullable', 'integer'],
        ], ['technician_id.exists' => 'Select a technician.', 'amount.min' => 'Enter an amount of at least 1.'], ['given_on' => 'date']);
        app(OfficeDayCloseService::class)->assertOpen($data['given_on'], 'given_on');

        if ($closeId = $data['cash_close_id'] ?? null) {
            $close = CashClose::where('technician_id', $data['technician_id'])->findOrFail($closeId);
            $payment = app(CashCloseService::class)->payOwed($close, Arr::except($data, ['cash_close_id', 'technician_id']), $request->user());

            return $this->created($payment->load('technician:id,name'), 'Payment recorded.');
        }
        unset($data['cash_close_id']);

        $advance = DB::transaction(function () use ($data, $request) {
            // The same lock a cash close takes, so an advance can't slip between a close's totals and its save.
            User::whereKey($data['technician_id'])->lockForUpdate()->first();

            return CashAdvance::create($data + ['given_by' => $request->user()->id]);
        });

        return $this->created($advance->load('technician:id,name'), 'Payment recorded.');
    }

    /** Remove an advance entered by mistake, while no cash close has taken it in. */
    public function destroy(int $id): JsonResponse
    {
        $advance = CashAdvance::findOrFail($id);
        if ($advance->cash_close_id) {
            throw ValidationException::withMessages(['advance' => 'This payment is part of a cash close. Revert that handover first.']);
        }
        app(OfficeDayCloseService::class)->assertOpen($advance->given_on->toDateString(), 'advance');
        Audit::log('cash_advance.deleted', $advance, $advance->only(['technician_id', 'amount', 'method', 'note']) + ['given_on' => $advance->given_on->toDateString()]);
        $advance->delete();

        return $this->ok(null, 'Payment removed.');
    }
}
