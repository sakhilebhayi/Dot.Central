<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\User;
use App\Notifications\AlertRaisedNotification;
use Illuminate\Support\Facades\Notification;

/**
 * The one place that tells people about an alert (EA-4, E-02). Everyone who can see the room gets the in-app notice; the email goes to
 * the people whose own setting asks for it (User::wantsAlertEmail), queued and sent after the database commit. Each call site runs once
 * per event (a new alert, an escalation), so one event is one notice and at most one email per person.
 */
class AlertNotifier
{
    /** A new alert: manual, system, from Dot.Mines or from the stale-session scan. */
    public function raised(Alert $alert, ?User $except = null): void
    {
        $this->send($alert, false, $except);
    }

    /** An alert was escalated: it always counts as critical for who gets email. */
    public function escalated(Alert $alert, ?User $except = null): void
    {
        $this->send($alert, true, $except);
    }

    private function send(Alert $alert, bool $escalated, ?User $except): void
    {
        $room = $alert->controlRoom()->withoutGlobalScopes()->first();

        if ($room === null || $room->team === null) {
            return;
        }

        $recipients = $room->team->allUsers()
            ->reject(fn (User $user) => $except !== null && $user->id === $except->id)
            ->filter(fn (User $user) => $room->isAccessibleBy($user))
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::send($recipients, new AlertRaisedNotification($alert, $escalated));
    }
}
