<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\DocumentNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One-time data correction. Jobs used to be numbered by the brand's complaint number when one was typed,
 * so they had no company job number (e.g. AJ26120251). This moves that number to the External CRM call ID
 * and gives each such job a company number dated by its booking month. Jobs whose number already starts
 * with the company's job prefix are left alone. Without --run nothing is saved (the preview is rolled back).
 *
 *   php artisan app:split-external-call-ids          (preview)
 *   php artisan app:split-external-call-ids --run    (do it – take a database backup first)
 */
class SplitExternalCallIds extends Command
{
    protected $signature = 'app:split-external-call-ids {--run : Save the changes (otherwise preview only)}';

    protected $description = 'Move brand complaint numbers used as job numbers to the External CRM call ID and give those jobs a company job number';

    public function handle(): int
    {
        $run = (bool) $this->option('run');
        $total = 0;

        foreach (Tenant::all() as $tenant) {
            $prefix = (string) $tenant->setting('job_prefix');
            if ($prefix === '') {
                $this->warn("{$tenant->name}: no job prefix in Settings, so own numbers can't be told apart. Skipped.");

                continue;
            }

            DB::beginTransaction();
            try {
                $rows = $this->renumber($tenant, $prefix);
                $run ? DB::commit() : DB::rollBack();
            } catch (\Throwable $e) {
                DB::rollBack();
                $this->error("{$tenant->name}: nothing changed – {$e->getMessage()}");

                return self::FAILURE;
            }

            $this->info("{$tenant->name}: ".count($rows)." job(s) booked under a brand number (job prefix {$prefix}).");
            if ($rows) {
                $this->table(['Job', 'Booked', 'External CRM call ID (was the job no.)', 'New job no.'], $rows);
            }
            $total += count($rows);
        }

        $this->line($run ? "Done: {$total} job(s) renumbered." : "Preview only, nothing saved. Run again with --run to save ({$total} job(s)).");

        return self::SUCCESS;
    }

    /** @return list<array{int, string, string, string}> */
    private function renumber(Tenant $tenant, string $prefix): array
    {
        $jobs = DB::table('service_jobs')->where('tenant_id', $tenant->id)
            ->where('crm_call_id', 'not like', addcslashes($prefix, '%_\\').'%')
            ->whereNull('external_call_id')
            ->orderBy('id')->lockForUpdate()->get(['id', 'crm_call_id', 'created_at']);

        $rows = [];
        foreach ($jobs as $job) {
            $booked = Carbon::parse($job->created_at);
            $number = DocumentNumber::next($tenant, 'job', $booked);
            // Query builder, not the model: updated_at stays as it was.
            DB::table('service_jobs')->where('id', $job->id)->update(['external_call_id' => $job->crm_call_id, 'crm_call_id' => $number]);
            $rows[] = [$job->id, $booked->copy()->timezone($tenant->timezone ?? config('app.timezone'))->format('d M Y'), $job->crm_call_id, $number];
        }

        return $rows;
    }
}
