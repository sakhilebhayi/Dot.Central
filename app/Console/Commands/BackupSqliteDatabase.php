<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use SQLite3;

class BackupSqliteDatabase extends Command
{
    protected $signature = 'central:backup-database
        {--keep=14 : How many copies with this label to keep}
        {--label=daily : "daily" writes central-YYYY-MM-DD.sqlite; any other label writes central-<label>-<timestamp>.sqlite}
        {--check : Run PRAGMA integrity_check on the copy and fail unless it answers ok}';

    protected $description = 'Copy the SQLite database to storage/backups with the SQLite online backup API, keeping the newest N copies.';

    public function handle(): int
    {
        if (config('database.default') !== 'sqlite') {
            $this->warn('Database connection is not sqlite; nothing to back up.');

            return self::SUCCESS;
        }

        $source = (string) config('database.connections.sqlite.database');

        if ($source === ':memory:' || ! is_file($source)) {
            $this->warn("No SQLite file at {$source}; nothing to back up.");

            return self::SUCCESS;
        }

        $directory = storage_path('backups');

        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            $this->error("Cannot create {$directory}.");

            return self::FAILURE;
        }

        $label = (string) $this->option('label');

        if (! preg_match('/^[a-z0-9-]{1,32}$/', $label)) {
            $this->error('The label may only contain a-z, 0-9 and dashes.');

            return self::FAILURE;
        }

        // The deploy's restore point (EA-2, O-02) is labelled "predeploy" and timestamped, so two deploys on one day
        // keep two points and the daily copies are never overwritten or pruned by it.
        $pattern = $label === 'daily' ? 'central-[0-9]*.sqlite' : "central-{$label}-*.sqlite";
        $target = $directory.'/central-'.($label === 'daily' ? now()->format('Y-m-d') : $label.'-'.now()->format('Ymd-His')).'.sqlite';

        DB::connection('sqlite')->getPdo();

        if (class_exists(SQLite3::class)) {
            $from = new SQLite3($source, SQLITE3_OPEN_READONLY);
            $to = new SQLite3($target);
            $copied = $from->backup($to);
            $to->close();
            $from->close();

            if (! $copied) {
                $this->error('SQLite backup API reported failure.');

                return self::FAILURE;
            }
        } else {
            // No SQLite3 extension: VACUUM INTO, which is also a consistent snapshot. A plain file copy is not: in WAL
            // mode the newest commits live in the -wal file and would be missing (EA-2).
            @unlink($target);
            $pdo = new \PDO('sqlite:'.$source);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->prepare('VACUUM INTO ?')->execute([$target]);
            $pdo = null;
        }

        if ($this->option('check')) {
            // PDO, not SQLite3: the check must work on the copy() fallback path too.
            $check = new \PDO('sqlite:'.$target);
            $result = (string) $check->query('PRAGMA integrity_check')->fetchColumn();
            $check = null;

            if ($result !== 'ok') {
                $this->error("Integrity check of {$target} failed: {$result}");

                return self::FAILURE;
            }

            $this->info('Integrity check: ok');
        }

        $this->prune($directory, $pattern, max(1, (int) $this->option('keep')));

        $this->info('Backup written to '.$target);

        return self::SUCCESS;
    }

    private function prune(string $directory, string $pattern, int $keep): void
    {
        $files = glob($directory.'/'.$pattern) ?: [];
        rsort($files);

        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }
}
