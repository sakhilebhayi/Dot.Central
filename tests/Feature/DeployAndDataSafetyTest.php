<?php

namespace Tests\Feature;

use App\Jobs\FlushMemoryOutbox;
use App\Jobs\RefreshEngineHours;
use App\Jobs\SyncMinesConnection;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/** EA-2: deploy and data safety (findings O-01, O-02, O-03, O-04, P-05, F-01, F-02). */
class DeployAndDataSafetyTest extends TestCase
{
    public function test_the_alert_jobs_keep_running_while_essential_only_is_on_and_the_rest_stays_paused(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $running = [];
        foreach ($schedule->events() as $event) {
            if ($event->filtersPass($this->app)) {
                $running[] = (string) $event->command;
            }
        }
        $joined = implode("\n", $running);

        // The stale-session scan sends AlertRaisedNotification; rule evaluation raises the time-based alerts.
        $this->assertStringContainsString('central:scan-stale-sessions', $joined);
        $this->assertStringContainsString('rules:evaluate', $joined);
        // Owner order: everything else stays paused until the ecosystem is built.
        foreach (['mines:sync', 'memory:flush', 'central:backup-database'] as $paused) {
            $this->assertStringNotContainsString($paused, $joined, "{$paused} must stay paused");
        }
    }

    public function test_the_essential_list_is_never_empty_on_this_platform(): void
    {
        $this->assertNotEmpty(config('dot_cron.essential'), 'Central has scheduled jobs that notify people: an empty list silences alerting');
    }

    public function test_queued_jobs_finish_before_the_queue_would_hand_them_to_another_worker(): void
    {
        $retryAfter = (int) config('queue.connections.database.retry_after');

        foreach ([new SyncMinesConnection(1), new RefreshEngineHours(1), new FlushMemoryOutbox(1)] as $job) {
            $this->assertLessThan($retryAfter, $job->timeout, $job::class.' timeout must be below retry_after');
        }

        foreach ([new SyncMinesConnection(1), new RefreshEngineHours(1)] as $job) {
            $this->assertGreaterThan(0, $job->uniqueFor, $job::class.' unique lock must expire on its own');
        }
    }

    public function test_an_overlapping_memory_flush_is_retried_not_dropped_and_its_lock_expires(): void
    {
        $middleware = (new FlushMemoryOutbox(7))->middleware()[0];

        $this->assertInstanceOf(WithoutOverlapping::class, $middleware);
        $this->assertNotFalse($middleware->releaseAfter, 'an overlapping flush must be released, not dropped');
        $this->assertGreaterThan(0, $middleware->expiresAfter, 'the overlap lock must expire');
    }

    public function test_sqlite_runs_immediate_transactions_in_wal_with_a_busy_wait(): void
    {
        $sqlite = config('database.connections.sqlite');

        $this->assertSame('IMMEDIATE', $sqlite['transaction_mode']);
        $this->assertSame('WAL', $sqlite['journal_mode']);
        $this->assertSame('NORMAL', $sqlite['synchronous']);
        $this->assertGreaterThanOrEqual(1000, $sqlite['busy_timeout']);
    }

    public function test_up_checks_the_database_and_the_cache(): void
    {
        $this->get('/up')->assertOk();

        Cache::shouldReceive('put')->andReturnTrue();
        Cache::shouldReceive('pull')->andReturn(null);

        $this->get('/up')->assertStatus(500);
    }

    public function test_the_deploy_resets_to_the_tested_commit_and_takes_a_checked_restore_point_before_migrating(): void
    {
        $deploy = Yaml::parseFile(base_path('.github/workflows/deploy.yml'));
        $job = $deploy['jobs']['deploy'];

        $this->assertStringContainsString("github.event.workflow_run.event == 'push'", $job['if']);
        $this->assertStringContainsString("github.ref == 'refs/heads/main'", $job['if']);
        $this->assertSame('${{ github.event.workflow_run.head_sha || github.sha }}', $job['env']['DEPLOY_SHA']);
        $this->assertSame('${{ env.DEPLOY_SHA }}', $job['steps'][0]['with']['ref']);

        $script = collect($job['steps'])->firstWhere('name', 'Deploy code and run migrations')['run'];
        $this->assertStringContainsString('git reset --hard "$DEPLOY_SHA"', $script);
        $this->assertStringNotContainsString('git reset --hard origin/main', $script);
        $this->assertStringContainsString('git merge-base --is-ancestor "$DEPLOY_SHA" origin/main', $script);

        $down = strpos($script, 'artisan down');
        $backup = strpos($script, 'central:backup-database --label=predeploy --keep=2 --check');
        $migrate = strpos($script, 'artisan migrate --force');
        $this->assertNotFalse($backup, 'the deploy takes a restore point');
        $this->assertTrue($down < $backup && $backup < $migrate, 'restore point after maintenance mode, before migrations');
    }

    public function test_the_predeploy_restore_point_is_checked_labelled_and_pruned_apart_from_the_daily_copies(): void
    {
        $dir = sys_get_temp_dir().'/central-predeploy-'.uniqid();
        mkdir($dir.'/backups', 0777, true);
        $db = $dir.'/database.sqlite';
        $source = new \SQLite3($db);
        $source->exec('create table t (id integer primary key)');
        $source->close();

        config()->set(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $db]);
        $this->app->useStoragePath($dir);
        touch($dir.'/backups/central-2020-01-01.sqlite');
        touch($dir.'/backups/central-predeploy-20200101-000000.sqlite');
        touch($dir.'/backups/central-predeploy-20200102-000000.sqlite');

        $this->artisan('central:backup-database', ['--label' => 'predeploy', '--keep' => 2, '--check' => true])
            ->expectsOutputToContain('Integrity check: ok')
            ->assertSuccessful();

        $left = array_map('basename', glob($dir.'/backups/*.sqlite'));
        $this->assertContains('central-2020-01-01.sqlite', $left, 'the daily copy is untouched');
        $this->assertNotContains('central-predeploy-20200101-000000.sqlite', $left, 'older restore points are pruned');
        $this->assertCount(2, array_filter($left, fn ($f) => str_starts_with($f, 'central-predeploy-')));

        $this->artisan('central:backup-database', ['--label' => '../x'])->assertFailed();
    }
}
