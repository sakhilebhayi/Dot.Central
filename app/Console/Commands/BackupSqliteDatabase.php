<?php

namespace App\Console\Commands;

use App\Support\Database\MariaDbDump;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use SQLite3;
use Throwable;

class BackupSqliteDatabase extends Command
{
    protected $signature = 'central:backup-database
        {--keep=14 : How many copies with this label to keep}
        {--label=daily : "daily" writes central-YYYY-MM-DD; any other label writes central-<label>-<timestamp> (.sqlite, or .sql.gz on MariaDB)}
        {--check : Run PRAGMA integrity_check on the copy and fail unless it answers ok (a MariaDB copy is always read back)}';

    protected $description = 'Copy the database (SQLite or MariaDB) to storage/backups, keeping the newest N copies.';

    public function handle(): int
    {
        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return $this->backUpMariaDb($connection);
        }

        if ($driver !== 'sqlite') {
            // Never a success: the deploy would go on believing there is a restore point.
            $this->error("There is no backup for a {$driver} database; nothing was backed up.");

            return self::FAILURE;
        }

        $source = (string) config('database.connections.sqlite.database');

        if ($source === ':memory:' || ! is_file($source)) {
            $this->warn("No SQLite file at {$source}; nothing to back up.");

            return self::SUCCESS;
        }

        if (($place = $this->place('sqlite')) === null) {
            return self::FAILURE;
        }
        [$directory, $pattern, $target] = $place;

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

    /** MariaDB: compressed SQL from the server's own dump tool, read back before it counts as a backup and before any older copy goes. */
    private function backUpMariaDb(string $connection): int
    {
        if (($place = $this->place('sql.gz')) === null) {
            return self::FAILURE;
        }
        [$directory, $pattern, $target] = $place;
        $partial = $target.'.partial';

        try {
            $tables = array_map(fn (array $table): string => $table['name'], Schema::connection($connection)->getTables(DB::connection($connection)->getDatabaseName()));
            if ($tables === []) {
                throw new RuntimeException('the database has no tables');
            }
            MariaDbDump::write(DB::connection($connection)->getConfig(), $partial);
            if (($problem = MariaDbDump::problem($partial, $tables)) !== null) {
                throw new RuntimeException('the copy is not whole: '.$problem);
            }
            if (! rename($partial, $target)) {
                throw new RuntimeException("the checked copy could not be moved to {$target}");
            }
        } catch (Throwable $e) {
            @unlink($partial);
            $this->error('The database was not backed up: '.mb_substr($e->getMessage(), 0, 500));

            return self::FAILURE;
        }

        $this->prune($directory, $pattern, max(1, (int) $this->option('keep')));
        $this->info('Backup written to '.$target.' ('.count($tables).' tables, read back to the end)');

        return self::SUCCESS;
    }

    /**
     * Where a copy goes and which older ones it may replace.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function place(string $extension): ?array
    {
        $directory = storage_path('backups');

        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            $this->error("Cannot create {$directory}.");

            return null;
        }

        $label = (string) $this->option('label');

        if (! preg_match('/^[a-z0-9-]{1,32}$/', $label)) {
            $this->error('The label may only contain a-z, 0-9 and dashes.');

            return null;
        }

        // The deploy's restore point (EA-2, O-02) is labelled "predeploy" and timestamped, so two deploys on one day
        // keep two points and the daily copies are never overwritten or pruned by it.
        return [
            $directory,
            $label === 'daily' ? "central-[0-9]*.{$extension}" : "central-{$label}-*.{$extension}",
            $directory.'/central-'.($label === 'daily' ? now()->format('Y-m-d') : $label.'-'.now()->format('Ymd-His')).'.'.$extension,
        ];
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
