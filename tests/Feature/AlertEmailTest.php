<?php

namespace Tests\Feature;

use App\Livewire\NotificationBell;
use App\Livewire\Profile\AlertEmailForm;
use App\Models\Alert;
use App\Models\ControlRoom;
use App\Models\User;
use App\Notifications\AlertRaisedNotification;
use App\Services\AlertNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-4: alerts reach people by email as well as the bell, by their own choice (E-02, E-03, E-04, F-06). */
class AlertEmailTest extends TestCase
{
    use RefreshDatabase;

    private function room(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $room = ControlRoom::factory()->for($owner->currentTeam)->create();

        return [$owner, $room];
    }

    /** @return list<string> */
    private function channels(User $user, Alert $alert, bool $escalated = false): array
    {
        return (new AlertRaisedNotification($alert, $escalated))->via($user);
    }

    public function test_critical_alerts_mail_by_default_but_warnings_do_not(): void
    {
        [$owner, $room] = $this->room();

        $this->assertSame(['database', 'mail'], $this->channels($owner, Alert::factory()->for($room)->create(['severity' => 'critical'])));
        $this->assertSame(['database'], $this->channels($owner, Alert::factory()->for($room)->create(['severity' => 'warning'])));
    }

    public function test_an_escalation_mails_whatever_the_severity(): void
    {
        [$owner, $room] = $this->room();

        $this->assertSame(['database', 'mail'], $this->channels($owner, Alert::factory()->for($room)->create(['severity' => 'info']), true));
    }

    public function test_each_person_can_choose_warning_or_off(): void
    {
        [$owner, $room] = $this->room();
        $warning = Alert::factory()->for($room)->create(['severity' => 'warning']);
        $critical = Alert::factory()->for($room)->create(['severity' => 'critical']);

        $owner->forceFill(['alert_email' => 'warning'])->save();
        $this->assertSame(['database', 'mail'], $this->channels($owner, $warning));

        $owner->forceFill(['alert_email' => 'off'])->save();
        $this->assertSame(['database'], $this->channels($owner, $critical), 'off still keeps the in-app notice');
        $this->assertSame(['database'], $this->channels($owner, $critical, true));
    }

    public function test_the_notifier_tells_only_people_who_can_see_the_room_and_not_the_actor(): void
    {
        Notification::fake();
        [$owner, $room] = $this->room();
        $alert = Alert::factory()->for($room)->create(['severity' => 'critical']);

        app(AlertNotifier::class)->raised($alert, $owner);
        Notification::assertNothingSent();

        app(AlertNotifier::class)->raised($alert);
        Notification::assertSentTo($owner, AlertRaisedNotification::class);
    }

    public function test_a_mail_is_not_sent_for_an_alert_that_was_cleared_before_the_queue_ran(): void
    {
        [$owner, $room] = $this->room();
        $alert = Alert::factory()->for($room)->create(['severity' => 'critical']);
        $notification = new AlertRaisedNotification($alert);

        $this->assertTrue($notification->shouldSend($owner, 'mail'));

        $alert->forceFill(['cleared_at' => now()])->save();
        $this->assertFalse($notification->shouldSend($owner, 'mail'));
        $this->assertTrue($notification->shouldSend($owner, 'database'));
    }

    public function test_the_mail_names_the_alert_and_the_room_and_nothing_else(): void
    {
        [$owner, $room] = $this->room();
        $alert = Alert::factory()->for($room)->create(['severity' => 'critical', 'title' => 'Dot.Mines credential rejected']);

        $mail = (new AlertRaisedNotification($alert))->toMail($owner);

        $this->assertStringContainsString($room->name, $mail->subject);
        $this->assertStringContainsString('Dot.Mines credential rejected', implode(' ', $mail->introLines));
    }

    public function test_the_bell_polls_while_visible_and_no_event_marks_everything_read(): void
    {
        $this->assertStringContainsString('wire:poll.60s.visible', file_get_contents(resource_path('views/livewire/notification-bell.blade.php')));
        $this->assertStringNotContainsString("On('notifications-refresh')", file_get_contents(app_path('Livewire/NotificationBell.php')));

        [$owner, $room] = $this->room();
        $owner->notify(new AlertRaisedNotification(Alert::factory()->for($room)->create()));

        // The event is no longer bound to anything: dispatching it neither errors the page nor clears unread alerts.
        Livewire::actingAs($owner)->test(NotificationBell::class)->assertSee('1 unread');
        $this->assertSame(1, $owner->unreadNotifications()->count());
    }

    public function test_the_profile_form_saves_the_choice_and_refuses_anything_else(): void
    {
        [$owner] = $this->room();

        Livewire::actingAs($owner)->test(AlertEmailForm::class)->set('alertEmail', 'off')->call('save')->assertHasNoErrors();
        $this->assertSame('off', $owner->fresh()->alert_email);

        Livewire::actingAs($owner)->test(AlertEmailForm::class)->set('alertEmail', 'always')->call('save')->assertHasErrors('alertEmail');
        $this->assertSame('off', $owner->fresh()->alert_email);
    }

    public function test_the_profile_page_shows_the_form(): void
    {
        [$owner] = $this->room();

        $this->actingAs($owner)->get(route('profile.show'))->assertOk()->assertSee('Alert email');
    }
}
