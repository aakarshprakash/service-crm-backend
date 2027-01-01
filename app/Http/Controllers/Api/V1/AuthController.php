<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\Messaging\WebPushKeys;
use App\Services\NotificationService;
use App\Services\OtpService;
use App\Services\TenantProvisioningService;
use App\Support\Audit;
use App\Support\Impersonation;
use App\Support\Sessions;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;

class AuthController extends Controller
{
    /** Lifetime of a web app bearer token. */
    private const WEB_TOKEN_DAYS = 30;

    /** Public: active subscription plans for the sign-up page. */
    public function plans(): JsonResponse
    {
        return $this->ok(SubscriptionPlan::where('is_active', true)->orderBy('price')->get());
    }

    /** FR-1.4 tenant self sign-up (trial). */
    public function register(Request $request, TenantProvisioningService $provisioning): JsonResponse
    {
        $data = $request->validate([
            'company_name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('tenants', 'slug'), Rule::notIn(['www', 'api', 'admin', 'app', 'portal', 'mail'])],
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:150', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{7,20}$/'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
            'plan_id' => ['nullable', 'integer', 'exists:subscription_plans,id'],
        ], ['slug.regex' => 'Use lowercase letters, numbers and single hyphens only.']);

        ['tenant' => $tenant, 'admin' => $admin] = $provisioning->provision($data);
        Audit::log('tenant.registered', $tenant, [], $tenant->id);

        return $this->created($this->authPayload($request, $admin->fresh()), 'Your account is ready. Your free trial has started.');
    }

    /**
     * Web app login for staff and super admins, covering every role and the 2FA step.
     * Mobile clients use the narrower POST /auth/token instead.
     */
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'password' => ['required', 'string', 'max:200'],
            'code' => ['nullable', 'string', 'max:10'],
        ]);

        $user = $this->attempt(strtolower($credentials['email']), $credentials['password']);

        if ($challenge = $this->twoFactorChallenge($user, $credentials['code'] ?? null)) {
            return $challenge;
        }

        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        Audit::log('auth.login', $user, [], $user->tenant_id);

        return $this->ok($this->authPayload($request, $user));
    }

    /** Android / API clients: email or phone + password → Sanctum personal access token. */
    public function token(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:200'],
            'device_name' => ['required', 'string', 'max:100'],
            'company' => ['nullable', 'string', 'max:40'],
            // Which phone app is signing in; older technician builds don't send it.
            'app' => ['nullable', Rule::in(['technician', 'manager'])],
            // Builds that can ask for the sign-in code say so; older ones are told to use the web.
            'two_factor' => ['nullable', 'boolean'],
            'code' => ['nullable', 'string', 'max:10'],
        ]);
        $manager = ($data['app'] ?? null) === 'manager';

        $login = strtolower(trim($data['login']));
        if (! str_contains($login, '@')) {
            // Phone numbers are unique per tenant, so a company code disambiguates.
            $query = User::where('phone', $data['login']);
            if (! empty($data['company'])) {
                $query->whereHas('tenant', fn ($q) => $q->where('slug', $data['company']));
            }
            $candidates = $query->limit(2)->get();
            if ($candidates->count() > 1) {
                throw ValidationException::withMessages(['company' => 'Enter your company code to continue.']);
            }
            $login = $candidates->first()?->email ?? '__none__';
        }

        $user = $this->attempt($login, $data['password']);
        if ($user->role !== Role::Technician && ! $user->role->isOffice()) {
            throw ValidationException::withMessages(['login' => 'This account cannot sign in to the mobile app.']);
        }
        if ($manager && $user->role === Role::Technician) {
            throw ValidationException::withMessages(['login' => 'Technicians sign in with the Servon Technician app.']);
        }
        if ($manager && ! $user->tenant?->feature('manager_app')) {
            throw ValidationException::withMessages(['login' => 'The Servon Manager app is not included in your company’s plan. Contact Servon support to add it.']);
        }
        if ($user->needsTwoFactor() && ! ($data['two_factor'] ?? false)) {
            throw ValidationException::withMessages(['login' => 'This account asks for a sign-in code. Update the app to enter it, or sign in on the web.']);
        }
        if ($challenge = $this->twoFactorChallenge($user, $data['code'] ?? null)) {
            return $challenge;
        }

        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        // Manager app tokens are marked so they stop working if the plan loses the add-on (ResolveTenant).
        $token = Sessions::issue($user, mb_substr($data['device_name'], 0, 100), $manager ? ['*', 'app:manager'] : ['*'], now()->addDays(30), $manager ? 'manager' : 'technician', $request);
        Audit::log('auth.token', $user, ['device' => $data['device_name']], $user->tenant_id);

        return $this->ok(['token' => $token->plainTextToken, 'expires_at' => $token->accessToken->expires_at, 'user' => $this->profile($user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        // The phone stops receiving this user's push notifications once they sign out.
        if ($request->filled('device_token') && $request->user()) {
            DeviceToken::where('user_id', $request->user()->id)->where('token', (string) $request->input('device_token'))->delete();
        }
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $this->ok(null, 'Signed out.');
    }

    public function me(Request $request): JsonResponse
    {
        return $this->ok(['user' => $this->profile($request->user())]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{7,20}$/'],
        ]);
        $user->update($data);

        return $this->ok(['user' => $this->profile($user)], 'Profile updated.');
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', PasswordRule::defaults(), 'different:current_password'],
        ]);
        $user = $request->user();
        $user->forceFill(['password' => $data['password'], 'must_change_password' => false, 'password_changed_at' => now()])->save();
        Audit::log('auth.password_changed', $user);
        // Sign out other devices.
        $user->tokens()->when($user->currentAccessToken() instanceof PersonalAccessToken,
            fn ($q) => $q->where('id', '!=', $user->currentAccessToken()->id))->delete();
        if ($request->hasSession()) {
            Auth::guard('web')->logoutOtherDevices($data['password']);
        }

        return $this->ok(null, 'Password changed.');
    }

    /** Where I'm signed in: this browser, my phones. */
    public function sessions(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken();

        return $this->ok(Sessions::list($request->user(), $current instanceof PersonalAccessToken ? $current->id : null));
    }

    public function revokeSession(Request $request, int $id): JsonResponse
    {
        $request->user()->tokens()->whereKey($id)->firstOrFail()->delete();
        Audit::log('auth.session_revoked', $request->user(), ['session' => $id]);

        return $this->ok(null, 'Signed out of that device.');
    }

    public function signOutOthers(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken();
        $count = Sessions::revokeAll($request->user(), $current instanceof PersonalAccessToken ? $current->id : -1);
        Audit::log('auth.signed_out_others', $request->user(), ['sessions' => $count]);

        return $this->ok(['signed_out' => $count], $count ? "Signed out of {$count} other device(s)." : 'No other devices were signed in.');
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);
        Password::broker()->sendResetLink(['email' => strtolower($request->string('email'))]);

        // Same response whether or not the account exists (no user enumeration).
        return $this->ok(null, 'If an account exists for that email, a reset link has been sent.');
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);

        $status = Password::broker()->reset(
            ['email' => strtolower($data['email'])] + $data,
            function (User $user, string $password) {
                $user->forceFill(['password' => $password, 'must_change_password' => false, 'password_changed_at' => now(), 'status' => $user->status === 'invited' ? 'active' : $user->status])->save();
                $user->tokens()->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This reset link is invalid or has expired.']);
        }

        return $this->ok(null, 'Password updated. You can now sign in.');
    }

    // ---- Two-step sign-in: a code from an authenticator app (TOTP) or by email ----

    /** Null when no code is needed or the code is right; otherwise the answer asking for one. */
    private function twoFactorChallenge(User $user, ?string $code): ?JsonResponse
    {
        if (! $user->needsTwoFactor()) {
            return null;
        }
        $byEmail = $user->two_factor_method === 'email';
        $otp = app(OtpService::class);
        if ($code === null || $code === '') {
            if ($byEmail) {
                $otp->issueByEmail($user, 'two_factor');
            }

            return $this->ok(
                ['two_factor' => true, 'method' => $byEmail ? 'email' : 'app', 'sent_to' => $byEmail ? self::maskEmail($user->email) : null],
                $byEmail ? 'We emailed you a 6-digit code.' : 'Enter the 6-digit code from your authenticator app.'
            );
        }
        $valid = $byEmail
            ? $otp->verifyForUser($user, 'two_factor', $code)
            : (bool) app(Google2FA::class)->verifyKey($user->two_factor_secret, $code, 1);
        if (! $valid) {
            throw ValidationException::withMessages(['code' => $byEmail ? 'This code is wrong or has expired. Check the latest email, or send a new code.' : 'Wrong code. Enter the one your authenticator app shows now.']);
        }

        return null;
    }

    private static function maskEmail(string $email): string
    {
        [$name, $domain] = explode('@', $email, 2) + [1 => ''];

        return mb_substr($name, 0, 2).str_repeat('•', max(2, mb_strlen($name) - 2)).'@'.$domain;
    }

    /** Starts setup: a QR code for an authenticator app, or a code sent to the person's email. */
    public function twoFactorSetup(Request $request, Google2FA $google2fa, OtpService $otp): JsonResponse
    {
        $method = $request->validate(['method' => ['sometimes', Rule::in(['app', 'email'])]])['method'] ?? 'app';
        $user = $request->user();
        if (! $user->twoFactorAllowed()) {
            throw ValidationException::withMessages(['two_factor' => 'Your company has two-step sign-in switched off.']);
        }
        if ($user->hasTwoFactor()) {
            throw ValidationException::withMessages(['two_factor' => 'Two-step sign-in is already on.']);
        }
        if ($method === 'email') {
            if (! $user->email || str_ends_with($user->email, '.local')) {
                throw ValidationException::withMessages(['method' => 'Your account has no real email address. Use an authenticator app, or ask your administrator to add your email.']);
            }
            $otp->issueByEmail($user, 'two_factor_setup');

            return $this->ok(['method' => 'email', 'sent_to' => $user->email], 'We emailed you a 6-digit code.');
        }
        $secret = $google2fa->generateSecretKey(32);
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null])->save();

        return $this->ok([
            'method' => 'app',
            'secret' => $secret,
            'otpauth_url' => $google2fa->getQRCodeUrl(config('app.name'), $user->email, $secret),
        ]);
    }

    public function twoFactorConfirm(Request $request, Google2FA $google2fa, OtpService $otp): JsonResponse
    {
        $method = $request->validate(['code' => ['required', 'digits:6'], 'method' => ['sometimes', Rule::in(['app', 'email'])]])['method'] ?? 'app';
        $user = $request->user();
        if (! $user->twoFactorAllowed() || $user->hasTwoFactor()) {
            throw ValidationException::withMessages(['two_factor' => $user->hasTwoFactor() ? 'Two-step sign-in is already on.' : 'Your company has two-step sign-in switched off.']);
        }
        if ($method === 'email') {
            if (! $otp->verifyForUser($user, 'two_factor_setup', $request->string('code'))) {
                throw ValidationException::withMessages(['code' => 'This code is wrong or has expired.']);
            }
        } elseif (! $user->two_factor_secret || ! $google2fa->verifyKey($user->two_factor_secret, $request->string('code'), 1)) {
            throw ValidationException::withMessages(['code' => 'Invalid code. Check your authenticator app and try again.']);
        }
        $user->forceFill(['two_factor_method' => $method, 'two_factor_confirmed_at' => now()] + ($method === 'email' ? ['two_factor_secret' => null] : []))->save();
        Audit::log('auth.2fa_enabled', $user, ['method' => $method], $user->tenant_id);

        return $this->ok(['user' => $this->profile($user)], 'Two-step sign-in is on.');
    }

    public function twoFactorDisable(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();
        $user->forceFill(['two_factor_secret' => null, 'two_factor_method' => 'app', 'two_factor_confirmed_at' => null])->save();
        Audit::log('auth.2fa_disabled', $user, [], $user->tenant_id);

        return $this->ok(['user' => $this->profile($user)], 'Two-step sign-in is off.');
    }

    // ---- Customer portal: phone + OTP (FR-11.1) ------------------------

    public function portalCompany(string $slug): JsonResponse
    {
        $tenant = Tenant::where('slug', $slug)->first();
        if (! $tenant || ! $tenant->isUsable() || ! $tenant->portalEnabled()) {
            return response()->json(['message' => 'Customer portal is not available for this company.'], 404);
        }

        return $this->ok(['name' => $tenant->name, 'slug' => $tenant->slug, 'logo' => $tenant->logo_path ? true : false]);
    }

    public function otpRequest(Request $request, OtpService $otp): JsonResponse
    {
        $data = $request->validate([
            'company' => ['required', 'string', 'max:40'],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9]{10,15}$/'],
        ]);
        $tenant = $this->portalTenant($data['company']);

        // Only send when the phone belongs to a customer; always answer the same way.
        $exists = app(TenantContext::class)->runAs($tenant->id, fn () => Customer::where('phone', $data['phone'])->exists());
        if ($exists) {
            $otp->issue($tenant, $data['phone'], 'portal_login');
        }

        return $this->ok(null, 'If this number is registered with us, you will receive a verification code.');
    }

    public function otpVerify(Request $request, OtpService $otp): JsonResponse
    {
        $data = $request->validate([
            'company' => ['required', 'string', 'max:40'],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9]{10,15}$/'],
            'code' => ['required', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $tenant = $this->portalTenant($data['company']);

        if (! $otp->verify($tenant, $data['phone'], 'portal_login', $data['code'])) {
            throw ValidationException::withMessages(['code' => 'The code is invalid or has expired.']);
        }

        $user = app(TenantContext::class)->runAs($tenant->id, function () use ($tenant, $data) {
            $customer = Customer::where('phone', $data['phone'])->oldest('id')->firstOrFail();
            $user = User::where('tenant_id', $tenant->id)->where('role', Role::Customer->value)
                ->where('customer_id', $customer->id)->first();
            if (! $user) {
                $user = new User(['name' => $customer->name, 'phone' => $customer->phone, 'role' => Role::Customer, 'status' => 'active']);
                $user->tenant_id = $tenant->id;
                $user->customer_id = $customer->id;
                $user->save();
            }

            return $user;
        });

        if (! $user->isActive()) {
            throw ValidationException::withMessages(['phone' => 'This account is disabled.']);
        }
        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        if (! empty($data['device_name'])) {
            $token = $user->createToken($data['device_name'], ['*'], now()->addDays(7));

            return $this->ok(['token' => $token->plainTextToken, 'user' => $this->profile($user)]);
        }

        return $this->ok($this->authPayload($request, $user));
    }

    /**
     * Signs a freshly authenticated user in and builds the response body.
     *
     * A bearer token is always issued: the web app is commonly served from a different
     * domain than the API (e.g. a static host in front of this backend), and browsers
     * block third-party cookies, so a cookie session can't be relied on. The session is
     * still started when the request has one, which keeps same-origin deployments working.
     */
    private function authPayload(Request $request, User $user): array
    {
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate(); // prevents session fixation
        }

        $token = Sessions::issue($user, 'web', ['*'], now()->addDays(self::WEB_TOKEN_DAYS), 'web', $request);

        return ['token' => $token->plainTextToken, 'user' => $this->profile($user)];
    }

    /** FCM token registration for push (§9.4). */
    public function registerDevice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['nullable', Rule::in(['android', 'ios', 'web'])],
        ]);
        DeviceToken::where('token', $data['token'])->where('user_id', '!=', $request->user()->id)->delete();
        // The token's app decides which Firebase project's key sends to it (manager may use its own).
        $session = $request->user()->currentAccessToken();
        $app = $session instanceof PersonalAccessToken && in_array('app:manager', $session->abilities ?? [], true) ? 'manager' : 'technician';
        DeviceToken::updateOrCreate(
            ['user_id' => $request->user()->id, 'token' => $data['token']],
            ['platform' => $data['platform'] ?? 'android', 'app' => $app]
        );

        return $this->ok(null, 'Device registered.');
    }

    /** Sends a test push to the signed-in user's phones, so technicians can check notifications work. */
    public function testPush(Request $request, NotificationService $notifications): JsonResponse
    {
        $user = $request->user();
        $devices = $user->deviceTokens()->count();
        if ($devices === 0) {
            abort(422, 'This phone is not registered for notifications yet. Allow notifications for the app and sign in again.');
        }
        $notifications->notifyUser($user, 'test', 'Notifications are working', 'You will get a notification like this when a job is assigned to you.', ['test' => 1]);

        return $this->ok([
            'devices' => $devices,
            'driver' => config('services.messaging.push'),
        ], config('services.messaging.push') === 'fcm'
            ? 'Test notification sent. It should arrive in a few seconds.'
            : 'Push is not configured on the server yet (PUSH_DRIVER is not "fcm"). Ask your administrator.');
    }

    /** What a browser needs to turn on pop-up notifications. Null: not available on this server. */
    public function webPushKey(WebPushKeys $keys): JsonResponse
    {
        return $this->ok(['public_key' => $keys->get()['publicKey'] ?? null]);
    }

    /** Pop-up notifications on in this browser, until this sign-in ends. */
    public function registerBrowser(Request $request): JsonResponse
    {
        // Servon support signed in as someone must not collect that person's notifications.
        abort_if(Impersonation::id() !== null, 403, 'Not available while signed in as someone else.');
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail) {
                if (! is_string($value) || ! WebPushSubscription::isPushService($value)) {
                    $fail('This browser is not supported for notifications.');
                }
            }],
            // Fixed lengths: a 65-byte public key and a 16-byte secret, base64url.
            'keys.p256dh' => ['required', 'string', 'regex:/^B[A-Za-z0-9_-]{86}=?$/'],
            'keys.auth' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{22}={0,2}$/'],
        ]);
        $session = $request->user()->currentAccessToken();
        // One row per browser: whoever signed in last on it gets the pop-ups.
        WebPushSubscription::updateOrCreate(['endpoint_hash' => WebPushSubscription::hash($data['endpoint'])], [
            'user_id' => $request->user()->id,
            'access_token_id' => $session instanceof PersonalAccessToken ? $session->id : null,
            'endpoint' => $data['endpoint'],
            'p256dh' => $data['keys']['p256dh'],
            'auth' => $data['keys']['auth'],
        ]);

        return $this->ok(null, 'Pop-up notifications are on in this browser.');
    }

    public function unregisterBrowser(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);
        $request->user()->webPushSubscriptions()->where('endpoint_hash', WebPushSubscription::hash($data['endpoint']))->delete();

        return $this->ok(null, 'Pop-up notifications are off in this browser.');
    }

    public function testBrowserPush(Request $request, NotificationService $notifications): JsonResponse
    {
        $browsers = $notifications->pushToBrowsers($request->user(), 'test', 'Notifications are working', 'You will get a pop-up like this when something needs you.', ['test' => 1]);
        abort_if($browsers === 0, 422, 'Turn on pop-up notifications in this browser first.');

        return $this->ok(['browsers' => $browsers], 'Test sent. It should pop up in a few seconds.');
    }

    private function attempt(string $email, string $password): User
    {
        $user = User::where('email', $email)->first();

        // Same hashing work whether or not the account exists (limits enumeration via timing).
        static $dummyHash;
        $dummyHash ??= Hash::make(Str::random(32));
        if ($user && $user->password) {
            $valid = Hash::check($password, $user->password);
        } else {
            Hash::check($password, $dummyHash);
            $valid = false;
        }

        if (! $user || ! $valid) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }
        if (! $user->isActive()) {
            throw ValidationException::withMessages(['email' => $user->status === 'invited'
                ? 'Please set your password using the invitation link first.'
                : 'Your account has been deactivated. Contact your administrator.']);
        }
        if ($user->isCustomer()) {
            throw ValidationException::withMessages(['email' => 'Customers sign in with their phone number on the customer portal.']);
        }
        if ($user->tenant_id && ! $user->tenant?->isUsable()) {
            throw ValidationException::withMessages(['email' => $user->tenant?->status === 'trial'
                ? 'Your free trial has ended. Please contact us to activate your subscription.'
                : 'This company account is suspended. Please contact support.']);
        }

        return $user;
    }

    private function portalTenant(string $slug): Tenant
    {
        $tenant = Tenant::where('slug', $slug)->first();
        if (! $tenant || ! $tenant->isUsable() || ! $tenant->portalEnabled()) {
            throw ValidationException::withMessages(['company' => 'Customer portal is not available for this company.']);
        }

        return $tenant;
    }

    public static function profileFor(User $user): array
    {
        $tenant = $user->tenant;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role->value,
            'role_label' => $user->role->label(),
            'branch_id' => $user->branch_id,
            'customer_id' => $user->customer_id,
            'punch_status' => $user->punch_status,
            'punched_at' => $user->punched_at,
            'two_factor_enabled' => $user->hasTwoFactor(),
            'two_factor_method' => $user->hasTwoFactor() ? $user->two_factor_method : null,
            'two_factor_allowed' => $user->twoFactorAllowed(),
            'must_change_password' => $user->mustChangePassword(),
            'abilities' => $user->abilities(),
            'impersonating' => Impersonation::id() !== null,
            'tenant' => $tenant ? [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'status' => $tenant->status,
                'timezone' => $tenant->timezone,
                'currency' => $tenant->currency,
                'trial_ends_at' => $tenant->trial_ends_at,
                'online_payments' => $tenant->onlinePaymentsEnabled(),
                'portal_enabled' => $tenant->portalEnabled(),
                'tutorial_mode' => (bool) $tenant->setting('tutorial_mode'),
                'idle_timeout_minutes' => (int) $tenant->setting('idle_timeout_minutes', 15),
                'require_signature' => (bool) $tenant->setting('jobs.require_signature', false),
                'require_voice_on_pending' => (bool) $tenant->setting('jobs.require_voice_on_pending', false),
                'manager_app' => $tenant->feature('manager_app'),
            ] : null,
        ];
    }

    private function profile(User $user): array
    {
        return self::profileFor($user);
    }
}
