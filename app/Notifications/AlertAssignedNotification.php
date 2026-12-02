<?php

namespace App\Notifications;

use App\Models\Alert;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * EA-8 (E-2): the person an alert is assigned to is told. The in-app notice always; email by the same per-person setting as new alerts.
 */
class AlertAssignedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function __construct(public Alert $alert, public ?string $assignedBy = null)
    {
        $this->afterCommit();
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($notifiable instanceof User && $notifiable->wantsAlertEmail((string) $this->alert->severity)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($channel !== 'mail') {
            return true;
        }

        $fresh = Alert::withoutGlobalScopes()->find($this->alert->id);

        return $fresh !== null && $fresh->cleared_at === null;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $room = $this->alert->controlRoom()->withoutGlobalScopes()->first();

        return (new MailMessage)
            ->subject(mb_substr('Assigned to you: '.$this->alert->title, 0, 150))
            ->greeting('An alert was assigned to you')
            ->line('"'.mb_substr((string) $this->alert->title, 0, 200).'" in "'.data_get($room, 'name', 'a control room').'"'.($this->assignedBy ? ', by '.$this->assignedBy : '').'.')
            ->action('Open the control room', route('control-rooms.show', $room ?? 0));
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $room = $this->alert->controlRoom()->withoutGlobalScopes()->first();

        return [
            'type' => 'alert_assigned',
            'title' => 'Alert assigned to you',
            'message' => '"'.$this->alert->title.'" in "'.data_get($room, 'name', '').'" is yours now.',
            'control_room_id' => data_get($room, 'id'),
            'alert_id' => $this->alert->id,
            'url' => $room !== null ? route('control-rooms.show', $room) : null,
        ];
    }
}
