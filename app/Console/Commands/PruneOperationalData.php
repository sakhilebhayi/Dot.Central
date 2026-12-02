<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * EA-5 (P-04): removes old rows from the tables that only grow (metrics, sync runs, webhook deliveries, read notifications, agent
 * usage). Off until the owner approves the periods (RETENTION_ENABLED); without it the command reports what it would remove.
 * Deletes in small chunks so the write lock is never held for long.
 */
class PruneOperationalData extends Command
{
    protected $signature = 'central:prune {--dry-run : Report only, whatever RETENTION_ENABLED says}';

    protected $description = 'Delete old rows from metrics, sync runs, webhook deliveries, read notifications and agent usage (needs RETENTION_ENABLED).';

    /** table => [date column, extra condition column or null] */
    private const TABLES = [
        'equipment_metrics' => ['recorded_at', null],
        'integration_sync_runs' => ['started_at', null],
        'integration_webhook_deliveries' => ['created_at', null],
        'notifications_read' => ['read_at', 'notifications'],
        'agent_usage_logs' => ['created_at', null],
    ];

    public function handle(): int
    {
        $apply = (bool) config('retention.enabled') && ! $this->option('dry-run');

        if (! $apply) {
            $this->warn((bool) config('retention.enabled') ? 'Dry run: nothing is deleted.' : 'RETENTION_ENABLED is not true: reporting only, nothing is deleted.');
        }

        foreach (self::TABLES as $key => [$column, $table]) {
            $table ??= $key;
            $days = max(1, (int) config("retention.days.{$key}", 365));
            $cutoff = now()->subDays($days);
            $base = fn () => DB::table($table)->whereNotNull($column)->where($column, '<', $cutoff);

            if (! $apply) {
                $this->line(sprintf('%-34s %d row(s) older than %d days', $key, $base()->count(), $days));

                continue;
            }

            $removed = 0;
            $max = (int) config('retention.max_per_run', 20000);
            $chunk = max(1, (int) config('retention.chunk', 500));

            while ($removed < $max) {
                $ids = $base()->orderBy('id')->limit($chunk)->pluck('id');
                if ($ids->isEmpty()) {
                    break;
                }
                DB::table($table)->whereIn('id', $ids->all())->delete();
                $removed += $ids->count();
            }

            $this->line(sprintf('%-34s deleted %d row(s) older than %d days', $key, $removed, $days));
        }

        return self::SUCCESS;
    }
}
