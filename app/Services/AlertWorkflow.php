<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\User;
use App\Services\Mines\Exceptions\MinesException;
use App\Services\Mines\MinesClientFactory;
use App\Support\Fresh;

/**
 * Acknowledge → assign → escalate → resolve, each an event and an audit
 * row. Resolving (or acknowledging) a Dot.Mines alert may be pushed back
 * to Dot.Mines when the user asks; that push is recorded and never assumed.
 */
final class AlertWorkflow
{
    /** EA-8 (E-1): an alert escalated a moment ago is not escalated and mailed again. */
    public const ESCALATION_COOLDOWN_MINUTES = 10;

    public function __construct(private readonly Audits $audits, private readonly MinesClientFactory $clients) {}

    /** @return PushOutcome the local change always succeeds; the outcome describes the optional push */
    public function acknowledge(Alert $alert, User $user, bool $push = false): PushOutcome
    {
        // Whoever comes second finds it acknowledged: one event, one line in the audit log, one push.
        if (! Fresh::of($alert, fn (): bool => $alert->acknowledged_at === null && $alert->cleared_at === null && $alert->forceFill(['acknowledged_at' => now(), 'acknowledged_by' => $user->id])->save())) {
            return PushOutcome::notRequested();
        }
        $outcome = $push ? $this->push($alert, 'acknowledge') : PushOutcome::notRequested();
        $alert->events()->create(['action' => 'acknowledged', 'user_id' => $user->id, 'pushed_to_source' => $outcome->pushed, 'note' => $outcome->failure]);
        $this->audits->record('ack', $alert, ['acknowledged_at' => ['old' => null, 'new' => now()->toIso8601String()], 'push' => ['old' => null, 'new' => $this->pushLabel($outcome)]], 'Acknowledged'.$outcome->suffix(), $alert->controlRoom, $user);

        return $outcome;
    }

    /** False when it was given to this person with these words already: the button was pressed twice. */
    public function assign(Alert $alert, User $user, User $assignee, ?string $note): bool
    {
        return Fresh::of($alert, function () use ($alert, $user, $assignee, $note): bool {
            $old = $alert->assigned_to;
            if ($old === $assignee->id && $alert->events()->where('action', 'assigned')->latest('id')->first()?->note === $note) {
                return false;
            }

            $alert->forceFill(['assigned_to' => $assignee->id, 'acknowledged_at' => $alert->acknowledged_at ?? now(), 'acknowledged_by' => $alert->acknowledged_by ?? $user->id])->save();
            $alert->events()->create(['action' => 'assigned', 'user_id' => $user->id, 'target_user_id' => $assignee->id, 'note' => $note]);
            $this->audits->record('updated', $alert, ['assigned_to' => ['old' => $old, 'new' => $assignee->id]], $note, $alert->controlRoom, $user);

            return true;
        });
    }

    /** False when somebody else escalated it a moment ago: everyone eligible has been told then. */
    public function escalate(Alert $alert, User $user, string $note): bool
    {
        return Fresh::of($alert, function () use ($alert, $user, $note): bool {
            if ($alert->escalated_at !== null && $alert->escalated_at->gt(now()->subMinutes(self::ESCALATION_COOLDOWN_MINUTES))) {
                return false;
            }

            $level = $alert->escalation_level + 1;
            $alert->forceFill(['escalation_level' => $level, 'escalated_at' => now()])->save();
            $alert->events()->create(['action' => 'escalated', 'user_id' => $user->id, 'note' => $note]);
            $this->audits->record('updated', $alert, ['escalation_level' => ['old' => $level - 1, 'new' => $level]], $note, $alert->controlRoom, $user);

            return true;
        });
    }

    /** @return PushOutcome the local change always succeeds; the outcome describes the optional push */
    public function resolve(Alert $alert, User $user, ?string $note, bool $push = false): PushOutcome
    {
        if (! Fresh::of($alert, fn (): bool => $alert->cleared_at === null && $alert->forceFill(['cleared_at' => now(), 'resolved_by' => $user->id, 'resolution_note' => $note])->save())) {
            return PushOutcome::notRequested();
        }
        $outcome = $push ? $this->push($alert, 'resolve') : PushOutcome::notRequested();
        $alert->events()->create(['action' => 'resolved', 'user_id' => $user->id, 'note' => trim(($note ?? '').($outcome->failure ? ' ['.$outcome->failure.']' : '')) ?: null, 'pushed_to_source' => $outcome->pushed]);
        $this->audits->record('updated', $alert, ['cleared_at' => ['old' => null, 'new' => now()->toIso8601String()], 'push' => ['old' => null, 'new' => $this->pushLabel($outcome)]], ($note ?? 'Resolved').$outcome->suffix(), $alert->controlRoom, $user);

        return $outcome;
    }

    /**
     * Push the action back to Dot.Mines. Only alerts that came from Dot.Mines
     * can be pushed; a refusal or outage is reported, never hidden.
     */
    private function push(Alert $alert, string $action): PushOutcome
    {
        $connection = $alert->controlRoom->minesConnection;

        if ($alert->source !== 'dot_mines' || $alert->external_id === null) {
            return PushOutcome::failed('this alert did not come from Dot.Mines');
        }

        if ($connection === null || ! $connection->isUsable()) {
            return PushOutcome::failed('the Dot.Mines connection is not usable');
        }

        try {
            $client = $this->clients->for($connection);
            $action === 'acknowledge' ? $client->acknowledgeAlert((int) $alert->external_id) : $client->resolveAlert((int) $alert->external_id);

            return PushOutcome::pushed();
        } catch (MinesException $e) {
            return PushOutcome::failed($e->getMessage());
        }
    }

    private function pushLabel(PushOutcome $outcome): string
    {
        return $outcome->requested ? ($outcome->pushed ? 'pushed' : 'refused') : 'not_requested';
    }
}
