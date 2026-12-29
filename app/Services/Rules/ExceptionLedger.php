<?php

namespace App\Services\Rules;

use App\Models\ControlRoom;
use App\Models\OperationalException;
use App\Models\Shift;
use App\Support\Fresh;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Upsert findings into exceptions: a known key refreshes an OPEN/EXPLAINED
 * item, a system-resolved one reopens, a human-decided one is left alone;
 * open system items of the evaluated rules that are no longer found are
 * resolved by the system.
 */
final class ExceptionLedger
{
    /**
     * @param  Collection<int, array<string, mixed>>  $findings
     * @param  list<string>  $evaluatedCodes
     */
    public function apply(ControlRoom $room, Collection $findings, array $evaluatedCodes, ?Shift $shift): void
    {
        $seenKeys = [];

        foreach ($findings as $f) {
            $seenKeys[] = $f['key'];
            $existing = OperationalException::withoutGlobalScopes()->where('control_room_id', $room->id)->where('key', $f['key'])->first();
            $attributes = collect($f)->only(['rule_code', 'group', 'severity', 'outcome', 'title', 'message', 'fix', 'equipment_id', 'shift_id', 'detail'])->all();

            if ($existing === null) {
                try {
                    DB::transaction(fn () => OperationalException::create($attributes + ['control_room_id' => $room->id, 'key' => $f['key'], 'status' => 'OPEN', 'raised_by' => 'SYSTEM', 'raised_at' => now(), 'last_seen_at' => now()])
                        ->events()->create(['action' => 'raised', 'comment' => 'Validation rule '.$f['rule_code']]));
                } catch (UniqueConstraintViolationException) {
                    // Another run of the rules (the schedule, the sync or the review page) raised it at the same moment.
                }

                continue;
            }

            if (in_array($existing->status, ['OPEN', 'EXPLAINED'], true)) {
                // EA-8 (P-3): "seen again" with nothing else changed is a quiet column update, not a model save: every save wrote one
                // append-only audit row, which at 436 open exceptions a run was about 125,000 rows a day that can never be pruned.
                // A message that only moved from "55 min ago" to "60 min ago" is nothing else: people see the new one, the audit log does not.
                $existing->forceFill($attributes);

                if ($this->onlyTimePassed($existing)) {
                    OperationalException::withoutGlobalScopes()->whereKey($existing->id)->toBase()->update(['message' => $existing->message, 'last_seen_at' => now()]);
                } else {
                    $existing->forceFill(['last_seen_at' => now()])->save();
                }

                continue;
            }

            if ($existing->status === 'RESOLVED' && $existing->resolved_by === null) {
                Fresh::of($existing, function () use ($existing, $attributes): void {
                    if ($existing->status !== 'RESOLVED' || $existing->resolved_by !== null) {
                        return;
                    }
                    $existing->forceFill($attributes + ['status' => 'OPEN', 'resolution' => null, 'resolved_at' => null, 'last_seen_at' => now(), 'reopened_count' => $existing->reopened_count + 1])->save();
                    $existing->events()->create(['action' => 'reopened', 'comment' => 'Condition re-detected; exception reopened']);
                });
            }
            // APPROVED / REJECTED / DISMISSED / human-RESOLVED: left alone.
        }

        $stale = OperationalException::withoutGlobalScopes()
            ->where('control_room_id', $room->id)
            ->where('status', 'OPEN')
            ->where('raised_by', 'SYSTEM')
            ->whereIn('rule_code', $evaluatedCodes)
            ->whereNotIn('key', $seenKeys)
            ->when($shift !== null, fn ($q) => $q->where(fn ($s) => $s->where('shift_id', $shift->id)->orWhereNull('shift_id')), fn ($q) => $q->whereNull('shift_id'))
            ->get();

        foreach ($stale as $exception) {
            Fresh::of($exception, function () use ($exception): void {
                if ($exception->status !== 'OPEN') {
                    return; // explained or decided by a person since the list was read
                }
                $exception->forceFill(['status' => 'RESOLVED', 'resolution' => 'Condition no longer present after data correction', 'resolved_at' => now(), 'resolved_by' => null])->save();
                $exception->events()->create(['action' => 'resolved', 'comment' => 'system']);
            });
        }
    }

    /** Nothing changed, or only how long ago the message says something was. Any other word or number in it still counts as a change. */
    private function onlyTimePassed(OperationalException $exception): bool
    {
        $withoutAge = fn (?string $message): ?string => $message === null ? null : preg_replace('/\b\d+(\.\d+)? [a-z]+ ago\b/', '# ago', $message);

        return array_diff(array_keys($exception->getDirty()), ['message']) === []
            && $withoutAge($exception->message) === $withoutAge($exception->getOriginal('message'));
    }
}
