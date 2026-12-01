<?php

namespace App\Jobs;

use App\Models\MinesConnection;
use App\Services\Mines\MinesSynchroniser;
use App\Services\Rules\RuleEngine;
use App\Services\Shifts\ShiftService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Synchronises one control room's Dot.Mines connection. Unique per
 * connection so overlapping schedules never run two syncs at once.
 */
class SyncMinesConnection implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Below the database queue's retry_after (90 s, config/queue.php): a longer timeout let the next minute's worker
     * re-reserve a still-running sync, fail it, release the unique lock and start an overlapping one (EA-2, F-02). The
     * cursor only advances after a delta is applied, so a sync cut short simply continues on the next run.
     */
    public int $timeout = 80;

    public bool $failOnTimeout = true;

    /** The unique lock expires on its own if a worker dies mid-sync, so the connection is never silently dropped. */
    public int $uniqueFor = 900;

    public function __construct(public readonly int $connectionId, public readonly string $trigger = 'schedule') {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(MinesSynchroniser $synchroniser): void
    {
        $connection = MinesConnection::withoutGlobalScopes()->find($this->connectionId);

        if ($connection === null) {
            return;
        }

        $synchroniser->run($connection, $this->trigger);

        $room = $connection->controlRoom;
        app(RuleEngine::class)->evaluate($room, app(ShiftService::class)->current($room));
    }
}
