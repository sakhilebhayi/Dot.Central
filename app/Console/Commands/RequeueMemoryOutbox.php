<?php

namespace App\Console\Commands;

use App\Models\MemoryOutboxRow;
use Illuminate\Console\Command;

/**
 * EA-8 (F-6): outbox rows that used up their attempts used to be dead for good. This puts them back in the queue once the cause is
 * fixed (a wrong token, Dot.Memory down for a day), and the flush sends them on its next run.
 */
class RequeueMemoryOutbox extends Command
{
    protected $signature = 'memory:requeue {--team= : Only this team id}';

    protected $description = 'Give Dot.Memory outbox rows that ran out of attempts a fresh set of attempts.';

    public function handle(): int
    {
        $count = MemoryOutboxRow::query()
            ->whereNull('sent_at')
            ->where('attempts', '>=', MemoryOutboxRow::MAX_ATTEMPTS)
            ->when($this->option('team'), fn ($q, $team) => $q->where('team_id', (int) $team))
            ->update(['attempts' => 0, 'next_attempt_at' => null]);

        $this->info("Requeued {$count} row(s).");

        return self::SUCCESS;
    }
}
