<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\ControlRoom;
use App\Models\Equipment;
use App\Models\MinesConnection;
use App\Models\OperationalException;
use App\Models\Operator;
use App\Models\OperatorSession;
use App\Models\Shift;
use App\Models\ShiftHandover;
use App\Models\ShiftOperatorAssignment;
use App\Models\ShiftType;
use App\Models\StaleSessionProposal;
use App\Models\User;
use App\Services\AlertWorkflow;
use App\Services\Lineup\LineupService;
use App\Services\RoomProvisioner;
use App\Services\Rules\ExceptionService;
use App\Services\Shifts\ShiftBlockers;
use App\Services\Shifts\ShiftService;
use App\Support\RoleClass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Two people have the same page open and both press a button: the second one's page shows what was true a moment ago.
 * tests/Fixtures/central-race.php does the same with six real processes.
 */
class SameMomentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private ControlRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->withPersonalTeam()->create();
        $this->room = ControlRoom::factory()->for($this->user->currentTeam)->create();
        MinesConnection::factory()->for($this->room)->verified()->create();
        app(RoomProvisioner::class)->provision($this->room);
    }

    private function shift(): Shift
    {
        return Shift::factory()->for($this->room)->for(ShiftType::where('control_room_id', $this->room->id)->firstOrFail(), 'shiftType')
            ->create(['shift_date' => now()->toDateString(), 'starts_at' => now()->subHours(3), 'ends_at' => now()->addHours(9), 'status' => 'OPEN']);
    }

    private function refused(callable $second): void
    {
        try {
            $second();
        } catch (ValidationException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The second one was not told that it had already been done.');
    }

    private function audited(string $type, int $id, string $action): int
    {
        return DB::table('audit_log')->where(['entity_type' => $type, 'entity_id' => $id, 'action' => $action])->count();
    }

    public function test_a_shift_that_was_closed_is_not_closed_again_from_a_page_opened_before(): void
    {
        $shifts = app(ShiftService::class);
        [$first, $second] = [$this->shift(), Shift::firstOrFail()];

        $shifts->close($first, 'The first notes', $this->user);
        $this->refused(fn () => $shifts->close($second, 'Other notes', $this->user));

        $this->assertSame('The first notes', ShiftHandover::where('shift_id', $first->id)->value('notes'));
    }

    public function test_what_the_rules_raise_while_a_shift_is_refused_to_close_stays(): void
    {
        $shift = $this->shift();
        $this->app->bind(ShiftBlockers::class, fn (): ShiftBlockers => new class implements ShiftBlockers
        {
            public function blocking(Shift $shift): Collection
            {
                OperationalException::factory()->create(['control_room_id' => $shift->control_room_id, 'shift_id' => $shift->id]);

                return collect([['code' => 'TEL-01', 'title' => 'Silent']]);
            }
        });

        $this->refused(fn () => app(ShiftService::class)->close($shift, null, $this->user));

        $this->assertSame('OPEN', $shift->fresh()->status);
        $this->assertSame(1, OperationalException::where('shift_id', $shift->id)->count(), 'there is something to explain');
    }

    public function test_a_shift_reopened_a_moment_ago_is_not_approved(): void
    {
        $shifts = app(ShiftService::class);
        $shift = $this->shift();
        $shifts->close($shift, null, $this->user);
        [$first, $second] = [$shift->fresh(), $shift->fresh()];

        $shifts->reopen($first, $this->user, 'Look again');
        $this->refused(fn () => $shifts->approve($second, $this->user, null));

        $this->assertSame('REOPENED', $shift->fresh()->status);
    }

    public function test_a_handover_is_acknowledged_once(): void
    {
        $shifts = app(ShiftService::class);
        $shifts->close($this->shift(), null, $this->user);
        [$first, $second] = [ShiftHandover::firstOrFail(), ShiftHandover::firstOrFail()];

        $shifts->acknowledge($first, $this->user);
        $shifts->acknowledge($second, $this->user);

        $this->assertSame(1, $this->audited(ShiftHandover::class, $first->id, 'ack'));
    }

    public function test_a_line_up_page_opened_before_the_shift_closed_changes_nothing(): void
    {
        $page = $this->shift();
        app(ShiftService::class)->close($page->fresh(), null, $this->user);

        $this->refused(fn () => app(LineupService::class)->addFace($page, ['location' => 'default:Loading area 1', 'kind' => 'LOADING', 'material' => 'Coal'], $this->user));

        $this->assertSame(0, DB::table('lineup_faces')->count());
    }

    public function test_one_operator_is_not_put_on_two_machines_and_a_line_up_counts_every_confirmation(): void
    {
        $lineup = app(LineupService::class);
        $page = $this->shift();
        $units = Equipment::factory()->count(2)->for($this->room)->create(['role_class' => RoleClass::HAUL, 'mines_status' => 'active']);
        $operator = Operator::factory()->for($this->room)->create();

        $lineup->assignOperator($page->fresh(), $units[0], $operator, $this->user);
        $this->refused(fn () => $lineup->assignOperator($page, $units[1], $operator, $this->user));
        $this->assertSame(1, ShiftOperatorAssignment::where('operator_id', $operator->id)->whereNull('to_at')->count());

        $lineup->addFace($page->fresh(), ['location' => 'default:Loading area 1', 'kind' => 'LOADING', 'material' => 'Coal'], $this->user);
        $lineup->confirm($page->fresh(), $this->user);
        $this->assertSame(2, $lineup->confirm($page, $this->user)->version);
    }

    public function test_an_exception_approved_a_moment_ago_is_not_rejected(): void
    {
        $service = app(ExceptionService::class);
        $first = OperationalException::factory()->for($this->room)->create();
        $second = $first->fresh();

        $service->decide($first, $this->user, 'APPROVED', null);
        $this->refused(fn () => $service->decide($second, $this->user, 'REJECTED', 'No'));

        $this->assertSame('APPROVED', $first->fresh()->status);
        $this->assertSame(1, $first->events()->count());
    }

    public function test_an_alert_is_acknowledged_escalated_and_resolved_once(): void
    {
        $workflow = app(AlertWorkflow::class);
        $first = Alert::factory()->for($this->room)->create();
        [$acknowledges, $escalates, $resolves] = [$first->fresh(), $first->fresh(), $first->fresh()];

        $workflow->acknowledge($first, $this->user, false);
        $workflow->acknowledge($acknowledges, $this->user, false);
        $this->assertTrue($workflow->escalate($first, $this->user, 'Look'));
        $this->assertFalse($workflow->escalate($escalates, $this->user, 'Look'));
        $workflow->resolve($first, $this->user, 'Done', false);
        $workflow->resolve($resolves, $this->user, 'Done too', false);

        $this->assertSame(['acknowledged', 'escalated', 'resolved'], $first->events()->orderBy('id')->pluck('action')->all());
        $this->assertSame('Done', $first->fresh()->resolution_note);
    }

    public function test_a_session_is_not_ended_after_somebody_dismissed_the_proposal(): void
    {
        $session = OperatorSession::factory()->for($this->room)->create(['ended_at' => null]);
        $proposal = StaleSessionProposal::factory()->create(['operator_session_id' => $session->id, 'control_room_id' => $this->room->id]);
        // The proposal the page holds is read, and settled by someone else just before the answer is saved.
        StaleSessionProposal::retrieved(function (StaleSessionProposal $read) use (&$settled): void {
            if (! $settled) {
                $settled = true;
                DB::table('stale_session_proposals')->where('id', $read->id)->update(['status' => 'dismissed']);
            }
        });

        $supervisor = User::factory()->create();
        $this->user->currentTeam->users()->attach($supervisor, ['role' => 'supervisor']);
        $supervisor->switchTeam($this->user->currentTeam);
        $this->room->users()->attach($supervisor);
        $this->actingAs($supervisor)->patch(route('stale-session-proposals.end', $proposal))->assertRedirect();

        $this->assertNull($session->fresh()->ended_at);
        $this->assertSame('dismissed', $proposal->fresh()->status);
    }

    public function test_two_people_adding_the_same_code_get_an_answer_in_plain_words(): void
    {
        ShiftType::creating(function (ShiftType $type): void {
            DB::table('shift_types')->insert(['control_room_id' => $type->control_room_id, 'code' => $type->code, 'name' => 'Theirs', 'starts_at' => '08:00', 'ends_at' => '12:00', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->actingAs($this->user)->from('/')->post(route('control-rooms.admin.shift-types', $this->room), ['code' => 'EXTRA', 'name' => 'Mine', 'starts_at' => '08:00', 'ends_at' => '12:00'])
            ->assertRedirect('/')->assertSessionHasErrors('code');
    }
}
