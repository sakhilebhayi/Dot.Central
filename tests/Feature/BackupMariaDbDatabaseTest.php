<?php

namespace Tests\Feature;

use App\Support\Database\MariaDbDump;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/** On MariaDB a backup is only called one when the dump tool finished and every table is in the copy. The restore is in mariadb.yml. */
class BackupMariaDbDatabaseTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/central-dump-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/backups', 0750, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_merge(glob($this->dir.'/backups/*') ?: [], glob($this->dir.'/*.*') ?: []));
        rmdir($this->dir.'/backups');
        rmdir($this->dir);
        parent::tearDown();
    }

    private function copyOf(string $sql): string
    {
        file_put_contents($file = $this->dir.'/copy.sql.gz', gzencode($sql));

        return $file;
    }

    /** A stand-in for the dump tool, so that its command line and its failures can be tested without a MariaDB. */
    private function tool(string $body): string
    {
        file_put_contents($file = $this->dir.'/tool.sh', "#!/bin/sh\n".$body."\n");
        chmod($file, 0700);

        return $file;
    }

    public function test_a_copy_that_stops_early_or_lacks_a_table_is_not_a_backup(): void
    {
        $table = "CREATE TABLE `users` (\n  `id` int\n);\n";
        $end = "-- Dump completed on 2026-12-28 10:00:00\n";

        $this->assertNull(MariaDbDump::problem($this->copyOf($table.$end), ['users']));
        $this->assertSame('it stops before the end', MariaDbDump::problem($this->copyOf($table), ['users']));
        $this->assertSame('it lacks audit_log', MariaDbDump::problem($this->copyOf($table.$end), ['users', 'audit_log']));
        $this->assertSame('it stops before the end', MariaDbDump::problem($this->copyOf(''), []));

        $whole = (string) file_get_contents($this->copyOf(random_bytes(20000)."\n".$table.$end));
        file_put_contents($this->dir.'/copy.sql.gz', substr($whole, 0, 9000));
        $this->assertSame('it stops before the end', MariaDbDump::problem($this->dir.'/copy.sql.gz', ['users']));
    }

    public function test_the_password_is_never_on_the_command_line_and_its_file_is_private_and_removed(): void
    {
        $tool = $this->tool('echo "args: $*"; f="${1#--defaults-extra-file=}"; ls -l "$f" | cut -c1-10; cat "$f"');

        MariaDbDump::write(['host' => 'db.test', 'port' => 3306, 'username' => 'central', 'password' => 'a "b\\c#d', 'database' => 'central'], $this->dir.'/out.gz', $tool);

        $seen = (string) gzdecode((string) file_get_contents($this->dir.'/out.gz'));
        $arguments = explode("\n", $seen)[0];
        $this->assertStringNotContainsString('a "b', $arguments);
        $this->assertStringContainsString('--single-transaction', $arguments);
        $this->assertStringContainsString('-rw-------', $seen);
        $this->assertStringContainsString('password="a \\"b\\\\c#d"', $seen);
        $this->assertFileDoesNotExist($this->dir.'/out.gz.cnf');
        $this->assertSame(0600, fileperms($this->dir.'/out.gz') & 0777);
    }

    public function test_a_dump_tool_that_fails_is_reported(): void
    {
        $tool = $this->tool('echo "-- Dump completed"; echo "Lost connection" >&2; exit 3');

        $this->expectExceptionMessage('code 3: Lost connection');
        MariaDbDump::write(['database' => 'central'], $this->dir.'/out.gz', $tool);
    }

    public function test_a_failed_backup_fails_the_command_and_keeps_the_older_copies(): void
    {
        // Nothing listens on port 1, so the database cannot be read.
        config(['database.connections.gone' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'x', 'prefix' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']]);
        $default = config('database.default');
        config(['database.default' => 'gone']);
        $this->app->useStoragePath($this->dir);
        touch($old = $this->dir.'/backups/central-2020-01-01.sql.gz');

        try {
            $this->artisan('central:backup-database', ['--keep' => 1])->expectsOutputToContain('was not backed up')->assertFailed();
        } finally {
            config(['database.default' => $default]);
        }

        $this->assertSame([$old], glob($this->dir.'/backups/*'));
    }

    public function test_a_database_it_cannot_copy_is_a_failure_and_not_a_quiet_success(): void
    {
        $default = config('database.default');
        config(['database.default' => 'pgsql']);

        try {
            $this->artisan('central:backup-database')->expectsOutputToContain('nothing was backed up')->assertFailed();
        } finally {
            config(['database.default' => $default]);
        }
    }

    public function test_it_backs_up_the_real_database_and_prunes_only_its_own_kind(): void
    {
        if ($this->onSqlite()) {
            $this->markTestSkipped('Needs a MariaDB.');
        }
        $this->app->useStoragePath($this->dir);
        foreach (['central-2020-01-01.sql.gz', 'central-2020-01-02.sql.gz', 'central-2020-01-01.sqlite'] as $name) {
            touch($this->dir.'/backups/'.$name);
        }

        $this->artisan('central:backup-database', ['--keep' => 2])->expectsOutputToContain('read back to the end')->assertSuccessful();

        $names = array_map('basename', glob($this->dir.'/backups/*') ?: []);
        $this->assertCount(3, $names);
        $this->assertContains('central-2020-01-01.sqlite', $names, 'the last SQLite copies are the way back and stay');
        $this->assertContains('central-2020-01-02.sql.gz', $names);
        $new = collect($names)->first(fn (string $n): bool => ! str_contains($n, '2020'));
        $this->assertStringContainsString('CREATE TABLE `audit_log`', (string) gzdecode((string) file_get_contents($this->dir.'/backups/'.$new)));
    }
}
