<?php

namespace App\Services\Messaging;

/**
 * Picks the configured provider per channel (config/services.php → messaging).
 * Swapping providers per region needs only configuration, not code changes.
 */
class MessagingManager
{
    private array $resolved = [];

    public function channel(string $channel): MessagingProviderInterface
    {
        return $this->resolved[$channel] ??= $this->make($channel);
    }

    private function make(string $channel): MessagingProviderInterface
    {
        // Email always goes through SMTP (the company's own account or the platform's).
        if ($channel === 'email') {
            return new EmailProvider;
        }
        $driver = config("services.messaging.$channel", 'log');

        return match ("$channel:$driver") {
            'sms:msg91' => new Msg91SmsProvider(config('services.msg91')),
            'sms:twilio' => new TwilioSmsProvider(config('services.twilio')),
            'whatsapp:twilio' => new TwilioSmsProvider(config('services.twilio'), whatsapp: true),
            'whatsapp:meta' => new WhatsAppCloudProvider(config('services.whatsapp')),
            'push:fcm' => new FcmProvider(config('services.fcm')),
            'web_push:webpush' => app(WebPushProvider::class),
            default => new LogProvider($channel),
        };
    }
}
