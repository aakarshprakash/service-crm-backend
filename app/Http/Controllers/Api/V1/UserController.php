<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\PunchLog;
use App\Models\Review;
use App\Models\ServiceJob;
use App\Models\User;
use App\Notifications\UserInvitation;
use App\Support\Audit;
use App\Support\Impersonation;
use App\Support\Sessions;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $users = User::inTenant()
            ->where('role', '!=', Role::Customer->value)
            ->with(['branch:id,name', 'serviceLocations:id,name'])
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->string('role')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = $this->like($request->string('search'));
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like));
            })
            ->orderBy('name')
            ->paginate($this->perPage($request));

        return $this->paginated($users);
    }

    /** Lightweight list for dropdowns (technicians, assisted staff). */
    public function options(Request $request): JsonResponse
    {
        $users = User::inTenant()->where('status', 'active')
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->string('role')))
            ->where('role', '!=', Role::Customer->value)
            ->when($request->string('role')->toString() === Role::Technician->value, fn ($q) => $q->withCount([
                'assignedJobs as open_jobs' => fn ($j) => $j->whereIn('status', ['open', 'pending', 'part_pending', 'cancel_requested', 'in_progress']),
            ]))
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'branch_id', 'punch_status', 'phone']);

        return $this->ok($users);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $user = User::inTenant()->with(['branch:id,name', 'serviceLocations:id,name'])->findOrFail($id);
        $stats = null;
        if ($user->role === Role::Technician) {
            $jobs = fn () => ServiceJob::where('assigned_technician_id', $user->id);
            $monthStart = now(app(TenantContext::class)->tenant()->timezone)->startOfMonth()->utc();
            $stats = [
                'open_jobs' => $jobs()->whereIn('status', ['open', 'pending', 'part_pending', 'cancel_requested', 'in_progress'])->count(),
                'completed_this_month' => $jobs()->where('status', 'completed')->where('completed_at', '>=', $monthStart)->count(),
                'completed_total' => $jobs()->where('status', 'completed')->count(),
                'rating' => ($avg = Review::where('technician_id', $user->id)->avg('rating')) !== null ? round((float) $avg, 1) : null,
                'reviews' => Review::where('technician_id', $user->id)->count(),
                'recent_jobs' => $request->user()->can('jobs.view')
                    ? $jobs()->with(['customer:id,name', 'complaintType:id,name'])->latest('id')->limit(6)
                        ->get(['id', 'crm_call_id', 'status', 'customer_id', 'complaint_type_id', 'scheduled_at', 'created_at'])
                    : [],
            ];
        }

        return $this->ok($user->toArray() + ['stats' => $stats]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $this->cleanExtraRoles($data, null, $request);
        $locations = $this->pullLocations($data);
        $tenant = app(TenantContext::class)->tenant();
        $this->enforcePlanLimits($data['role']);

        $user = new User($data);
        $user->tenant_id = $tenant->id;
        $user->status = ! empty($data['password']) ? 'active' : 'invited';
        // A password chosen by the admin is temporary: the person picks their own at first sign-in.
        $user->must_change_password = ! empty($data['password']);
        $user->save();
        if ($locations !== null) {
            $user->serviceLocations()->sync($locations);
        }

        if ($user->status === 'invited') {
            $this->sendInvite($user);
        }

        return $this->created($user->load(['branch:id,name', 'serviceLocations:id,name']), $user->status === 'invited'
            ? 'User created. An invitation email has been sent.'
            : 'User created.');
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = User::inTenant()->where('role', '!=', Role::Customer->value)->findOrFail($id);
        $data = $this->validated($request, $user);
        $this->cleanExtraRoles($data, $user, $request);
        $locations = $this->pullLocations($data);

        if ($user->id === $request->user()->id && isset($data['role']) && $data['role'] !== $user->role->value) {
            throw ValidationException::withMessages(['role' => 'You cannot change your own role.']);
        }
        if (isset($data['role']) && $data['role'] !== $user->role->value) {
            $this->enforcePlanLimits($data['role']);
        }
        $newPassword = ! empty($data['password']);
        if (! $newPassword) {
            unset($data['password']);
        }
        $user->update($data);
        if ($newPassword && $user->id !== $request->user()->id) {
            // Same as "Set temporary password": old sessions end, a new password is chosen at sign-in.
            $user->forceFill(['must_change_password' => true])->save();
            Sessions::revokeAll($user);
            Audit::log('user.password_set', $user);
        }
        if ($locations !== null) {
            $user->serviceLocations()->sync($locations);
        }

        return $this->ok($user->load(['branch:id,name', 'serviceLocations:id,name']), 'User updated.');
    }

    /** FR-2.5: deactivate without deleting history; revokes all sessions / tokens. */
    public function setStatus(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'inactive'])]]);
        $user = User::inTenant()->findOrFail($id);
        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages(['status' => 'You cannot deactivate your own account.']);
        }
        if ($data['status'] === 'active') {
            $this->enforcePlanLimits($user->role->value);
        }
        $user->update(['status' => $data['status']]);
        if ($data['status'] === 'inactive') {
            Sessions::revokeAll($user);
        }

        return $this->ok($user, $data['status'] === 'active' ? 'User activated.' : 'User deactivated.');
    }

    /** Where this person is signed in: web browsers, Technician app, Manager app. */
    public function sessions(int $id): JsonResponse
    {
        $user = $this->staff($id);

        return $this->ok([
            'sessions' => Sessions::list($user),
            'push_devices' => $user->deviceTokens()->get(['id', 'platform', 'app', 'updated_at']),
            'last_login_at' => $user->last_login_at,
            'password_changed_at' => $user->password_changed_at,
            'must_change_password' => $user->mustChangePassword(),
            'two_factor_enabled' => $user->hasTwoFactor(),
            'two_factor_method' => $user->hasTwoFactor() ? $user->two_factor_method : null,
        ]);
    }

    /** For someone who lost the phone or mailbox their sign-in codes go to. They can set it up again. */
    public function resetTwoFactor(Request $request, int $id): JsonResponse
    {
        $user = $this->staff($id);
        // Servon support, signed in as an admin who is locked out, may switch it off for that admin.
        if ($user->id === $request->user()->id && Impersonation::id() === null) {
            throw ValidationException::withMessages(['two_factor' => 'Turn off your own two-step sign-in in My profile.']);
        }
        if (! $user->hasTwoFactor()) {
            throw ValidationException::withMessages(['two_factor' => "{$user->name} does not use two-step sign-in."]);
        }
        $user->forceFill(['two_factor_secret' => null, 'two_factor_method' => 'app', 'two_factor_confirmed_at' => null])->save();
        Audit::log('user.2fa_reset', $user);

        return $this->ok(null, "Two-step sign-in is off for {$user->name}.");
    }

    /** Signs the person out of one device (e.g. a lost phone). */
    public function revokeSession(Request $request, int $id, int $session): JsonResponse
    {
        $user = $this->staff($id);
        $token = $user->tokens()->whereKey($session)->firstOrFail();
        $token->delete();
        // No phone of that app left signed in: stop its push notifications too.
        if ($token->app && $token->app !== 'web' && ! $user->tokens()->where('app', $token->app)->exists()) {
            $user->deviceTokens()->where('app', $token->app)->delete();
        }
        Audit::log('user.session_revoked', $user, ['session' => $session, 'device' => $token->name]);

        return $this->ok(null, "{$user->name} was signed out of {$token->name}.");
    }

    /** Remote sign-out from every browser and phone, without deactivating the account. */
    public function signOutEverywhere(Request $request, int $id): JsonResponse
    {
        $user = $this->staff($id);
        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages(['user' => 'Use “Sign out other devices” on your profile to sign yourself out elsewhere.']);
        }
        $count = Sessions::revokeAll($user);
        Audit::log('user.signed_out', $user, ['sessions' => $count]);

        return $this->ok(['signed_out' => $count], "{$user->name} was signed out of {$count} device(s).");
    }

    /**
     * Password help from the admin: either a temporary password (shown once, must be changed at the
     * next sign-in) or a reset link by email. Both sign the person out everywhere.
     */
    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['temporary', 'link'])],
            'password' => ['nullable', 'string', PasswordRule::defaults()],
        ]);
        $user = $this->staff($id);
        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages(['user' => 'Change your own password from your profile.']);
        }

        if ($data['mode'] === 'link') {
            if (! $user->email) {
                throw ValidationException::withMessages(['mode' => 'This person has no email address. Set a temporary password instead.']);
            }
            Password::broker()->sendResetLink(['email' => $user->email]);
            Sessions::revokeAll($user);
            Audit::log('user.password_reset_link', $user);

            return $this->ok(null, "A password reset link was emailed to {$user->email}. They have been signed out.");
        }

        $temporary = $data['password'] ?? $this->temporaryPassword();
        $user->forceFill(['password' => $temporary, 'must_change_password' => true, 'status' => $user->status === 'invited' ? 'active' : $user->status])->save();
        Sessions::revokeAll($user);
        Audit::log('user.password_set', $user);

        return $this->ok(['temporary_password' => $temporary], 'Temporary password set. Share it with them privately; they choose their own at the next sign-in.');
    }

    /** Readable but strong: e.g. "Kite-7429-Moss". */
    private function temporaryPassword(): string
    {
        $words = ['Kite', 'Moss', 'Reef', 'Pine', 'Lark', 'Dune', 'Fern', 'Opal', 'Sage', 'Wren', 'Flint', 'Cove', 'Birch', 'Comet', 'Delta', 'Ember'];

        return $words[random_int(0, 15)].'-'.random_int(1000, 9999).'-'.strtolower($words[random_int(0, 15)]).'!';
    }

    private function staff(int $id): User
    {
        return User::inTenant()->where('role', '!=', Role::Customer->value)->findOrFail($id);
    }

    public function resendInvite(int $id): JsonResponse
    {
        $user = User::inTenant()->where('status', 'invited')->findOrFail($id);
        $this->sendInvite($user);

        return $this->ok(null, 'Invitation sent.');
    }

    /** FR-2.4 technician punch in / out. */
    // Punching moved to HrController::punch (geo-fenced attendance, v2.1).

    public function punchLogs(Request $request): JsonResponse
    {
        $logs = PunchLog::with('user:id,name')
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('date'), fn ($q) => $q->whereDate('created_at', $request->date('date')))
            ->latest('created_at')
            ->paginate($this->perPage($request));

        return $this->paginated($logs);
    }

    private function validated(Request $request, ?User $user = null): array
    {
        $tenantId = app(TenantContext::class)->id();

        return $request->validate([
            'name' => [$user ? 'sometimes' : 'required', 'string', 'max:100'],
            'email' => [$user ? 'sometimes' : 'required', 'email:rfc', 'max:150', Rule::unique('users', 'email')->ignore($user?->id)],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{7,20}$/',
                Rule::unique('users', 'phone')->where('tenant_id', $tenantId)->ignore($user?->id)],
            'role' => [$user ? 'sometimes' : 'required', Rule::in(Role::staffRoles())],
            'extra_roles' => ['sometimes', 'nullable', 'array', 'max:8'],
            'extra_roles.*' => ['string', 'distinct', Rule::in(Role::officeRoles())],
            'branch_id' => ['nullable', 'integer', Rule::exists(Branch::class, 'id')->where('tenant_id', $tenantId)],
            'password' => ['nullable', 'string', PasswordRule::defaults()],
            'service_location_ids' => ['sometimes', 'array', 'max:200'],
            'service_location_ids.*' => ['integer', Rule::exists('service_locations', 'id')->where('tenant_id', $tenantId)],
        ]);
    }

    /**
     * Extra roles only add office abilities: a technician gets none, the main role is not repeated,
     * and nobody changes their own (same as the main role).
     */
    private function cleanExtraRoles(array &$data, ?User $user, Request $request): void
    {
        $main = $data['role'] ?? $user?->role->value;
        if (! array_key_exists('extra_roles', $data)) {
            if ($user?->extra_roles && $main === Role::Technician->value) {
                $data['extra_roles'] = null; // became a technician: office extras no longer apply
            }

            return;
        }
        $extras = array_values(array_diff($data['extra_roles'] ?? [], [$main]));
        if ($extras && $main === Role::Technician->value) {
            throw ValidationException::withMessages(['extra_roles' => 'A technician cannot have extra roles. Give them an office role as the main role instead.']);
        }
        $current = $user?->extra_roles ?? [];
        if ($user && $user->id === $request->user()->id && collect($extras)->sort()->values()->all() !== collect($current)->sort()->values()->all()) {
            throw ValidationException::withMessages(['extra_roles' => 'You cannot change your own extra roles.']);
        }
        $data['extra_roles'] = $extras ?: null;
    }

    /** Service locations are a relation, not a column. */
    private function pullLocations(array &$data): ?array
    {
        if (! array_key_exists('service_location_ids', $data)) {
            return null;
        }
        $ids = array_values(array_unique(array_map('intval', $data['service_location_ids'] ?? [])));
        unset($data['service_location_ids']);

        return $ids;
    }

    private function enforcePlanLimits(string $role): void
    {
        $tenant = app(TenantContext::class)->tenant();
        $plan = $tenant?->plan;
        if (! $plan) {
            return;
        }
        $active = User::inTenant()->whereIn('status', ['active', 'invited'])->where('role', '!=', Role::Customer->value);
        if ($role === Role::Technician->value && (clone $active)->where('role', Role::Technician->value)->count() >= $plan->max_technicians) {
            throw ValidationException::withMessages(['role' => "Your {$plan->name} plan allows up to {$plan->max_technicians} technicians. Upgrade to add more."]);
        }
        if ($role !== Role::Technician->value && (clone $active)->where('role', '!=', Role::Technician->value)->count() >= $plan->max_users) {
            throw ValidationException::withMessages(['role' => "Your {$plan->name} plan allows up to {$plan->max_users} office users. Upgrade to add more."]);
        }
    }

    private function sendInvite(User $user): void
    {
        $token = Password::broker()->createToken($user);
        $user->notify(new UserInvitation($token, app(TenantContext::class)->tenant()->name, $user->role->label()));
    }
}
