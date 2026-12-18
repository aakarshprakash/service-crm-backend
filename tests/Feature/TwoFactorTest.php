<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\SignInCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Two-step sign-in: an emailed code or an authenticator app, and the company's switch for it. */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant, 'admin' => $this->admin] = $this->makeTenant();
        $this->admin = $this->admin->fresh();
        Notification::fake();
    }

    private function lastCode(User $user): string
    {
        return Notification::sent($user, SignInCode::class)->last()->code;
    }

    private function login(User $user, ?string $code = null)
    {
        return $this->withHeaders($this->spa)->postJson('/api/v1/auth/login', array_filter(['email' => $user->email, 'password' => self::PASSWORD, 'code' => $code]));
    }

    private function emailOn(User $user): void
    {
        $user->forceFill(['two_factor_method' => 'email', 'two_factor_confirmed_at' => now()])->save();
    }

    public function test_email_codes_are_set_up_by_proving_the_mailbox(): void
    {
        $this->actingAsUser($this->admin);
        $this->postJson('/api/v1/auth/two-factor', ['method' => 'email'])->assertOk()->assertJsonPath('data.sent_to', $this->admin->email);
        $this->postJson('/api/v1/auth/two-factor/confirm', ['method' => 'email', 'code' => '000000'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertFalse($this->admin->fresh()->hasTwoFactor());

        $this->postJson('/api/v1/auth/two-factor/confirm', ['method' => 'email', 'code' => $this->lastCode($this->admin)])
            ->assertOk()->assertJsonPath('data.user.two_factor_method', 'email');
        $this->assertTrue($this->admin->fresh()->needsTwoFactor());
    }

    public function test_signing_in_with_an_emailed_code(): void
    {
        $this->emailOn($this->admin);

        $this->login($this->admin)->assertOk()->assertJsonPath('data.two_factor', true)->assertJsonPath('data.method', 'email')->assertJsonMissingPath('data.token');
        $first = $this->lastCode($this->admin);
        $this->login($this->admin, $first === '111111' ? '222222' : '111111')->assertStatus(422)->assertJsonValidationErrors('code');

        // A new code replaces the first one, and each works once.
        $this->login($this->admin)->assertOk();
        $code = $this->lastCode($this->admin);
        $this->login($this->admin, $code)->assertOk()->assertJsonStructure(['data' => ['token', 'user']]);
        $this->travel(2)->minutes();
        $this->login($this->admin, $code)->assertStatus(422);
    }

    public function test_an_old_code_no_longer_works(): void
    {
        $this->emailOn($this->admin);
        $this->login($this->admin)->assertOk();
        $this->travel(6)->minutes();
        $this->login($this->admin, $this->lastCode($this->admin))->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_the_company_can_switch_it_off(): void
    {
        $this->emailOn($this->admin);
        $this->actingAsUser($this->admin);
        $this->putJson('/api/v1/settings/preferences', ['security' => ['two_factor' => false]])->assertOk()->assertJsonPath('data.security.two_factor', false);
        $this->actingAsUser($this->admin->fresh());
        $this->postJson('/api/v1/auth/two-factor', ['method' => 'app'])->assertStatus(422);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.user.two_factor_allowed', false);

        $this->login($this->admin)->assertOk()->assertJsonStructure(['data' => ['token']]);
        Notification::assertNothingSent();
    }

    public function test_the_phone_app_asks_for_the_code_and_older_builds_are_told_to_update(): void
    {
        $tech = $this->makeUser($this->tenant, Role::Technician)->fresh();
        $secret = app(Google2FA::class)->generateSecretKey(32);
        $tech->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $body = ['login' => $tech->email, 'password' => self::PASSWORD, 'device_name' => 'Phone'];

        $this->postJson('/api/v1/auth/token', $body)->assertStatus(422)->assertJsonValidationErrors('login');
        $this->postJson('/api/v1/auth/token', $body + ['two_factor' => true])->assertOk()->assertJsonPath('data.method', 'app')->assertJsonMissingPath('data.token');
        $this->postJson('/api/v1/auth/token', $body + ['two_factor' => true, 'code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertOk()->assertJsonStructure(['data' => ['token', 'user']]);
    }

    public function test_an_admin_can_switch_it_off_for_someone_who_lost_their_phone(): void
    {
        $accountant = $this->makeUser($this->tenant, Role::Accountant)->fresh();
        $this->emailOn($accountant);

        $this->actingAsUser($accountant);
        $this->deleteJson("/api/v1/users/{$accountant->id}/two-factor")->assertForbidden();

        $this->actingAsUser($this->admin);
        $this->deleteJson("/api/v1/users/{$accountant->id}/two-factor")->assertOk();
        $this->assertFalse($accountant->fresh()->hasTwoFactor());
        $this->deleteJson("/api/v1/users/{$accountant->id}/two-factor")->assertStatus(422);

        ['admin' => $other] = $this->makeTenant('other');
        $this->emailOn($other->fresh());
        $this->deleteJson("/api/v1/users/{$other->id}/two-factor")->assertNotFound();
        $this->emailOn($this->admin);
        $this->deleteJson("/api/v1/users/{$this->admin->id}/two-factor")->assertStatus(422);
    }
}
