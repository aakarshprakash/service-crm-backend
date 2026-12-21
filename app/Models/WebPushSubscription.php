<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A browser that shows pop-up notifications for a signed-in person (standard Web Push, no Firebase). */
class WebPushSubscription extends Model
{
    /** notification_logs.recipient for a browser is this prefix and the subscription's id. */
    public const RECIPIENT_PREFIX = 'web:';

    protected $fillable = ['user_id', 'access_token_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth'];

    protected $hidden = ['endpoint', 'endpoint_hash', 'p256dh', 'auth'];

    /** Push services of Chrome / Edge / Firefox / Safari. The server posts to these addresses, so nothing else is accepted. */
    private const HOSTS = ['fcm.googleapis.com', 'jmt17.google.com', '.push.services.mozilla.com', '.notify.windows.com', '.push.apple.com'];

    public static function hash(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    public static function isPushService(string $endpoint): bool
    {
        $url = parse_url($endpoint);
        if (! is_array($url) || ($url['scheme'] ?? '') !== 'https' || isset($url['port']) || isset($url['user'])) {
            return false;
        }
        $host = strtolower($url['host'] ?? '');

        return collect(self::HOSTS)->contains(fn (string $h) => $h[0] === '.' ? str_ends_with($host, $h) : $host === $h);
    }

    public function recipient(): string
    {
        return self::RECIPIENT_PREFIX.$this->id;
    }
}
