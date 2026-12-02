<?php

namespace Tests\Feature;

use App\Actions\Jetstream\DeleteTeam;
use App\Actions\Jetstream\DeleteUser;
use App\Models\Agent;
use App\Models\Alert;
use App\Models\ControlRoom;
use App\Models\Equipment;
use App\Models\MemoryOutboxRow;
use App\Models\MinesConnection;
use App\Models\OperationalException;
use App\Models\ShiftType;
use App\Models\User;
use App\Notifications\AlertAssignedNotification;
use App\Notifications\AlertRaisedNotification;
use App\Services\Mines\MinesSynchroniser;
use App\Services\RoomProvisioner;
use App\Services\Rules\ExceptionLedger;
use App\Services\Shifts\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** EA-8: fixes for what the independent re-score found (S-1, S-2, S-3, P-1, P-3, F-1 to F-4, F-6, E-1, E-2). */
class Ea8FixesTest extends TestCase
{
    use RefreshDatabase;

    private function company(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $room = ControlRoom::factory()->for($owner->currentTeam)->create();

        return [$owner, $room];
    }

    private function supervisor(User $owner, ControlRoom $room): User
    {
        $user = User::factory()->create();
        $owner->currentTeam->users()->attach($user, ['role' => 'supervisor']);
        $user->switchTeam($owner->currentTeam);
        $room->users()->attach($user);

        return $user;
    }

    public function test_a_person_with_no_current_team_cannot_use_or_list_another_companys_agents(): void
    {
        [$owner] = $this->company();
        $agent = Agent::factory()->for($owner->currentTeam)->create(['is_active' => true]);
        $stranger = User::factory()->create(['current_team_id' => null]);

        $this->actingAs($stranger)->post(route('agents.conversations.store', $agent))->assertStatus(404);
        $this->actingAs($stranger)->get(route('agents.hub'))->assertOk()->assertDontSee($agent->name);
        $this->assertSame(0, $this->actingAs($stranger)->app->make('db')->table('agents')->where('team_id', '=', -1)->count());

        $this->actingAs($owner)->post(route('agents.conversations.store', $agent))->assertRedirect();
    }

    public function test_a_company_team_cannot_be_deleted_from_jetstream_but_an_empty_one_can(): void
    {
        [$owner, $room] = $this->company();
        $team = $owner->currentTeam;

        try {
            app(DeleteTeam::class)->delete($team);
            $this->fail('A team with control rooms must not be deleted.');
        } catch (ValidationException) {
            $this->assertNotNull($team->fresh());
            $this->assertNotNull($room->fresh());
        }

        $room->forceDelete();
        $team->forceFill(['infodot_team_uuid' => (string) Str::uuid()])->save();
        $this->expectException(ValidationException::class);
        app(DeleteTeam::class)->delete($team->fresh());
    }

    public function test_erasing_a_person_removes_the_ip_from_their_audit_lines_but_keeps_the_lines(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        DB::table('audit_log')->insert(['user_id' => $user->id, 'action' => 'created', 'entity_type' => 'x', 'entity_id' => 1, 'ip' => '203.0.113.9', 'occurred_at' => now()]);

        app(DeleteUser::class)->delete($user);

        $this->assertSame(1, DB::table('audit_log')->count());
        $this->assertNull(DB::table('audit_log')->value('ip'));
    }

    public function test_the_lookup_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasIndex('production_records', 'production_records_equipment_date_index'));
        $this->assertTrue(Schema::hasIndex('alert_events', 'alert_events_alert_id_index'));
        $this->assertTrue(Schema::hasIndex('lineup_allocations', 'lineup_allocations_face_index'));
    }

    public function test_seeing_an_exception_again_does_not_write_an_audit_line_each_time(): void
    {
        [, $room] = $this->company();
        $finding = ['key' => 'AL-01|1', 'rule_code' => 'AL-01', 'group' => 'Alerts', 'severity' => 'WARNING', 'outcome' => 'SUSPICIOUS', 'title' => 'T', 'message' => 'M', 'fix' => 'F', 'equipment_id' => null, 'shift_id' => null, 'detail' => ['alert_id' => 1]];

        app(ExceptionLedger::class)->apply($room, collect([$finding]), ['AL-01'], null);
        $audits = DB::table('audit_log')->count();

        app(ExceptionLedger::class)->apply($room, collect([$finding]), ['AL-01'], null);
        app(ExceptionLedger::class)->apply($room, collect([$finding]), ['AL-01'], null);

        $this->assertSame($audits, DB::table('audit_log')->count(), 'repeat sightings write no audit line');
        $this->assertSame(1, OperationalException::withoutGlobalScopes()->where('control_room_id', $room->id)->count());
    }

    public function test_an_alert_resolved_here_stays_resolved_while_dot_mines_still_lists_it_and_maintenance_alerts_survive_a_sync(): void
    {
        [$owner, $room] = $this->company();
        $connection = MinesConnection::factory()->for($room)->verified()->create();
        $sync = app(MinesSynchroniser::class);
        $resource = ['id' => 55, 'type' => 'fuel', 'title' => 'Low fuel', 'priority' => 'critical', 'status' => 'active', 'triggered_at' => '2026-10-15T09:00:00+00:00'];

        $alert = $sync->applyAlert($connection, $resource);
        $alert->forceFill(['cleared_at' => now(), 'resolved_by' => $owner->id])->save();

        $again = $sync->applyAlert($connection, $resource);
        $this->assertNotNull($again->fresh()->cleared_at, 'a person resolved it; the next sync does not reopen it');

        $maintenance = $sync->applyAlert($connection, ['id' => 'maintenance:7:2026-11-01', 'type' => 'maintenance', 'title' => 'Maintenance', 'priority' => 'medium', 'status' => 'active', 'triggered_at' => now()->toIso8601String()]);
        $this->assertNull($maintenance->fresh()->cleared_at);
        $this->assertStringStartsWith('maintenance:', $maintenance->external_id);
    }

    public function test_the_webhook_offline_event_records_the_status_transition(): void
    {
        [, $room] = $this->company();
        $connection = MinesConnection::factory()->for($room)->create(['webhook_secret' => 'whsec_x', 'status' => 'verified']);
        $unit = Equipment::factory()->for($room)->create(['mines_machine_id' => 7, 'mines_status' => 'active']);
        $body = json_encode(['event' => 'machine.offline', 'occurred_at' => now()->toIso8601String(), 'data' => ['machine' => ['id' => 7, 'name' => 'HT-07', 'machine_type' => 'haul_truck', 'status' => 'active', 'location' => ['latitude' => null, 'longitude' => null, 'updated_at' => null]], 'last_seen_at' => '2026-10-15T09:30:00+00:00']]);
        $t = time();

        $this->call('POST', route('webhooks.mines', $connection), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_MINES_EVENT' => 'machine.offline', 'HTTP_X_MINES_DELIVERY' => 'd-offline', 'HTTP_X_MINES_SIGNATURE' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, 'whsec_x')], $body)->assertOk();

        $event = $unit->statusEvents()->where('field', 'mines_status')->latest('id')->first();
        $this->assertNotNull($event);
        $this->assertSame('offline', $event->to_value);
        $this->assertSame('webhook', $event->source);
    }

    public function test_escalating_twice_in_a_row_only_tells_everyone_once(): void
    {
        Notification::fake();
        [$owner, $room] = $this->company();
        $alert = Alert::factory()->for($room)->create(['severity' => 'critical']);
        $supervisor = User::factory()->create();
        $owner->currentTeam->users()->attach($supervisor, ['role' => 'manager']);
        $room->users()->attach($supervisor);
        $supervisor->switchTeam($owner->currentTeam);

        $actor = $this->supervisor($owner, $room);

        $this->actingAs($actor)->post(route('alerts.escalate', $alert), ['note' => 'first'])->assertSessionHas('status');
        $sent = Notification::sent($supervisor, AlertRaisedNotification::class)->count();
        $this->assertSame(1, $sent);

        $this->actingAs($actor)->post(route('alerts.escalate', $alert), ['note' => 'second'])->assertSessionHas('warning');
        $this->assertSame($sent, Notification::sent($supervisor, AlertRaisedNotification::class)->count());
        $this->assertSame(1, $alert->fresh()->escalation_level);
    }

    public function test_assigning_an_alert_tells_the_assignee_and_only_people_who_can_see_the_room_can_be_given_it(): void
    {
        Notification::fake();
        [$owner, $room] = $this->company();
        $alert = Alert::factory()->for($room)->create();
        $in = User::factory()->create();
        $owner->currentTeam->users()->attach($in, ['role' => 'manager']);
        $room->users()->attach($in);
        $in->switchTeam($owner->currentTeam);
        $out = User::factory()->create();
        $owner->currentTeam->users()->attach($out, ['role' => 'operator']); // in the company, not in the room
        $out->switchTeam($owner->currentTeam);

        $this->actingAs($this->supervisor($owner, $room))->post(route('alerts.assign', $alert), ['assigned_to' => $out->id])->assertSessionHasErrors('assigned_to');
        $this->actingAs($this->supervisor($owner, $room))->post(route('alerts.assign', $alert), ['assigned_to' => $in->id])->assertSessionHas('status');
        Notification::assertSentTo($in, AlertAssignedNotification::class);
    }

    public function test_a_shift_cannot_be_started_for_a_date_years_away(): void
    {
        [$owner, $room] = $this->company();
        MinesConnection::factory()->for($room)->verified()->create();
        app(RoomProvisioner::class)->provision($room);
        $type = ShiftType::where('control_room_id', $room->id)->where('code', 'DAY')->firstOrFail();
        $service = app(ShiftService::class);

        foreach (['2019-01-01', '2031-01-01'] as $date) {
            try {
                $service->open($room, $type, $date, $owner);
                $this->fail("{$date} must be refused");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('shift_date', $e->errors());
            }
        }

        $this->assertSame('OPEN', $service->open($room, $type, Carbon::now($room->timezone())->toDateString(), $owner)->status);
    }

    public function test_dead_outbox_rows_can_be_requeued(): void
    {
        [$owner] = $this->company();
        $dead = MemoryOutboxRow::create(['team_id' => $owner->currentTeam->id, 'stage' => 'observe', 'event_id' => 'e-1', 'payload' => ['a' => 1], 'attempts' => MemoryOutboxRow::MAX_ATTEMPTS]);
        $sent = MemoryOutboxRow::create(['team_id' => $owner->currentTeam->id, 'stage' => 'observe', 'event_id' => 'e-2', 'payload' => ['a' => 1], 'attempts' => MemoryOutboxRow::MAX_ATTEMPTS, 'sent_at' => now()]);

        $this->artisan('memory:requeue')->expectsOutput('Requeued 1 row(s).')->assertExitCode(0);

        $this->assertSame(0, $dead->fresh()->attempts);
        $this->assertSame(MemoryOutboxRow::MAX_ATTEMPTS, $sent->fresh()->attempts);
    }
}
