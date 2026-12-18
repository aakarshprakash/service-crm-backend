<?php

namespace App\Notifications;

use App\Models\Tenant;
use App\Services\TenantMailer;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The second step of signing in, by email. Sent straight away, not queued: the person is waiting for it. */
class SignInCode extends Notification
{
    /** @param  bool  $platform  Send from the platform's mail account, when the company's own one failed. */
    public function __construct(public string $code, private int $minutes, private bool $platform = false) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $tenant = $notifiable->tenant_id ? Tenant::find($notifiable->tenant_id) : null;
        $mailer = app(TenantMailer::class);
        $own = $tenant && ! $this->platform ? $mailer->mailerFor($tenant) : null;
        $from = $own ? $mailer->sender($tenant) : null;

        return (new MailMessage)
            ->mailer($own)
            ->when($from, fn (MailMessage $m) => $m->from($from['from_address'], $from['from_name']))
            ->subject("{$this->code} is your sign-in code")
            ->greeting("Hello {$notifiable->name},")
            ->line('Use this code to finish signing in:')
            ->line("**{$this->code}**")
            ->line("It works for {$this->minutes} minutes. Do not share it with anyone.")
            ->line('If you were not signing in, someone else may know your password. Change it now.');
    }
}
