<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** Guards added after the UAT incident of 2026-12-01 (missing notification_logs → failed saves → duplicates). */
class ServerGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_db_check_passes_on_a_complete_database(): void
    {
        $this->artisan('app:db-check')->expectsOutputToContain('Database OK')->assertSuccessful();
    }

    public function test_db_check_names_a_missing_table(): void
    {
        Schema::rename('notification_logs', 'notification_logs_gone');
        try {
            $this->artisan('app:db-check')->expectsOutputToContain('Missing table: notification_logs')->assertFailed();
        } finally {
            Schema::rename('notification_logs_gone', 'notification_logs');
        }
    }

    public function test_server_error_is_emailed_once_per_quiet_period(): void
    {
        config(['app.error_alert_email' => 'alerts@example.test']);
        $same = fn () => new RuntimeException('notification_logs is missing');

        report($same());
        report($same());
        report(new RuntimeException('another place'));

        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('Server error: RuntimeException', $sent->first()->getOriginalMessage()->getSubject());
    }

    public function test_no_alert_without_an_address(): void
    {
        config(['app.error_alert_email' => null]);
        report(new RuntimeException('boom'));

        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());
    }
}
