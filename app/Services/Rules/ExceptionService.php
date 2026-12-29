<?php

namespace App\Services\Rules;

use App\Models\OperationalException;
use App\Models\User;
use App\Services\Audits;
use App\Support\Fresh;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * The human side of an exception: explain, approve, reject, dismiss,
 * resolve a conflict. Every step is an event and an audit row.
 */
final class ExceptionService
{
    public function __construct(private readonly Audits $audits) {}

    public function explain(OperationalException $exception, User $user, string $text): void
    {
        $this->undecided($exception, ['OPEN'], function () use ($exception, $user, $text): void {
            $toApproval = in_array($exception->outcome, ['REQUIRES_APPROVAL', 'CONFLICT', 'INVALID', 'MISSING'], true) || $exception->severity === 'CRITICAL';
            $old = $exception->status;

            $exception->forceFill([
                'explanation' => $text, 'explained_by' => $user->id, 'explained_at' => now(),
                'status' => $toApproval ? 'EXPLAINED' : 'RESOLVED',
                'resolution' => $toApproval ? null : 'Explained by operator',
                'resolved_by' => $toApproval ? null : $user->id,
                'resolved_at' => $toApproval ? null : now(),
            ])->save();

            $exception->events()->create(['action' => 'explained', 'user_id' => $user->id, 'comment' => $text]);
            $this->audits->record('updated', $exception, ['status' => ['old' => $old, 'new' => $exception->status]], $text, $exception->controlRoom, $user);
        });
    }

    public function decide(OperationalException $exception, User $user, string $decision, ?string $comment): void
    {
        $this->undecided($exception, ['OPEN', 'EXPLAINED'], function () use ($exception, $user, $decision, $comment): void {
            $old = $exception->status;
            $status = $decision === 'APPROVED' ? 'APPROVED' : 'REJECTED';
            $exception->forceFill(['status' => $status, 'decided_by' => $user->id, 'decided_at' => now(), 'decision_comment' => $comment, 'resolution' => $status.($comment ? ': '.$comment : '')])->save();
            $exception->events()->create(['action' => strtolower($status), 'user_id' => $user->id, 'comment' => $comment]);
            $this->audits->record($decision === 'APPROVED' ? 'approve' : 'reject', $exception, ['status' => ['old' => $old, 'new' => $status]], $comment, $exception->controlRoom, $user);
        });
    }

    public function dismiss(OperationalException $exception, User $user, string $reason): void
    {
        $this->undecided($exception, ['OPEN', 'EXPLAINED'], function () use ($exception, $user, $reason): void {
            $old = $exception->status;
            $exception->forceFill(['status' => 'DISMISSED', 'decided_by' => $user->id, 'decided_at' => now(), 'resolution' => 'Dismissed: '.$reason])->save();
            $exception->events()->create(['action' => 'dismissed', 'user_id' => $user->id, 'comment' => $reason]);
            $this->audits->record('updated', $exception, ['status' => ['old' => $old, 'new' => 'DISMISSED']], $reason, $exception->controlRoom, $user);
        });
    }

    public function resolveConflict(OperationalException $exception, User $user, string $choice, ?string $note): void
    {
        $this->undecided($exception, ['OPEN', 'EXPLAINED'], function () use ($exception, $user, $choice, $note): void {
            $old = $exception->status;
            $detail = $exception->detail ?? [];
            $label = match ($choice) {
                'A' => ($detail['source_a'] ?? 'Source A').' = '.($detail['value_a'] ?? '—'),
                'B' => ($detail['source_b'] ?? 'Source B').' = '.($detail['value_b'] ?? '—'),
                default => 'Neither — corrected at source',
            };
            $exception->forceFill(['status' => 'RESOLVED', 'resolved_by' => $user->id, 'resolved_at' => now(), 'resolution' => 'Conflict resolved: '.$label.($note ? ' — '.$note : '')])->save();
            $exception->events()->create(['action' => 'resolved', 'user_id' => $user->id, 'comment' => $label.($note ? ' — '.$note : '')]);
            $this->audits->record('approve', $exception, ['status' => ['old' => $old, 'new' => 'RESOLVED']], $note, $exception->controlRoom, $user);
        });
    }

    /**
     * The policy looked at the exception as it was when the page asked; this looks again while the row is held, so one exception is
     * never both approved and rejected.
     *
     * @param  list<string>  $from
     */
    private function undecided(OperationalException $exception, array $from, Closure $step): void
    {
        Fresh::of($exception, function () use ($exception, $from, $step): void {
            if (! in_array($exception->status, $from, true)) {
                throw ValidationException::withMessages(['exception' => 'Someone else has just dealt with this exception: it is '.strtolower($exception->status).' now. Check it before you change it again.']);
            }

            $step();
        });
    }
}
