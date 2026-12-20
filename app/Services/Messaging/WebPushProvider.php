<?php

namespace App\Services\Messaging;

use App\Models\WebPushSubscription;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/** Pop-up notifications in Chrome, Edge, Firefox and Safari. $to is a WebPushSubscription recipient ("web:12"). */
class WebPushProvider implements MessagingProviderInterface
{
    public function __construct(private WebPushKeys $keys, private ?Client $http = null) {}

    public function send(string $to, string $message, array $meta = []): array
    {
        $browser = WebPushSubscription::find((int) substr($to, strlen(WebPushSubscription::RECIPIENT_PREFIX)));
        $keys = $this->keys->get();
        if (! $browser || ! $keys) {
            return ['ok' => false, 'permanent' => true, 'error' => $browser ? 'Browser notification keys are missing' : 'Browser is no longer registered'];
        }

        $factory = new HttpFactory;
        $push = new WebPush(
            ['VAPID' => ['subject' => config('app.frontend_url')] + $keys],
            ['TTL' => 86400, 'urgency' => 'high'],
            $this->http ?? new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false, 'http_errors' => false]),
            $factory,
            $factory,
        );
        $report = $push->sendOneNotification(
            new Subscription($browser->endpoint, $browser->p256dh, $browser->auth, 'aes128gcm'),
            // Encrypted for that browser only; push services accept about 3 KB.
            json_encode([
                'title' => $meta['title'] ?? config('app.name'),
                'body' => mb_strimwidth($message, 0, 400, '…'),
                'type' => $meta['type'] ?? null,
                'data' => (object) ($meta['data'] ?? []),
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        );

        if ($report->isSuccess()) {
            return ['ok' => true, 'error' => null];
        }
        $status = $report->getResponse()?->getStatusCode();

        return [
            'ok' => false,
            'error' => trim("Browser push {$status} ".$report->getReason()),
            // 404 / 410: the person blocked notifications or cleared the browser.
            'invalid_token' => in_array($status, [404, 410], true),
            'permanent' => in_array($status, [400, 401, 403, 404, 410, 413], true),
        ];
    }
}
