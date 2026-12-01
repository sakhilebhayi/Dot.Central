<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\ControlRoom;
use App\Models\Team;
use App\Models\User;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * EA-3 (S-01): a person removed from the company at InfoDot loses their Central access on their next request, not
 * never. The membership answer comes from InfoDot's company read endpoint with `member={uuid}` (Dot.Sheet R-1).
 */
class InfoDotMembershipFollowTest extends TestCase
{
    use RefreshDatabase;

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();

        config(['ecosystem.infodot' => [
            'redeem_url' => 'https://infodot.test/api/ecosystem/redeem', 'platform' => 'central', 'secret' => Str::random(40),
            'timeout' => 2, 'provision' => true, 'entitlement_check' => true,
        ]]);
    }

    /** @param  array{role: string}|null|false  $member  false = InfoDot leaves `member` out (an older InfoDot) */
    private function infodotSays(array|null|false $member, int $status = 200): void
    {
        $body = [
            'contract' => 2, 'platform' => 'central',
            'company' => ['uuid' => self::ACME, 'personal' => false],
            'platforms' => [['key' => 'central', 'name' => 'Dot.Central', 'status' => 'active', 'entitled' => true, 'is_core' => false]],
        ];
        if ($member !== false) {
            $body['member'] = $member;
        }

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://infodot.test/api/ecosystem/companies/*' => Http::response($body, $status)]);
    }

    /** @return array{0: User, 1: Team, 2: ControlRoom} */
    private function memberOfAcme(string $role = 'operator'): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme Ltd', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $room = ControlRoom::factory()->create(['team_id' => $team->id]);

        $person = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $team->users()->attach($person->id, ['role' => $role]);
        $person->controlRooms()->attach($room->id);
        $person->forceFill(['current_team_id' => $team->id])->save();

        return [$person->fresh(), $team, $room];
    }

    public function test_a_person_infodot_no_longer_lists_is_removed_from_the_company_and_its_rooms_and_refused(): void
    {
        [$person, $team, $room] = $this->memberOfAcme();
        $this->infodotSays(null);

        $this->actingAs($person)->get('/dashboard')->assertForbidden()->assertSee('no longer a member');

        $person->refresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertFalse($person->controlRooms()->whereKey($room->id)->exists());
        $this->assertNotSame($team->id, $person->current_team_id);

        $entry = AuditEntry::query()->where('entity_type', 'team_membership')->sole();
        $this->assertSame('deleted', $entry->action);
        $this->assertSame($team->id, $entry->team_id);
        $this->assertTrue($entry->automatic);
    }

    public function test_the_role_follows_infodot_and_the_change_is_audited(): void
    {
        [$person, $team] = $this->memberOfAcme(Role::Operator->value);
        $this->infodotSays(['role' => 'viewer']);

        $this->actingAs($person)->get('/dashboard')->assertOk();

        $this->assertSame(Role::Manager->value, $team->users()->whereKey($person->id)->first()->membership->role);
        $this->assertSame(1, AuditEntry::query()->where('entity_type', 'team_membership')->where('action', 'updated')->count());
    }

    /** @return array<string, array{0: array{role: string}|null|false, 1: int}> */
    public static function unclearAnswers(): array
    {
        return ['older InfoDot (no member key)' => [false, 200], 'InfoDot error' => [null, 500], 'secret refused' => [['role' => 'admin'], 401]];
    }

    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_never_removes_anyone(array|null|false $member, int $status): void
    {
        [$person, $team] = $this->memberOfAcme();
        $this->infodotSays($member, $status);

        $this->actingAs($person)->get('/dashboard')->assertOk();
        $this->assertTrue($person->fresh()->belongsToTeam($team));
    }

    public function test_the_local_owner_is_refused_but_never_detached(): void
    {
        $owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme Ltd', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $owner->forceFill(['current_team_id' => $team->id])->save();
        $this->infodotSays(null);

        $this->actingAs($owner->fresh())->get('/dashboard')->assertForbidden();
        $this->assertSame($owner->id, $team->fresh()->user_id);
    }

    public function test_the_answer_is_cached_for_a_minute(): void
    {
        [$person] = $this->memberOfAcme();
        $this->infodotSays(['role' => 'editor']);

        $this->actingAs($person)->get('/dashboard')->assertOk();
        $this->actingAs($person)->get('/dashboard')->assertOk();

        Http::assertSentCount(2); // one entitlement read + one membership read, each cached
    }
}
