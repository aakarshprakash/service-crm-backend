<?php

namespace App\Services\Messaging;

use Illuminate\Support\Facades\Cache;
use Minishlink\WebPush\VAPID;
use Throwable;

/**
 * The server's own key pair for browser notifications (VAPID). Taken from the environment when set;
 * otherwise made once, on first use, and kept in storage/app/private. No Firebase console setup.
 */
class WebPushKeys
{
    /** @return array{publicKey: string, privateKey: string}|null */
    public function get(): ?array
    {
        $config = config('services.webpush');
        if ($config['public_key'] && $config['private_key']) {
            return ['publicKey' => $config['public_key'], 'privateKey' => $config['private_key']];
        }

        return $this->read($config['key_file']) ?? Cache::lock('webpush-keys', 20)->block(10, fn () => $this->read($config['key_file']) ?? $this->create($config['key_file']));
    }

    private function read(string $path): ?array
    {
        $keys = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($keys) && ! empty($keys['publicKey']) && ! empty($keys['privateKey']) ? $keys : null;
    }

    private function create(string $path): ?array
    {
        // A file that is there but can't be used is left for a person to look at: new keys would cut off every browser.
        if (file_exists($path)) {
            report(new \RuntimeException("Browser notification keys in {$path} cannot be read."));

            return null;
        }
        try {
            $keys = VAPID::createVapidKeys();
            if (file_put_contents($path, json_encode($keys), LOCK_EX) === false) {
                return null;
            }
            @chmod($path, 0600);

            return $keys;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
