<?php

namespace App\Notifications;

use App\Models\Alert;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the people who can see a control room when an alert is raised or escalated. The in-app copy always goes. The email goes to
 * those whose alert-email setting asks for it (EA-4, E-02, E-04): by default critical alerts and every escalation. It is queued and
 * sent after the database commit, and it carries no personal data beyond the alert's own title and room.
 */
class AlertRaisedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function __construct(public Alert $alert, public bool $escalated = false)
    {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($notifiable instanceof User && $notifiable->wantsAlertEmail($this->escalated ? 'critical' : (string) $this->alert->severity)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        // A mail for an alert that was cleared before the queue got to it is not sent (the in-app copy stays as the record).
        if ($channel === 'mail') {
            $fresh = Alert::withoutGlobalScopes()->find($this->alert->id);

            return $fresh !== null && $fresh->cleared_at === null;
        }

        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $room = $this->alert->controlRoom()->withoutGlobalScopes()->first();
        $name = data_get($room, 'name', 'a control room');
        $title = ($this->escalated ? 'Escalated: ' : '').ucfirst((string) $this->alert->severity).' alert in '.$name;

        return (new MailMessage)
            ->subject(mb_substr($title, 0, 150))
            ->greeting('A '.($this->escalated ? 'escalated ' : '').$this->alert->severity.' alert needs a person')
            ->line('"'.mb_substr((string) $this->alert->title, 0, 200).'" in "'.$name.'".')
            ->action('Open the control room', route('control-rooms.show', $room ?? 0))
            ->line('You get this email because of your alert email setting in your profile. You can change it there.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $controlRoom = $this->alert->controlRoom()->withoutGlobalScopes()->first();

        return [
            'type' => $this->escalated ? 'alert_escalated' : 'alert_raised',
            'title' => ($this->escalated ? 'Escalated: ' : '').ucfirst($this->alert->severity).' alert '.($this->escalated ? '' : 'raised'),
            'message' => "\"{$this->alert->title}\" ".($this->escalated ? 'was escalated in' : 'was raised in').' "'.data_get($controlRoom, 'name', '').'".',
            'control_room_id' => data_get($controlRoom, 'id'),
            'alert_id' => $this->alert->id,
            'url' => $controlRoom !== null ? route('control-rooms.show', $controlRoom) : null,
        ];
    }
}
