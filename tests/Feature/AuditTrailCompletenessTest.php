<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AuditEntry;
use App\Models\ControlRoom;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Jetstream\Events\TeamMemberAdded;
use Laravel\Jetstream\Events\TeamMemberRemoved;
use Tests\TestCase;

/** EA-3 (S-08): access changes are audited and the audit log cannot be rewritten. */
class AuditTrailCompletenessTest extends TestCase
{
    use RefreshDatabase;

    public function test_membership_room_assignment_agent_sign_in_and_refusals_are_recorded(): void
    {
        $admin = User::factory()->withPersonalTeam()->create();
        $team = $admin->currentTeam;
        $person = User::factory()->create();
        $team->users()->attach($person, ['role' => 'operator']);
        $room = ControlRoom::factory()->for($team)->create();

        event(new TeamMemberAdded($team, $person));
        event(new TeamMemberRemoved($team, $person)); // the event only; the membership row stays for the steps below
        $this->actingAs($admin)->post(route('control-rooms.members.store', $room), ['user_id' => $person->id]);
        $this->actingAs($admin)->delete(route('control-rooms.members.destroy', [$room, $person]));
        event(new Login('web', $admin, false));
        Agent::factory()->for($team)->create();

        $person->switchTeam($team);
        $this->actingAs($person->fresh())->get(route('agents.create'))->assertForbidden();

        $rows = AuditEntry::query()->get()->map(fn ($e) => $e->entity_type.':'.$e->action)->all();
        foreach (['team_membership:created', 'team_membership:deleted', 'control_room_member:created', 'control_room_member:deleted', 'session:login', Agent::class.':created', 'request:permission_denied'] as $expected) {
            $this->assertContains($expected, $rows, "{$expected} is audited");
        }
    }

    public function test_audit_rows_cannot_be_deleted_or_rewritten_even_by_a_raw_query(): void
    {
        $admin = User::factory()->withPersonalTeam()->create();
        $id = AuditEntry::query()->create(['occurred_at' => now(), 'entity_type' => 'x', 'action' => 'created', 'team_id' => $admin->currentTeam->id])->id;

        foreach ([
            fn () => DB::table('audit_log')->where('id', $id)->delete(),
            fn () => DB::table('audit_log')->where('id', $id)->update(['action' => 'approve']),
            fn () => DB::table('audit_log')->where('id', $id)->update(['team_id' => $admin->currentTeam->id + 1]),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('the audit row was changed');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        // Allowed: anonymising the address, and the foreign key cleared when what it points at is deleted.
        DB::table('audit_log')->where('id', $id)->update(['ip' => null]);
        $admin->currentTeam->users()->detach();
        DB::table('audit_log')->where('id', $id)->update(['team_id' => null]);
        $this->assertNull(DB::table('audit_log')->where('id', $id)->value('team_id'));

        // Rows past the three-year retention window may be pruned.
        $old = AuditEntry::query()->create(['occurred_at' => now()->subYears(4), 'entity_type' => 'x', 'action' => 'created'])->id;
        DB::table('audit_log')->where('id', $old)->delete();
        $this->assertNull(DB::table('audit_log')->find($old));
    }
}
