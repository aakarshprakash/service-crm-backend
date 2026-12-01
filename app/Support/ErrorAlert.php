<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails the admin when the server hits an error, so a broken save is noticed the same day instead
 * of when users report duplicates. Set ERROR_ALERT_EMAIL (and the platform MAIL_* account) to turn it
 * on. The same error is mailed at most once per QUIET_MINUTES.
 */
class ErrorAlert
{
    private const QUIET_MINUTES = 15;

    public static function send(Throwable $e): void
    {
        $to = config('app.error_alert_email');
        if (! $to) {
            return;
        }
        try {
            if (! Cache::add('error-alert:'.md5($e::class.'|'.$e->getFile().':'.$e->getLine()), true, now()->addMinutes(self::QUIET_MINUTES))) {
                return;
            }
            $where = app()->runningInConsole() ? 'console' : request()->method().' /'.request()->path();
            $body = implode("\n", [
                'Error: '.$e::class,
                'Message: '.mb_substr($e->getMessage(), 0, 1000),
                'At: '.$e->getFile().':'.$e->getLine(),
                'Request: '.$where,
                'User: '.(auth()->id() ?? '-'),
                'Server: '.config('app.url'),
                'Time: '.now()->toDateTimeString(),
                '',
                'The same error is not mailed again for '.self::QUIET_MINUTES.' minutes. Details are in storage/logs/laravel.log.',
            ]);
            Mail::raw($body, fn ($m) => $m->to($to)->subject('['.config('app.name').'] Server error: '.class_basename($e)));
        } catch (Throwable $mailError) {
            // Logged, not reported: reporting would call this again.
            Log::warning('Error alert email not sent: '.$mailError->getMessage());
        }
    }
}
