<?php

use App\Console\Commands\BackupSqliteDatabase;
use App\Console\Commands\EvaluateRules;
use App\Console\Commands\FlushMemoryOutboxes;
use App\Console\Commands\PruneMemoryOutbox;
use App\Console\Commands\PruneOperationalData;
use App\Console\Commands\RefreshMinesHours;
use App\Console\Commands\ReportMemoryIncidents;
use App\Console\Commands\ScanStaleSessions;
use App\Console\Commands\SyncMines;
use App\Jobs\QueueHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ─── Scheduled Platform Jobs ──────────────────────────────────────────────────
// This platform's first scheduled process -- see
// docs/superpowers/specs/2026-08-09-stale-session-alert-gate.md.
Schedule::command(ScanStaleSessions::class)
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// Dot.Mines synchronisation: one queued job per usable connection, every
// few minutes (config/mines.php). See docs/dot-central/04-dot-mines-integration.md §5.
Schedule::command(SyncMines::class)
    ->cron('*/'.max(1, (int) config('mines.sync_interval_minutes', 5)).' * * * *')
    ->withoutOverlapping()
    ->onOneServer();

// Engine hours come from Dot.Mines metrics, one call per machine, so a small
// batch per connection every 15 minutes stays inside the API budget.
Schedule::command(RefreshMinesHours::class)
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Rules also run after every sync; this is the backstop for rooms whose
// connection is paused and for time-based rules (unacknowledged alerts,
// overrun shifts).
Schedule::command(EvaluateRules::class)->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// EA-5 (P-04): retention for the tables that only grow. Does nothing until RETENTION_ENABLED is set (the periods are the owner's to approve);
// not in the essential cron list, so it stays paused with the rest under the owner order.
Schedule::command(PruneOperationalData::class)->dailyAt('03:30')->withoutOverlapping()->onOneServer();

// Liveness of the platform itself (issue I-17): the Health page shows when
// the scheduler last ticked and when a queue worker last ran a job.
Schedule::call(fn () => Cache::forever('dot.scheduler_heartbeat', now()->toIso8601String()))->everyMinute()->name('scheduler-heartbeat');
Schedule::job(new QueueHeartbeat)->everyFiveMinutes()->name('queue-heartbeat');

// Nightly copy of the SQLite file (shifts, line-ups and the audit log are
// not rebuilt from Dot.Mines). No-op on other database drivers.
Schedule::command(BackupSqliteDatabase::class)->dailyAt('02:15')->onOneServer();

// Dot.Memory: send what the outbox holds (backstop for the after-commit
// dispatch) and prune sent rows. Under the owner's essential-only order (config/dot_cron.php) these are PAUSED on the shared host:
// the after-commit dispatch is the live path and anything it misses waits for the cron to be restarted. See docs/dot-central/14-dot-memory-integration.md.
// Every five minutes: each run is its own PHP process on a host every Dot
// platform shares (100% CPU on 2026-11-27), and writes are already flushed
// after commit, so this backstop only catches the odd missed row.
Schedule::command(FlushMemoryOutboxes::class)->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command(PruneMemoryOutbox::class)->dailyAt('03:10')->onOneServer();
Schedule::command(ReportMemoryIncidents::class)->everyFiveMinutes()->withoutOverlapping()->onOneServer();
