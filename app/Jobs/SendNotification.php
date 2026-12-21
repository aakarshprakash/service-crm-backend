<?php

namespace App\Jobs;

use App\Models\NotificationLog;
use App\Services\Messaging\NotificationDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Safety net and retry for a message that was not sent right away (see NotificationDelivery). */
class SendNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public int $logId)
    {
        $this->onQueue('notifications');
    }

    public function handle(NotificationDelivery $delivery): void
    {
        if ($delivery->deliver($this->logId)) {
            return;
        }
        if ($this->attempts() < $this->tries) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 120);

            return;
        }
        NotificationLog::whereKey($this->logId)->where('status', 'queued')->update(['status' => 'failed']);
    }
}
