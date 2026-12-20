<?php

namespace App\Services\Messaging;

use App\Models\DeviceToken;
use App\Models\NotificationLog;
use App\Models\WebPushSubscription;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Sends messages recorded in notification_logs. They go out right after the response (or the
 * command / queued job) that caused them, so they don't wait for the queue worker: on shared hosting
 * it is started by cron, which may run only every 15 minutes. The queued SendNotification stays as the
 * safety net and the retry.
 *
 * notification_logs.status: "queued" = still to be sent (or retried), "sent" and "failed" are final.
 */
class NotificationDelivery
{
    /** @var int[] */
    private array $pending = [];

    public function __construct(private MessagingManager $messaging) {}

    public function sendAfterResponse(int $logId): void
    {
        $this->pending[] = $logId;
        defer(fn () => $this->flush(), 'send-notifications', always: true);
    }

    private function flush(): void
    {
        [$ids, $this->pending] = [$this->pending, []];
        // Where PHP can't close the connection first, the person is still waiting: send what fits and leave the rest to the queue.
        $released = app()->runningInConsole() || function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
        $until = microtime(true) + ($released ? 25 : 2);
        foreach ($ids as $id) {
            if (microtime(true) > $until) {
                return;
            }
            try {
                $this->deliver($id);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Sends one message. False: not settled, try again later. */
    public function deliver(int $logId): bool
    {
        // The queue worker and the request that created the message must not both send it.
        $lock = Cache::lock("notification-delivery:{$logId}", 60);
        if (! $lock->get()) {
            return false;
        }
        try {
            $log = NotificationLog::find($logId);

            return ! $log || $log->status !== 'queued' || $this->send($log);
        } finally {
            $lock->release();
        }
    }

    private function send(NotificationLog $log): bool
    {
        $device = null;
        $channel = $log->channel;
        if ($channel === 'push') {
            $web = str_starts_with((string) $log->recipient, WebPushSubscription::RECIPIENT_PREFIX);
            $channel = $web ? 'web_push' : 'push';
            $device = $web
                ? WebPushSubscription::where('user_id', $log->user_id)->find((int) substr($log->recipient, strlen(WebPushSubscription::RECIPIENT_PREFIX)))
                : DeviceToken::where('user_id', $log->user_id)->where('token', $log->recipient)->first();
            // Signed out since: the next person on that phone or computer must not see it.
            if (! $device) {
                return $this->fail($log, 'Signed out of this device');
            }
        }

        try {
            $result = $this->messaging->channel($channel)->send((string) $log->recipient, $log->message, [
                'title' => $log->title,
                'type' => $log->type,
                'data' => $log->data ?? [],
                'tenant_id' => $log->tenant_id, // email: send from the company's own mail account
                // Which phone app the push token belongs to (each may use its own Firebase project).
                'app' => $device instanceof DeviceToken ? $device->app : null,
            ]);
        } catch (Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }

        if ($result['ok']) {
            $log->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);

            return true;
        }
        $error = (string) $result['error'];
        // Drop dead phones and browsers instead of retrying for ever.
        if ($device && (($result['invalid_token'] ?? false) || str_contains($error, 'not found'))) {
            $device->delete();

            return $this->fail($log, $error);
        }
        if ($result['permanent'] ?? false) {
            return $this->fail($log, $error);
        }
        $log->update(['error' => mb_substr($error, 0, 500)]);

        return false;
    }

    private function fail(NotificationLog $log, string $error): bool
    {
        return $log->update(['status' => 'failed', 'error' => mb_substr($error, 0, 500)]);
    }
}
