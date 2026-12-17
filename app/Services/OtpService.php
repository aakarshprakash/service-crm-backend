<?php

namespace App\Services;

use App\Models\OtpCode;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SignInCode;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * One-time codes: by phone (customer portal login) and by email (staff two-step sign-in). Codes are hashed,
 * expire after 5 minutes and allow at most 5 attempts.
 */
class OtpService
{
    public const TTL_MINUTES = 5;

    private const MAX_ATTEMPTS = 5;

    public function __construct(private NotificationService $notifications) {}

    public function issue(?Tenant $tenant, string $phone, string $purpose): void
    {
        $this->notifications->sendOtp($tenant, $phone, $this->create($tenant, $phone, $purpose));
    }

    /** A sign-in code by email for a staff member. The mail goes out now, so a mail problem is reported to the person. */
    public function issueByEmail(User $user, string $purpose): void
    {
        $code = $this->create($user->tenant, self::userKey($user), $purpose);
        // The company's own mail account may be broken, and the admin who can repair it must still get in:
        // try the platform's account before giving up.
        foreach ([false, true] as $platform) {
            try {
                $user->notifyNow(new SignInCode($code, self::TTL_MINUTES, $platform));

                return;
            } catch (Throwable $e) {
                report($e);
            }
        }
        throw ValidationException::withMessages(['code' => 'The code could not be emailed. Try again in a minute, or ask your administrator to check the email settings.']);
    }

    public function verifyForUser(User $user, string $purpose, string $code): bool
    {
        return $this->verify($user->tenant, self::userKey($user), $purpose, $code);
    }

    /** Emailed codes belong to the account, so they use its id where a phone number would go. */
    private static function userKey(User $user): string
    {
        return 'user:'.$user->id;
    }

    private function create(?Tenant $tenant, string $phone, string $purpose): string
    {
        OtpCode::where(['tenant_id' => $tenant?->id, 'phone' => $phone, 'purpose' => $purpose])
            ->whereNull('consumed_at')->update(['consumed_at' => now()]);

        $code = app()->environment('local', 'testing') && config('app.fixed_otp')
            ? (string) config('app.fixed_otp')
            : (string) random_int(100000, 999999);

        OtpCode::create([
            'tenant_id' => $tenant?->id,
            'phone' => $phone,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        return $code;
    }

    public function verify(?Tenant $tenant, string $phone, string $purpose, string $code): bool
    {
        $otp = OtpCode::where(['tenant_id' => $tenant?->id, 'phone' => $phone, 'purpose' => $purpose])
            ->whereNull('consumed_at')->latest('id')->first();

        if (! $otp || $otp->expires_at->isPast() || $otp->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }
        if (! Hash::check($code, $otp->code_hash)) {
            $otp->increment('attempts');

            return false;
        }
        $otp->update(['consumed_at' => now()]);

        return true;
    }
}
