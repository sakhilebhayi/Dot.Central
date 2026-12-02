<?php

namespace Tests\Feature;

use App\Models\ControlRoom;
use App\Models\Equipment;
use App\Models\MemoryOutboxRow;
use App\Models\User;
use App\Services\Lineup\LineupService;
use App\Support\PageTitle;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** EA-5: titles, live-region and polling markup, batched down state, outbox uniqueness and retention. */
class Ea5HardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_page_has_its_own_title(): void
    {
        $this->assertSame('Fleet board | Dot.Central', PageTitle::for('control-rooms.fleet'));
        $this->assertSame('Line-up | Dot.Central', PageTitle::for('shifts.lineup'));
        $this->assertSame('Something Else | Dot.Central', PageTitle::for('something-else.index'));
        $this->assertSame('Dot.Central', PageTitle::for(null));
        $this->assertSame('Mine | Dot.Central', PageTitle::for('dashboard', 'Mine'));

        $user = User::factory()->withPersonalTeam()->create();
        $this->actingAs($user)->get('/dashboard')->assertOk()->assertSee('<title>Overview | Dot.Central</title>', false);
    }

    public function test_the_boards_poll_only_while_visible_and_announce_politely(): void
    {
        $fleet = file_get_contents(resource_path('views/livewire/fleet-board.blade.php'));
        $this->assertStringContainsString('wire:poll.15s.visible', $fleet);
        $this->assertStringContainsString('aria-pressed=', $fleet);
        $this->assertStringContainsString('role="status" aria-live="polite"', $fleet);
        $this->assertStringContainsString('role="status" aria-live="polite" data-arrival-state', file_get_contents(resource_path('views/livewire/overview.blade.php')));
        $this->assertStringContainsString('aria-hidden="true">light_mode', file_get_contents(resource_path('views/layouts/app.blade.php')));
    }

    public function test_batched_down_state_matches_the_per_machine_answer(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $room = ControlRoom::factory()->for($user->currentTeam)->create();
        $units = collect([
            Equipment::factory()->for($room)->create(['name' => 'HT-01', 'mines_status' => 'active']),
            Equipment::factory()->for($room)->create(['name' => 'HT-02', 'mines_status' => 'offline']),
            Equipment::factory()->for($room)->create(['name' => 'HT-03', 'mines_status' => 'maintenance']),
        ]);
        $at = Carbon::now();
        $service = app(LineupService::class);

        $many = $service->downAtMany($units, $at);

        foreach ($units as $unit) {
            $this->assertSame($service->downAt($unit, $at)['cause'] ?? null, $many[$unit->id]['cause'] ?? null, $unit->name);
        }
        $this->assertNull($many[$units[0]->id]);
        $this->assertSame('Dot.Mines: offline', $many[$units[1]->id]['cause']);

        DB::enableQueryLog();
        $service->downAtMany($units, $at);
        $this->assertLessThanOrEqual(2, count(DB::getQueryLog()), 'two queries for the whole fleet, however many machines');
    }

    public function test_the_outbox_refuses_a_second_row_for_the_same_event(): void
    {
        $team = User::factory()->withPersonalTeam()->create()->currentTeam;
        MemoryOutboxRow::create(['team_id' => $team->id, 'stage' => 'observe', 'event_id' => 'evt-1', 'payload' => ['a' => 1]]);

        $this->expectException(UniqueConstraintViolationException::class);
        MemoryOutboxRow::create(['team_id' => $team->id, 'stage' => 'observe', 'event_id' => 'evt-1', 'payload' => ['a' => 2]]);
    }

    public function test_retention_reports_only_until_it_is_enabled_then_removes_old_read_notifications_only(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $row = fn (?string $readAt) => [
            'id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
            'data' => '{}', 'read_at' => $readAt, 'created_at' => now()->subYear(), 'updated_at' => now()->subYear(),
        ];
        DB::table('notifications')->insert([$row(now()->subDays(400)->toDateTimeString()), $row(now()->subDays(10)->toDateTimeString()), $row(null)]);

        $this->artisan('central:prune')->assertExitCode(0);
        $this->assertSame(3, DB::table('notifications')->count(), 'disabled: nothing is deleted');

        config(['retention.enabled' => true]);
        $this->artisan('central:prune', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame(3, DB::table('notifications')->count(), 'dry run: nothing is deleted');

        $this->artisan('central:prune')->assertExitCode(0);
        $this->assertSame(2, DB::table('notifications')->count(), 'only the old read one went; the recent read and the unread stay');
    }
}
