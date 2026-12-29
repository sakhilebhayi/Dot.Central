<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\ApplyInfoDotMembership;
use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Listeners\ApplyConnectEvent;
use App\Models\AuditEntry;
use App\Models\ControlRoom;
use App\Models\Team;
use App\Models\User;
use App\Sso\CentralProvisioner;
use App\Support\Role;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HubRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Central follow InfoDot while they work, and
 * InfoDot's changes arrive as events that make this app ask InfoDot again. Joining goes through the sync the older
 * sign-in uses (SyncTeamsFromInfoDot); leaving goes through ApplyInfoDotMembership, the removal the company check has
 * used since EA-3 (team, control rooms, current team, audit entry), so a company is left exactly one way. The public
 * pages, the webhook, the Guardian report, the probes and the API never follow. With Connect off (the default) nothing
 * is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $user;

    /**
     * What InfoDot's membership question answers per company: a role, null (not a member), or absent (no clear answer).
     *
     * @var array<string, array{role: string}|null>
     */
    private array $members = [];

    /** How often the membership question was asked. */
    private int $membershipQuestions = 0;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            // The older company check is not what is tested here (one test switches it on to show the two together).
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'central',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'central',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();
        // InfoDot's membership question (CompanyMembership), answered from $this->members.
        Http::fake(function (HubRequest $request) {
            if (preg_match('#^https://infodot\.test/api/ecosystem/companies/([^/]+)/platforms#', $request->url(), $m) !== 1) {
                return null;
            }

            $this->membershipQuestions++;
            $company = rawurldecode($m[1]);

            if (! array_key_exists($company, $this->members)) {
                return Http::response('', 503);
            }

            return Http::response([
                'contract' => 2, 'platform' => 'central', 'company' => ['uuid' => $company, 'personal' => false],
                'platforms' => [['key' => 'central', 'name' => 'Dot.Central', 'status' => 'active', 'entitled' => true, 'is_core' => false]],
                'member' => $this->members[$company],
            ]);
        });
        // Anything else this app asks gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = str_replace('`', '"', $query->sql);
            }
        });

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON])->fresh();
        // As after any first page: the person's own workspace is the one open.
        $this->user->switchTeam($this->user->personalTeam());
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function listed(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about the person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active'): void
    {
        $this->hub->people[self::PERSON] = [
            'contract' => 1,
            'platform' => 'central',
            'person' => ['uuid' => self::PERSON, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    /** InfoDot no longer lists the person anywhere, and its membership question says so for $company too. */
    private function infodotRemovesThePersonFrom(string $company): void
    {
        $this->infodotSays([]);
        $this->members[$company] = null;
    }

    private function open(): TestResponse
    {
        return $this->signedIn()->get(route('dashboard'));
    }

    /**
     * The person's browser session, for one request. A test keeps one application for all its requests, and the
     * guards would otherwise hand a later request the person as an earlier one left them; a real request starts new,
     * with the session guard.
     */
    private function signedIn(): static
    {
        Auth::forgetGuards();

        return $this->actingAs($this->user->fresh(), 'web');
    }

    /** A company that exists here without the person, with one control room. */
    private function company(string $uuid, string $name): Team
    {
        $creator = User::factory()->withPersonalTeam()->create();
        $team = Team::forceCreate(['user_id' => $creator->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        ControlRoom::factory()->create(['team_id' => $team->id]);

        return $team;
    }

    /** A company created here by someone else, with the person in it and in its control room; $working makes it their current team. */
    private function memberOf(string $uuid, string $name, string $role = 'operator', bool $working = false): Team
    {
        $team = $this->company($uuid, $name);
        $team->users()->attach($this->user->id, ['role' => $role]);
        $this->user->controlRooms()->attach($this->room($team)->id);

        if ($working) {
            $this->user->forceFill(['current_team_id' => $team->id])->save();
        }

        return $team;
    }

    private function room(Team $team): ControlRoom
    {
        return ControlRoom::withoutGlobalScopes()->where('team_id', $team->id)->firstOrFail();
    }

    private function role(Team $team): ?string
    {
        return DB::table('team_user')->where('team_id', $team->id)->where('user_id', $this->user->id)->value('role');
    }

    private function inRoom(Team $team): bool
    {
        return DB::table('control_room_user')->where('control_room_id', $this->room($team)->id)->where('user_id', $this->user->id)->exists();
    }

    /** The audit entries for a membership taken away. */
    private function removalsAudited(): int
    {
        return AuditEntry::query()->where('entity_type', 'team_membership')->where('action', 'deleted')->count();
    }

    /**
     * The company's own records as they are now. Rows are sorted by their content, not by a column a table may not have.
     *
     * @return array<string, string>
     */
    private function companyAsItIs(): array
    {
        $state = [];

        foreach (['teams', 'control_rooms', 'shifts', 'alerts', 'equipment', 'mines_connections', 'agents'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => (string) json_encode($row))->sort()->values()->all();
            $state[$table] = hash('sha256', (string) json_encode($rows));
        }

        return $state;
    }

    /** The snapshot of one Livewire component on a page, as the browser holds it. */
    private function snapshot(TestResponse $page, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $all);

        foreach ($all[1] as $candidate) {
            $decoded = html_entity_decode($candidate, ENT_QUOTES);

            if ((json_decode($decoded, true)['memo']['name'] ?? null) === $component) {
                return $decoded;
            }
        }

        $this->fail("the $component component is not on the page");
    }

    /** The bell in the header of every signed-in page, as the browser holds it. */
    private function bell(): string
    {
        return $this->snapshot($this->open()->assertOk(), 'notification-bell');
    }

    /**
     * A real Livewire update request (the test harness skips persistent middleware): the bell doing $calls. No call
     * at all is what the bell's own 60-second timer sends.
     *
     * @param  list<string>  $calls
     */
    private function press(string $snapshot, array $calls = ['markAllAsRead']): TestResponse
    {
        $this->signedIn();

        return $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => array_map(fn (string $method) => ['path' => '', 'method' => $method, 'params' => []], $calls),
        ]]], ['X-Livewire' => 'true']);
    }

    /**
     * Every Dot Connect cache key read or written while $work ran.
     *
     * @return list<string>
     */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        $note = function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        };
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], $note);
        $work();

        return $keys;
    }

    /** @param  array<string, mixed>  $data */
    private function deliver(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'central']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> the statements that removed a membership row (team or control room) while $work ran */
    private function membershipRemovals(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return array_values(array_filter($this->writes, fn (string $sql) => preg_match('/^\s*delete from "(team_user|control_room_user)"/i', $sql) === 1));
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_central_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('central', $own['platform']);
        $this->assertSame((require config_path('ecosystem.php'))['infodot']['platform'], $own['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_with_connect_off_no_connect_cache_key_is_touched_and_infodot_is_never_asked_on_a_page_a_livewire_update_or_a_guest_page(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme', working: true);
        $this->infodotRemovesThePersonFrom(self::ACME);

        $keys = $this->connectCacheKeys(function (): void {
            // A signed-in page, a Livewire update from it (an action, then the page's own timer), and Jetstream's own page.
            $bell = $this->bell();
            $this->press($bell)->assertOk()->assertJsonStructure(['components']);
            $this->press($bell, [])->assertOk();
            $this->signedIn()->get(route('profile.show'))->assertOk();

            // Guest pages.
            Auth::forgetGuards();
            $this->app['auth']->guard('web')->logout();
            $this->flushSession();
            $this->get('/')->assertOk();
            $this->get(route('login'))->assertOk();
            $this->get(route('terms.show'))->assertOk();
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame(0, $this->membershipQuestions);
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertSame('operator', $this->role($team));
        $this->assertTrue($this->inRoom($team));
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
        $this->assertFalse(Cache::has(FollowInfoDotContext::appliedKey($this->user)));
        $this->assertFalse(Cache::has(FollowBusinessContext::unreachableKey($this->user)));
    }

    public function test_with_connect_off_the_older_company_check_behaves_exactly_as_before(): void
    {
        config(['dotconnect.enabled' => false, 'ecosystem.infodot.entitlement_check' => true]);
        $team = $this->memberOf(self::ACME, 'Acme', working: true);
        $this->members[self::ACME] = null;

        $keys = $this->connectCacheKeys(fn () => $this->open()->assertForbidden()->assertSee('no longer a member'));

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertNull($this->role($team));
        $this->assertSame(1, $this->removalsAudited());
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->company(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')], self::ACME);
        $before = $this->user->current_team_id;

        $keys = $this->connectCacheKeys(fn () => app(CentralProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]));

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertNull($this->role($team));
        $this->assertSame($before, $this->user->fresh()->current_team_id);
    }

    public function test_an_account_not_linked_to_infodot_a_guest_and_a_person_infodot_does_not_know_are_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        // InfoDot does not know the person (404): nothing changes.
        $this->open()->assertOk();
        $this->assertSame('operator', $this->role($team));
        $this->assertSame(1, $this->hub->hits['context']);

        // Not linked: never asked.
        $this->user->forceFill(['infodot_user_uuid' => null])->save();
        $this->travel(61)->seconds();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A guest is sent to sign in, and nobody is asked about.
        Auth::forgetGuards();
        $this->app['auth']->guard('web')->logout();
        $this->get(route('dashboard'))->assertRedirect();
        $this->assertSame(1, $this->hub->hits['context']);
    }

    // ---- where the follow sits -------------------------------------------------------------------

    public function test_the_follow_sits_one_place_ahead_of_the_company_check_wherever_that_check_is_and_nowhere_else(): void
    {
        $router = app('router');

        // Not in the web group: the home page, sign-in, the hand-off receiver, the cookie page and the webhook are in it.
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddlewareGroups()['web']);
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddlewareGroups()['api']);
        $this->assertNotContains(FollowBusinessContext::class, app(HttpKernel::class)->getGlobalMiddleware());

        foreach (['dashboard', 'search', 'audit.index', 'health.index', 'alerts.index', 'reports.index', 'control-rooms.index', 'control-rooms.fleet', 'shifts.lineup', 'agents.index'] as $name) {
            $route = $router->getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $stack = $router->gatherRouteMiddleware($route);
            $follow = array_search(FollowBusinessContext::class, $stack, true);

            $this->assertNotFalse($follow, $name);
            // After the sign-in check, never before it.
            $this->assertGreaterThan(array_search('Illuminate\Auth\Middleware\Authenticate:sanctum', $stack, true), $follow, $name);
        }

        // Every route that carries the company check carries the follow immediately ahead of it, and the other way round.
        $carrying = 0;

        foreach ($router->getRoutes() as $route) {
            $stack = array_values($router->gatherRouteMiddleware($route));
            $check = array_search(EnsureCompanyEntitled::class, $stack, true);
            $follow = array_search(FollowBusinessContext::class, $stack, true);

            $this->assertSame($check !== false, $follow !== false, $route->uri());

            if ($check !== false) {
                $carrying++;
                $this->assertSame($check - 1, $follow, $route->uri());
            }
        }

        $this->assertGreaterThan(80, $carrying);

        // Jetstream's own pages (profile, teams) carry both; so does a Livewire update from any of these pages.
        $this->assertContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($router->getRoutes()->getByName('profile.show')));
        $this->assertSame(['web', FollowBusinessContext::class, EnsureCompanyEntitled::class], config('jetstream.middleware'));

        $persistent = app(PersistentMiddleware::class)->getPersistentMiddleware();
        $this->assertContains(FollowBusinessContext::class, $persistent);
        $this->assertContains(EnsureCompanyEntitled::class, $persistent);
        $this->assertLessThan(array_search(EnsureCompanyEntitled::class, $persistent, true), array_search(FollowBusinessContext::class, $persistent, true));
    }

    public function test_public_and_machine_routes_do_not_carry_the_follow(): void
    {
        $router = app('router');
        $livewire = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'livewire'))->map->getName()->filter()->values()->all();
        $api = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/'))->map->getName()->filter()->values()->all();
        $this->assertNotEmpty($livewire);
        $this->assertContains('dotconnect.events', $api);
        $this->assertContains('dotconnect.health', $api);

        foreach (['ecosystem.auth', 'csp.report', 'webhooks.mines', 'guardian.health', 'up.scheduler', 'cookies', 'login', 'logout', 'register', 'dotsso.callback', 'dotsso.backchannel', ...$api, ...$livewire] as $name) {
            $route = $router->getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $name);
        }

        foreach (['/', 'up', 'auth/ecosystem', 'api/user'] as $uri) {
            $route = collect($router->getRoutes()->getRoutes())->first(fn ($route) => $route->uri() === $uri && in_array('GET', $route->methods(), true));
            $this->assertNotNull($route, $uri);
            $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $uri);
        }
    }

    public function test_public_and_machine_endpoints_do_no_work_even_for_a_signed_in_member_or_a_remembered_browser(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', working: true);
        $this->infodotRemovesThePersonFrom(self::ACME); // a followed request would remove the person
        $this->user->forceFill(['remember_token' => Str::random(60)])->save();
        $recaller = $this->user->id.'|'.$this->user->remember_token.'|'.$this->user->password;

        $visit = function (): void {
            $this->get('/');
            // In Jetstream's group, beside the follow: passed through before anyone is looked up.
            $this->get(route('terms.show'))->assertOk();
            $this->get(route('policy.show'))->assertOk();
            $this->get(route('cookies'))->assertOk();
            $this->get('/up');
            $this->get(route('up.scheduler'));
            $this->get(route('login'));
            $this->get('/no-such-page')->assertNotFound();
            // Each refuses in its own way (no signature, no token): what matters is that none of them follows.
            $this->post(route('ecosystem.auth'), ['token' => 'nothing']);
            $this->get('/auth/ecosystem');
            $this->postJson(route('webhooks.mines', ['connection' => 1]), ['x' => 1]);
            $this->postJson(route('csp.report'), ['csp-report' => ['effective-directive' => 'img-src', 'blocked-uri' => 'https://example.test']]);
            $this->get(route('guardian.health'));
            $this->getJson('/api/user');
            $this->getJson('/api/connect/v1/health');
        };

        $keys = $this->connectCacheKeys(function () use ($visit, $recaller): void {
            // A browser that carries a "remember me" cookie from this site, and no session.
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller);
            $visit();

            // A member of the company, signed in.
            $this->signedIn();
            $visit();
        });

        $this->assertSame([], array_values(array_filter($keys, fn (string $key) => ! str_starts_with($key, 'dotconnect:jwks'))), 'no cache read or write for the person');
        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->membershipQuestions);
        $this->assertSame('operator', $this->role($team));
        $this->assertTrue($this->inRoom($team));
    }

    public function test_a_request_with_a_bearer_token_does_not_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotRemovesThePersonFrom(self::ACME);
        $token = $this->user->createToken('reader')->plainTextToken;

        $this->withToken($token)->get(route('dashboard'));
        $this->withToken($token)->getJson('/api/user')->assertOk();

        $this->assertSame([], $this->hub->requests);
        $this->assertSame('operator', $this->role($team));
    }

    // ---- following InfoDot during a session ------------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $own = $this->user->current_team_id;
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::query()->where('infodot_team_uuid', self::ACME)->sole();
        $this->assertSame($this->user->id, $team->user_id);
        $this->assertSame('Acme', $team->name);
        $this->assertSame($own, $this->user->fresh()->current_team_id, 'during a session the person stays where they are working');
    }

    public function test_someone_added_to_an_existing_company_joins_with_the_role_infodot_gives_and_an_ordinary_member_creates_nothing(): void
    {
        $acme = $this->company(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor'), $this->listed(self::GLOBEX, 'Globex', 'viewer')]);

        $this->open()->assertOk();

        $this->assertSame(Role::Operator->value, $this->role($acme));
        $this->assertFalse($this->inRoom($acme), 'control-room membership stays an administrator\'s decision here');
        $this->assertSame(0, Team::query()->where('infodot_team_uuid', self::GLOBEX)->count());
    }

    public function test_a_company_that_may_not_use_central_is_not_created_and_keeps_its_members_as_they_are(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme', 'supervisor');
        $this->infodotSays([$this->listed(self::ACME, 'Acme Renamed', 'viewer', allowed: false), $this->listed(self::GLOBEX, 'Globex', 'owner', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame('supervisor', $this->role($acme));
        $this->assertSame('Acme', $acme->fresh()->name);
        $this->assertTrue($this->inRoom($acme));
        $this->assertSame(0, Team::query()->where('infodot_team_uuid', self::GLOBEX)->count());
        $this->assertSame(0, $this->membershipQuestions);
    }

    public function test_a_role_changed_or_a_company_renamed_in_infodot_is_followed(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme', Role::Operator->value);
        $this->infodotSays([$this->listed(self::ACME, 'Acme Holdings', 'admin')]);
        $this->open()->assertOk();

        $this->assertSame(Role::Administrator->value, $this->role($acme));
        $this->assertSame('Acme Holdings', $acme->fresh()->name);

        // A role this app does not know gets the read-only one, as at the older sign-in.
        $this->infodotSays([$this->listed(self::ACME, 'Acme Holdings', 'auditor')]);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(Role::Manager->value, $this->role($acme));
    }

    public function test_someone_removed_in_infodot_loses_the_company_and_its_control_rooms_and_is_refused_as_the_company_check_refuses(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme', working: true);
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor'), $this->listed(self::GLOBEX, 'Globex', 'editor')]);
        $this->open()->assertOk();
        $before = $this->companyAsItIs();

        $this->infodotSays([$this->listed(self::GLOBEX, 'Globex', 'editor')]);
        $this->members[self::ACME] = null;
        $this->travel(61)->seconds();

        $this->open()->assertForbidden()->assertSee('no longer a member')->assertSee('Acme');

        $person = $this->user->fresh();
        $this->assertNull($this->role($acme));
        $this->assertFalse($this->inRoom($acme));
        $this->assertSame($person->personalTeam()->id, $person->current_team_id);
        $this->assertSame(Role::Operator->value, $this->role($globex));
        $this->assertTrue($this->inRoom($globex));
        $this->assertSame(1, $this->removalsAudited());
        $entry = AuditEntry::query()->where('entity_type', 'team_membership')->where('action', 'deleted')->sole();
        $this->assertSame($acme->id, $entry->team_id);
        $this->assertTrue($entry->automatic);
        $this->assertSame($before, $this->companyAsItIs(), 'nothing about the company itself changes when a person leaves');

        // Their next page is their own workspace.
        $this->open()->assertOk();
    }

    public function test_losing_a_company_the_person_is_not_working_in_does_not_interrupt_them(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $own = $this->user->current_team_id;
        $this->infodotRemovesThePersonFrom(self::ACME);

        $this->open()->assertOk();

        $this->assertNull($this->role($acme));
        $this->assertFalse($this->inRoom($acme));
        $this->assertSame($own, $this->user->fresh()->current_team_id);
    }

    public function test_a_removal_goes_through_the_existing_membership_action_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme', working: true);
        $this->infodotRemovesThePersonFrom(self::ACME);

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertForbidden();
            $this->open()->assertOk();
            $this->travel(61)->seconds();
            $this->open()->assertOk();
        });

        // One control-room row and one team row, each once; one audit entry.
        $this->assertCount(2, $removals);
        $this->assertSame(1, $this->removalsAudited());
        $this->assertNull($this->role($acme));
    }

    public function test_the_follow_holds_no_removal_of_its_own(): void
    {
        foreach (['app/Actions/Ecosystem/FollowInfoDotContext.php', 'app/Http/Middleware/FollowBusinessContext.php', 'app/Listeners/ApplyConnectEvent.php'] as $file) {
            $code = (string) file_get_contents(base_path($file));

            $this->assertDoesNotMatchRegularExpression('/->(detach|delete|forceDelete|removeUser|sync)\(/', $code, $file);
        }

        $this->assertStringContainsString('revoke: false', (string) file_get_contents(base_path('app/Actions/Ecosystem/FollowInfoDotContext.php')));
        // The one way out is the action the company check already uses.
        $this->assertSame(ApplyInfoDotMembership::class, (new \ReflectionClass(FollowInfoDotContext::class))->getConstructor()?->getParameters()[2]->getType()?->getName());
    }

    public function test_nobody_leaves_on_the_context_alone_when_the_membership_question_is_not_clear(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme', working: true);
        $this->infodotSays([]); // the membership question gets no answer (503)

        $this->open()->assertOk();
        $this->assertSame('operator', $this->role($acme));
        $this->assertTrue($this->inRoom($acme));

        // Unsettled: asked again after a minute, not kept for the day.
        $this->members[self::ACME] = null;
        $this->travel(61)->seconds();
        $this->open()->assertForbidden();
        $this->assertNull($this->role($acme));
    }

    public function test_a_team_the_person_owns_here_is_never_left(): void
    {
        $acme = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $room = ControlRoom::factory()->create(['team_id' => $acme->id]);
        $this->user->controlRooms()->attach($room->id);
        $this->user->forceFill(['current_team_id' => $acme->id])->save();
        $this->infodotRemovesThePersonFrom(self::ACME);

        $removals = $this->membershipRemovals(fn () => $this->open()->assertOk());

        $this->assertSame([], $removals);
        $this->assertSame($this->user->id, $acme->fresh()->user_id);
        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
        $this->assertTrue($this->inRoom($acme));
        $this->assertSame(0, $this->removalsAudited());
    }

    public function test_the_follow_and_the_company_check_work_together(): void
    {
        config(['ecosystem.infodot.entitlement_check' => true]);
        $acme = $this->memberOf(self::ACME, 'Acme', working: true);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->members[self::ACME] = ['role' => 'editor'];
        $this->open()->assertOk();

        $this->infodotRemovesThePersonFrom(self::ACME);
        $this->travel(61)->seconds();
        $removals = $this->membershipRemovals(fn () => $this->open()->assertForbidden()->assertSee('no longer a member'));

        $this->assertCount(2, $removals);
        $this->assertSame(1, $this->removalsAudited());
        $this->assertNull($this->role($acme));
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // Changed here by an administrator in the meantime: an unchanged answer does not write over it.
        DB::table('team_user')->where('team_id', $acme->id)->where('user_id', $this->user->id)->update(['role' => Role::Supervisor->value]);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame(Role::Supervisor->value, $this->role($acme));
    }

    public function test_an_unchanged_answer_writes_nothing_to_the_database_or_the_session(): void
    {
        $this->memberOf(self::ACME, 'Acme', working: true);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $session = session()->all();

        // The page's own writes, with Connect out of the way...
        config(['dotconnect.enabled' => false]);
        $this->writes = [];
        $this->counting = true;
        $this->open()->assertOk();
        $without = $this->writes;

        // ...and the same page with Connect following an answer it has already applied.
        config(['dotconnect.enabled' => true]);
        $this->writes = [];
        $keys = $this->connectCacheKeys(fn () => $this->open()->assertOk());
        $this->counting = false;

        $this->assertSame($without, $this->writes);
        $this->assertSame($session, session()->all());
        $this->assertSame(1, $this->hub->hits['context']);
        // Three cache reads (was InfoDot unreachable just now, the answer the package holds, the fingerprint applied last) and no cache write.
        $this->assertCount(3, $keys);
        $this->assertSame([FollowBusinessContext::unreachableKey($this->user), FollowInfoDotContext::appliedKey($this->user)], [$keys[0], $keys[2]]);
    }

    public function test_what_infodot_says_about_the_personal_workspace_is_kept_for_the_session(): void
    {
        $this->infodotSays([$this->listed('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: true, personal: true)]);
        $this->open()->assertOk();
        $this->assertTrue(session(EnsureCompanyEntitled::PERSONAL));

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->open()->assertOk();
        $this->assertFalse(session()->has(EnsureCompanyEntitled::PERSONAL));
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on_and_it_is_logged_once_a_minute(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme', working: true);
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect: the business context could not be read') ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->open()->assertOk();

        // One attempt and one line, not one per page.
        $this->assertCount(1, $this->hub->requests);
        $this->assertSame(1, $warnings);

        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertCount(2, $this->hub->requests);
        $this->assertSame('operator', $this->role($acme));
        $this->assertTrue($this->inRoom($acme));
        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_once_infodot_is_back_its_answer_is_followed_again(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $this->open()->assertOk();

        $this->hub->down = false;
        $this->infodotRemovesThePersonFrom(self::ACME);
        $this->open()->assertOk();
        $this->assertSame('operator', $this->role($acme), 'InfoDot is left alone for a minute after it could not be reached');

        $this->travel(FollowBusinessContext::UNREACHABLE_SECONDS + 1)->seconds();
        $this->open()->assertOk();

        $this->assertNull($this->role($acme));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out_and_keeps_their_companies(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertSame('operator', $this->role($acme), 'suspension ends the session, it does not rewrite the company');
        $this->assertTrue($this->inRoom($acme));
        $this->assertSame(0, $this->membershipQuestions);
    }

    // ---- Livewire --------------------------------------------------------------------------------

    public function test_a_suspended_person_working_through_livewire_is_told_they_are_signed_out(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $bell = $this->bell();

        $this->infodotSays([], null, 'unverified');
        $this->travel(61)->seconds();
        $response = $this->press($bell);

        // The update is stopped before any component runs.
        $response->assertUnauthorized();
        $this->assertStringNotContainsString('"components"', (string) $response->getContent());
        $this->assertGuest('web');
    }

    public function test_a_livewire_action_follows_before_the_action_runs_and_is_refused_when_the_company_being_worked_in_is_lost(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme', working: true);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $bell = $this->bell();

        $this->infodotRemovesThePersonFrom(self::ACME);
        $this->travel(61)->seconds();
        $response = $this->press($bell);

        $response->assertForbidden();
        $this->assertStringNotContainsString('"components"', (string) $response->getContent());
        $this->assertNull($this->role($acme));
        $this->assertFalse($this->inRoom($acme));
        $this->assertSame(2, $this->hub->hits['context']);
    }

    public function test_a_pages_own_timer_follows_too_because_no_timer_is_passed_through(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $bell = $this->bell();

        $this->infodotRemovesThePersonFrom(self::ACME);
        $this->travel(61)->seconds();
        // What wire:poll sends: no call and no changed field.
        $this->press($bell, [])->assertOk()->assertJsonStructure(['components']);

        $this->assertNull($this->role($acme));

        // The three timers Central has; a new one must be looked at before it is added here.
        $timers = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match_all('/wire:poll[.\w]*/', (string) file_get_contents($file->getPathname()), $found) > 0) {
                $timers[Str::after($file->getPathname(), resource_path('views').'/')] = $found[0];
            }
        }

        ksort($timers);
        $this->assertSame([
            'livewire/fleet-board.blade.php' => ['wire:poll.15s.visible'],
            'livewire/notification-bell.blade.php' => ['wire:poll.60s.visible'],
            'livewire/overview.blade.php' => ['wire:poll.30s.visible'],
        ], $timers);
    }

    public function test_the_routes_the_company_check_never_blocks_are_not_refused_by_the_follow_either(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme', working: true);
        $this->infodotRemovesThePersonFrom(self::ACME);

        $this->signedIn()->get(route('profile.show'))->assertOk();

        $this->assertNull($this->role($acme));
        $this->assertSame(1, $this->removalsAudited());
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = $this->company(self::ACME, 'Acme');
        $globex = $this->company(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor'), $this->listed(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        app(CentralProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(Role::Operator->value, $this->role($acme));
        $this->assertSame(Role::Administrator->value, $this->role($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
        $this->assertFalse($this->inRoom($acme));
        $this->assertFalse($this->inRoom($globex));
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last_and_a_company_left_goes_the_same_way(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->members[self::GLOBEX] = null;
        $this->open()->assertOk();
        $this->assertNotSame($acme->id, $this->user->fresh()->current_team_id);
        $this->assertSame(1, $this->removalsAudited());

        app(CentralProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
        $this->assertNull($this->role($globex));
        $this->assertSame(1, $this->removalsAudited());
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && $logged->message === 'Dot Connect: the business context could not be read at sign-in.' ? 1 : 0;
        });

        app(CentralProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(1, $warnings);
        $this->assertSame('operator', $this->role($acme));
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_exactly_one_listener_applies_an_event(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertCount(1, $listeners);
        $this->assertSame(ApplyConnectEvent::class.'@handle', $listeners[0]);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once_with_the_company_untouched(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme', working: true);
        $before = $this->companyAsItIs();
        $this->infodotRemovesThePersonFrom(self::ACME);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $person = $this->user->fresh();
        $this->assertNull($this->role($acme));
        $this->assertFalse($this->inRoom($acme));
        $this->assertSame($person->personalTeam()->id, $person->current_team_id);
        $this->assertSame(1, $this->removalsAudited());
        $this->assertSame($before, $this->companyAsItIs());
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotRemovesThePersonFrom(self::ACME);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertCount(2, $removals); // the control-room row and the team row, each once
        $this->assertSame(1, $this->removalsAudited());
        $this->assertNull($this->role($acme));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame(Role::Operator->value, $this->role($acme));
        $this->assertTrue($this->inRoom($acme));
        $this->assertSame(0, $this->removalsAudited());
    }

    public function test_a_removal_event_never_detaches_the_teams_owner_here(): void
    {
        $acme = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotRemovesThePersonFrom(self::ACME);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame($this->user->id, $acme->fresh()->user_id);
        $this->assertSame(0, $this->removalsAudited());
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        $acme = $this->company(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->deliver('member.added', self::ACME, self::PERSON)->assertOk();
        $this->assertSame(Role::Operator->value, $this->role($acme));

        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')]);
        $this->deliver('member.role_changed', self::ACME, self::PERSON)->assertOk();
        $this->assertSame(Role::Administrator->value, $this->role($acme));
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'central']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertSame('operator', $this->role($acme));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $acme->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_or_a_closed_company_changes_nothing(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme', 'administrator');
        $before = $this->companyAsItIs();

        $this->deliver('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliver('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliver('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('administrator', $this->role($acme));
        $this->assertTrue($this->inRoom($acme));
        $this->assertSame(0, Team::query()->where('infodot_team_uuid', self::GLOBEX)->count());
        $this->assertSame($before, $this->companyAsItIs());
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotRemovesThePersonFrom(self::ACME);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'central', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertSame('operator', $this->role($acme));
    }
}
