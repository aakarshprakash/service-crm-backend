<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Jobs\SendNotification;
use App\Models\DeviceToken;
use App\Models\NotificationLog;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\Messaging\MessagingManager;
use App\Services\Messaging\MessagingProviderInterface;
use App\Services\Messaging\NotificationDelivery;
use App\Services\Messaging\WebPushKeys;
use App\Services\Messaging\WebPushProvider;
use App\Services\NotificationService;
use App\Support\Impersonation;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WebPushTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc:123';

    /** Example keys from RFC 8291 (appendix A) and a throwaway VAPID pair, so no OpenSSL setup is needed. */
    private const BROWSER = ['p256dh' => 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 'auth' => 'BTBZMqHH6r4Tts7J_aSIgg'];

    private const VAPID = ['public_key' => 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8', 'private_key' => 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'];

    private function auth(User $user, string $name = 'web'): array
    {
        $this->forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken($name)->plainTextToken];
    }

    private function register(array $auth, string $endpoint = self::ENDPOINT)
    {
        return $this->postJson('/api/v1/auth/web-push', ['endpoint' => $endpoint, 'keys' => self::BROWSER], $auth);
    }

    /** A push provider that records what it is asked to send and answers with $result. */
    private function fakeChannel(string $channel, array $result = ['ok' => true, 'error' => null]): object
    {
        $fake = new class($result) implements MessagingProviderInterface
        {
            public array $sent = [];

            public function __construct(public array $result) {}

            public function send(string $to, string $message, array $meta = []): array
            {
                $this->sent[] = compact('to', 'message', 'meta');

                return $this->result;
            }
        };
        $manager = app(MessagingManager::class);
        (fn () => $this->resolved[$channel] = $fake)->call($manager);

        return $fake;
    }

    public function test_a_browser_gets_a_pop_up_until_the_person_signs_out(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $user = $this->makeUser($tenant, Role::Coordinator);
        $auth = $this->auth($user);
        $push = $this->fakeChannel('web_push');

        $this->postJson('/api/v1/auth/web-push/test', [], $auth)->assertStatus(422);
        $this->register($auth)->assertOk();
        $this->register($auth)->assertOk(); // every page load repeats it
        $this->assertSame(1, WebPushSubscription::count());

        app(NotificationService::class)->notifyUser($user, 'job_status', 'Job completed', 'SC-1', ['job_id' => 5]);
        $this->assertCount(1, $push->sent);
        $bell = NotificationLog::where('user_id', $user->id)->where('channel', 'in_app')->sole();
        $this->assertSame(['job_id' => 5, 'notification_id' => $bell->id], $push->sent[0]['meta']['data']);
        $this->assertSame('sent', NotificationLog::where('channel', 'push')->sole()->status);

        $this->postJson('/api/v1/auth/logout', [], $auth)->assertOk();
        $this->assertSame(0, WebPushSubscription::count());
    }

    public function test_signing_out_another_device_stops_its_pop_ups_and_a_shared_browser_follows_the_last_sign_in(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $first = $this->makeUser($tenant, Role::Coordinator);
        $second = $this->makeUser($tenant, Role::Accountant);
        $this->register($this->auth($first))->assertOk();
        $this->register($this->auth($second))->assertOk();
        $this->assertSame($second->id, WebPushSubscription::sole()->user_id);

        // Someone else can't turn it off, and the person's own remote sign-out does.
        $this->deleteJson('/api/v1/auth/web-push', ['endpoint' => self::ENDPOINT], $this->auth($first))->assertOk();
        $this->assertSame(1, WebPushSubscription::count());
        $this->postJson('/api/v1/auth/sessions/sign-out-others', [], $this->auth($second))->assertOk();
        $this->assertSame(0, WebPushSubscription::count());
    }

    public function test_only_real_push_services_are_accepted_and_never_while_impersonating(): void
    {
        ['tenant' => $tenant] = $this->makeTenant();
        $user = $this->makeUser($tenant, Role::Admin);
        $auth = $this->auth($user);
        foreach (['http://fcm.googleapis.com/x', 'https://127.0.0.1/x', 'https://evil.test/fcm.googleapis.com', 'https://fcm.googleapis.com.evil.test/x', 'https://fcm.googleapis.com:8080/x', 'https://notify.windows.com@evil.test/x'] as $bad) {
            $this->assertFalse(WebPushSubscription::isPushService($bad), $bad);
        }
        $this->register($auth, 'https://127.0.0.1/x')->assertStatus(422);
        foreach (['https://wns2-sg2p.notify.windows.com/w/?token=BQ', 'https://updates.push.services.mozilla.com/wpush/v2/g', 'https://web.push.apple.com/Q'] as $good) {
            $this->assertTrue(WebPushSubscription::isPushService($good), $good);
        }
        $this->register($this->auth($user, Impersonation::tokenName(1)))->assertForbidden();
        $this->assertSame(0, WebPushSubscription::count());
    }

    public function test_the_message_is_encrypted_signed_and_a_gone_browser_is_dropped(): void
    {
        config(['services.webpush' => self::VAPID + ['key_file' => '/missing']]);
        ['tenant' => $tenant] = $this->makeTenant();
        $user = $this->makeUser($tenant, Role::Coordinator);
        $auth = $this->auth($user);
        $this->getJson('/api/v1/auth/web-push', $auth)->assertOk()->assertJsonPath('data.public_key', self::VAPID['public_key']);
        $this->register($auth)->assertOk();

        $requests = [];
        $stack = HandlerStack::create(new MockHandler([new Response(201), new Response(410)]));
        $stack->push(Middleware::history($requests));
        $provider = new WebPushProvider(app(WebPushKeys::class), new Client(['handler' => $stack, 'http_errors' => false]));
        (fn () => $this->resolved['web_push'] = $provider)->call(app(MessagingManager::class));

        $notify = fn () => app(NotificationService::class)->notifyUser($user, 'job_status', 'Job completed', 'SC-1 · Secret Customer');
        $notify();
        $sent = $requests[0]['request'];
        $this->assertSame(self::ENDPOINT, (string) $sent->getUri());
        $this->assertStringStartsWith('vapid t=', $sent->getHeaderLine('Authorization'));
        $this->assertSame('aes128gcm', $sent->getHeaderLine('Content-Encoding'));
        $this->assertStringNotContainsString('Secret Customer', (string) $sent->getBody());

        $notify();
        $this->assertSame(0, WebPushSubscription::count());
        $this->assertSame(['sent', 'failed'], NotificationLog::where('channel', 'push')->orderBy('id')->pluck('status')->all());
    }

    public function test_push_goes_out_with_the_request_without_a_queue_worker_and_only_once(): void
    {
        Queue::fake();
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $auth = $this->auth($tech);
        $push = $this->fakeChannel('push');
        $this->postJson('/api/v1/auth/device', ['token' => 'phone-1'], $auth)->assertOk();

        $this->postJson('/api/v1/auth/device/test', [], $auth)->assertOk();
        $this->assertCount(1, $push->sent);
        $log = NotificationLog::where('channel', 'push')->sole();
        $this->assertSame('sent', $log->status);

        // The safety net finds it done.
        Queue::assertPushed(SendNotification::class, fn (SendNotification $job) => $job->logId === $log->id && $job->delay === 30);
        (new SendNotification($log->id))->handle(app(NotificationDelivery::class));
        $this->assertCount(1, $push->sent);
    }

    public function test_a_passing_failure_is_retried_and_a_signed_out_phone_gets_nothing(): void
    {
        Queue::fake();
        ['tenant' => $tenant] = $this->makeTenant();
        $tech = $this->makeUser($tenant, Role::Technician);
        $push = $this->fakeChannel('push', ['ok' => false, 'error' => 'timed out']);
        DeviceToken::create(['user_id' => $tech->id, 'token' => 'phone-1', 'platform' => 'android', 'app' => 'technician']);
        app(NotificationService::class)->notifyUser($tech, 'test', 'Hi', 'Hi');
        $log = NotificationLog::where('channel', 'push')->sole();
        $delivery = app(NotificationDelivery::class);

        $this->assertFalse($delivery->deliver($log->id));
        $this->assertSame(['queued', 'timed out'], [$log->refresh()->status, $log->error]);

        // A wrong Firebase key is final, and the phone stays registered for when the key is fixed.
        $push->result = ['ok' => false, 'permanent' => true, 'error' => 'SenderId mismatch'];
        $this->assertTrue($delivery->deliver($log->id));
        $this->assertSame('failed', $log->refresh()->status);
        $this->assertSame(1, DeviceToken::count());

        $log->update(['status' => 'queued']);
        DeviceToken::query()->delete();
        $this->assertTrue($delivery->deliver($log->id));
        $this->assertCount(2, $push->sent);
        $this->assertSame('failed', $log->refresh()->status);
    }
}
