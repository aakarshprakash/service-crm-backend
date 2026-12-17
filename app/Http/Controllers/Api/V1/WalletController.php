<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WalletEntry;
use App\Services\OfficeDayCloseService;
use App\Services\WalletService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/** The office wallet: money given to a technician only for job expenses, apart from their daily cash close. */
class WalletController extends Controller
{
    public function __construct(private WalletService $wallet) {}

    /** A wallet's balance and every entry. Technicians see their own; the office picks one. */
    public function show(Request $request): JsonResponse
    {
        $technician = $request->user();
        if (! $technician->isTechnician()) {
            $request->validate(['technician_id' => ['required', 'integer']], ['technician_id.required' => 'Select a technician.']);
            $technician = User::inTenant()->where('role', Role::Technician->value)->findOrFail($request->integer('technician_id'));
        }

        return $this->ok($this->wallet->statement($technician));
    }

    /** Add a wallet advance (topup), or record money given back (return). */
    public function store(Request $request): JsonResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $data = $request->validate([
            'technician_id' => ['required', 'integer', Rule::exists('users', 'id')->where('tenant_id', $tenant->id)->where('role', Role::Technician->value)],
            'type' => ['required', Rule::in(WalletEntry::TYPES)],
            'amount' => ['required', 'integer', 'min:100', 'max:100000000'],
            'entry_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now($tenant->timezone)->toDateString()],
            'method' => ['required', Rule::in(WalletEntry::METHODS)],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['technician_id.exists' => 'Select a technician.', 'amount.min' => 'Enter an amount of at least 1.'], ['entry_date' => 'date']);
        app(OfficeDayCloseService::class)->assertOpen($data['entry_date'], 'entry_date');

        $entry = $this->wallet->record(User::findOrFail($data['technician_id']), Arr::except($data, 'technician_id'), $request->user());

        return $this->created($entry->load('technician:id,name'), $entry->isTopup() ? 'Wallet advance added.' : 'Wallet return recorded.');
    }

    /** Remove an entry made by mistake. */
    public function destroy(int $id): JsonResponse
    {
        $entry = WalletEntry::findOrFail($id);
        app(OfficeDayCloseService::class)->assertOpen($entry->entry_date->toDateString(), 'wallet');
        $this->wallet->remove($entry);

        return $this->ok(null, 'Wallet entry removed.');
    }
}
