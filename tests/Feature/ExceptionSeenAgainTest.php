<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\ControlRoom;
use App\Models\OperationalException;
use App\Models\User;
use App\Services\Rules\ExceptionLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The rules run every five minutes. A message that only says how long ago something was does not belong in the audit log each time. */
class ExceptionSeenAgainTest extends TestCase
{
    use RefreshDatabase;

    private ControlRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->room = ControlRoom::factory()->for(User::factory()->withPersonalTeam()->create()->currentTeam)->create();
    }

    /** @param array<string, mixed> $changed */
    private function find(string $code, string $message, array $changed = []): OperationalException
    {
        app(ExceptionLedger::class)->apply($this->room, collect([$changed + [
            'key' => $code.':1', 'rule_code' => $code, 'group' => 'Telemetry', 'severity' => 'CRITICAL', 'outcome' => 'MISSING', 'title' => 'HT-07', 'message' => $message,
        ]]), [$code], null);

        return OperationalException::withoutGlobalScopes()->where('key', $code.':1')->firstOrFail();
    }

    private function history(OperationalException $exception): int
    {
        return AuditEntry::query()->where('entity_type', OperationalException::class)->where('entity_id', $exception->id)->count();
    }

    #[DataProvider('messagesThatTellTheTime')]
    public function test_time_passing_is_shown_but_not_written_to_the_audit_log(string $code, string $before, string $after): void
    {
        $exception = $this->find($code, $before);
        $this->assertSame(1, $this->history($exception));

        $this->travel(5)->minutes();
        $again = $this->find($code, $after);

        $this->assertSame($after, $again->message);
        $this->assertEqualsWithDelta(now()->timestamp, $again->last_seen_at->timestamp, 1);
        $this->assertSame(1, $this->history($exception));
    }

    /** @return array<string, array{string, string, string}> */
    public static function messagesThatTellTheTime(): array
    {
        return [
            'no telemetry' => ['TEL-01', 'HT-07 last reported 55 min ago, beyond four times the provider cadence (60 s).', 'HT-07 last reported 1.1 h ago, beyond four times the provider cadence (60 s).'],
            'old telemetry' => ['TEL-02', 'Last report 3.2 h ago; the last known state (active) is shown dimmed.', 'Last report 3.3 h ago; the last known state (active) is shown dimmed.'],
            'alert nobody acknowledged' => ['AL-01', 'Raised 55 minutes ago and nobody has acknowledged it.', 'Raised 1 hour ago and nobody has acknowledged it.'],
        ];
    }

    #[DataProvider('messagesThatTellMore')]
    public function test_any_other_change_in_the_message_is_still_written(string $code, string $before, string $after): void
    {
        $exception = $this->find($code, $before);
        $again = $this->find($code, $after);

        $this->assertSame($after, $again->message);
        $this->assertSame(2, $this->history($exception));
    }

    /** @return array<string, array{string, string, string}> */
    public static function messagesThatTellMore(): array
    {
        return [
            'an engine reading' => ['EQ-02', 'Opening 120 h, closing 118 h.', 'Opening 120 h, closing 110 h.'],
            'the state of the machine' => ['TEL-02', 'Last report 3.2 h ago; the last known state (active) is shown dimmed.', 'Last report 3.3 h ago; the last known state (offline) is shown dimmed.'],
            'its first report' => ['TEL-01', 'HT-07 has never reported to Dot.Mines.', 'HT-07 last reported 55 min ago, beyond four times the provider cadence (60 s).'],
        ];
    }

    public function test_anything_else_that_changes_with_the_time_is_still_written(): void
    {
        $exception = $this->find('TEL-01', 'Last reading 55 min ago.');
        $this->find('TEL-01', 'Last reading 60 min ago.', ['severity' => 'WARNING']);
        $this->assertSame(2, $this->history($exception));

        app(ExceptionLedger::class)->apply($this->room, collect(), ['TEL-01'], null);
        $this->assertSame(3, $this->history($exception));

        $this->find('TEL-01', 'Last reading 65 min ago.');
        $this->assertSame(4, $this->history($exception));
        $this->assertSame('OPEN', $exception->fresh()->status);
    }
}
