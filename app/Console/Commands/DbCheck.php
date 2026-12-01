<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Does the database match the code? `migrate` only reads the migrations table, so a table that was
 * dropped or skipped in an import (UAT lost notification_logs this way) goes unnoticed until saves
 * fail. Run after every deploy or database copy:
 *
 *   php artisan app:db-check
 */
class DbCheck extends Command
{
    protected $signature = 'app:db-check';

    protected $description = 'Check that every table the migrations create, and every column the models save, exists';

    public function handle(): int
    {
        $tables = $this->expectedTables();
        $missingTables = array_values(array_filter($tables, fn (string $t) => ! Schema::hasTable($t)));
        $missingColumns = $this->missingModelColumns($missingTables);

        foreach ($missingTables as $t) {
            $this->error("Missing table: {$t}");
        }
        foreach ($missingColumns as $table => $columns) {
            $this->error("Missing columns in {$table}: ".implode(', ', $columns));
        }
        if ($missingTables || $missingColumns) {
            $this->line('Run `php artisan migrate` if migrations are pending. If none are, restore them by hand from the migration that creates them: `migrate` skips a migration it has already recorded.');

            return self::FAILURE;
        }
        $this->info('Database OK: all '.count($tables).' tables and model columns are present.');

        return self::SUCCESS;
    }

    /** @return list<string> tables left after running every migration's up(), in order */
    public function expectedTables(): array
    {
        $tables = [];
        foreach (glob(database_path('migrations/*.php')) as $file) {
            $code = file_get_contents($file);
            $up = preg_split('/function\s+down\s*\(/', $code)[0];
            preg_match_all("/Schema::(create|dropIfExists|drop)\(\s*'([A-Za-z0-9_]+)'/", $up, $calls, PREG_SET_ORDER);
            foreach ($calls as [, $call, $table]) {
                if ($call === 'create') {
                    $tables[$table] = true;
                } else {
                    unset($tables[$table]);
                }
            }
        }

        return array_keys($tables);
    }

    /** @return array<string, list<string>> per table, the model-fillable columns it lacks */
    private function missingModelColumns(array $skipTables): array
    {
        $missing = [];
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            if (! is_subclass_of($class, Model::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $model = new $class;
            $table = $model->getTable();
            if (in_array($table, $skipTables, true) || ! Schema::hasTable($table)) {
                continue;
            }
            $lacking = array_values(array_diff($model->getFillable(), Schema::getColumnListing($table)));
            if ($lacking) {
                $missing[$table] = $lacking;
            }
        }

        return $missing;
    }
}
