<?php

/*
 * Six people act at the same moment. Everybody gets an answer in plain words, nothing happens twice and nothing is lost.
 * The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Actions\Jetstream\AddTeamMember;
use App\Actions\Jetstream\DeleteUser;
use App\Actions\Jetstream\InviteTeamMember;
use App\Console\Commands\ScanStaleSessions;
use App\Http\Controllers\ControlRoomAdminController;
use App\Http\Controllers\ControlRoomMemberController;
use App\Http\Controllers\DispatchDecisionController;
use App\Http\Controllers\MemoryConnectionController;
use App\Http\Controllers\MinesConnectionController;
use App\Http\Controllers\MinesWebhookController;
use App\Http\Controllers\StaleSessionProposalController;
use App\Models\Alert;
use App\Models\ControlRoom;
use App\Models\Equipment;
use App\Models\IntegrationWebhookDelivery;
use App\Models\LineupFace;
use App\Models\MemoryConnection;
use App\Models\MinesConnection;
use App\Models\OperationalException;
use App\Models\Operator;
use App\Models\OperatorSession;
use App\Models\Shift;
use App\Models\ShiftHandover;
use App\Models\ShiftType;
use App\Models\StaleSessionProposal;
use App\Models\Team;
use App\Models\User;
use App\Services\AlertWorkflow;
use App\Services\Audits;
use App\Services\Lineup\LineupService;
use App\Services\Memory\IncidentReporter;
use App\Services\Mines\MinesSynchroniser;
use App\Services\RoomProvisioner;
use App\Services\Rules\ExceptionLedger;
use App\Services\Rules\ExceptionService;
use App\Services\Shifts\ShiftService;
use App\Support\RoleClass;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');

config(['mail.default' => 'array', 'queue.default' => 'null']);
Notification::fake(); // what the work tells people is not part of the moment

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    Http::fake(function () use ($id) {
        isset($id['sent']) && file_put_contents($id['sent'], "asked\n", FILE_APPEND | LOCK_EX);
        usleep(100_000); // Dot.Mines takes its time, as it does

        return Http::response(['data' => ['id' => 1]]);
    });
    // Everything a page has read before the button is pressed is read before the moment, as it would be.
    $me = User::find($id['people'][$n] ?? 0);
    $me && Auth::setUser($me);
    $of = fn (string $model, string $key = 'one') => $model::withoutGlobalScopes()->findOrFail(is_array($id[$key]) ? $id[$key][$n] : $id[$key]);
    $form = function (string $controller, string $method, array $models, array $fields = []) use ($me): Closure {
        $request = Request::create('/', 'POST', $fields);
        $request->setUserResolver(fn () => $me);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);

        return fn () => app($controller)->{$method}($request, ...$models);
    };
    $lineup = app(LineupService::class);
    $shifts = app(ShiftService::class);
    $face = ['location' => 'default:Loading area '.($n % 4 + 1), 'kind' => 'LOADING', 'material' => 'Coal'];
    $ready = match ($argv[1]) {
        'person' => fn () => app(ProvisionUserFromInfoDot::class)->create($id['email'], 'New Person', $id['uuid']),
        'company' => fn () => app(SyncTeamsFromInfoDot::class)($me, ['teams' => [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin']], 'current_team_uuid' => $id['uuid']]),
        'invite' => (fn ($team) => fn () => app(InviteTeamMember::class)->invite($me, $team, $id['email'], 'operator'))($of(Team::class)),
        'join' => (fn ($team) => fn () => app(AddTeamMember::class)->add($me, $team, $id['email'], 'operator'))($of(Team::class)),
        'leave' => (fn ($owner, $team) => fn () => $n === 0 ? app(DeleteUser::class)->delete($owner) : app(AddTeamMember::class)->add($owner, $team, $id['emails'][$n], 'operator'))($of(User::class, 'owner'), $of(Team::class)),
        'open' => (fn ($room, $type) => fn () => $shifts->open($room, $type, $id['date'], $me))($of(ControlRoom::class), $of(ShiftType::class, 'types')),
        'close' => (fn ($shift) => fn () => $shifts->close($shift, "Notes {$n}", $me))($of(Shift::class)),
        'late' => (fn ($shift) => fn () => $n === 0 ? $shifts->close($shift, null, $me) : $lineup->addFace($shift, $face, $me))($of(Shift::class)),
        'acknowledge' => (fn ($handover) => fn () => $shifts->acknowledge($handover, $me))($of(ShiftHandover::class)),
        'approve' => (fn ($shift) => fn () => $n % 2 ? $shifts->approve($shift, $me, null) : $shifts->reopen($shift, $me, 'Look again'))($of(Shift::class)),
        'faces' => (fn ($shift) => fn () => $lineup->addFace($shift, $face, $me))($of(Shift::class)),
        'place' => (fn ($shift, $on, $unit) => fn () => $lineup->place($shift, $on, $unit, $me))($of(Shift::class), $of(LineupFace::class, 'faces'), $of(Equipment::class, 'unit')),
        'loaders' => (fn ($shift, $on, $unit) => fn () => $n % 2 ? $lineup->addFace($shift, $face, $me) : $lineup->place($shift, $on, $unit, $me))($of(Shift::class), $of(LineupFace::class, 'faces'), $of(Equipment::class, 'units')),
        'operator' => (fn ($shift, $unit, $operator) => fn () => $lineup->assignOperator($shift, $unit, $operator, $me))($of(Shift::class), $of(Equipment::class, 'units'), $of(Operator::class, 'operators')),
        'confirm' => (fn ($shift) => fn () => $lineup->confirm($shift, $me))($of(Shift::class)),
        'decide' => (fn ($e) => fn () => $n % 2 ? app(ExceptionService::class)->decide($e, $me, 'APPROVED', null) : app(ExceptionService::class)->decide($e, $me, 'REJECTED', 'No'))($of(OperationalException::class)),
        'raise' => (fn ($room) => fn () => app(ExceptionLedger::class)->apply($room, collect([$id['finding']]), ['TEL-01'], null))($of(ControlRoom::class)),
        'ack' => (fn ($a) => fn () => app(AlertWorkflow::class)->acknowledge($a, $me, true))($of(Alert::class)),
        'escalate' => (fn ($a) => fn () => app(AlertWorkflow::class)->escalate($a, $me, 'Look'))($of(Alert::class)),
        'resolve' => (fn ($a) => fn () => app(AlertWorkflow::class)->resolve($a, $me, 'Done', true))($of(Alert::class)),
        'dispatch' => $form(DispatchDecisionController::class, 'store', [$of(ControlRoom::class)], ['workflow_type' => 'assign', 'decided_at' => now()->toDateTimeString()]),
        'stale' => $form(StaleSessionProposalController::class, $n % 2 ? 'end' : 'dismiss', [$of(StaleSessionProposal::class)]),
        'scan' => fn () => app(Kernel::class)->call(ScanStaleSessions::class) === 0 && ! str_contains(app(Kernel::class)->output(), 'Failed') || throw new RuntimeException(app(Kernel::class)->output()),
        'code' => $form(ControlRoomAdminController::class, 'storeShiftType', [$of(ControlRoom::class)], ['code' => 'EXTRA', 'name' => "Extra {$n}", 'starts_at' => '08:00', 'ends_at' => '12:00']),
        'settings' => (fn ($room) => fn () => $room->settings()->set('idle_minutes_threshold', 40 + $n))($of(ControlRoom::class)),
        'member' => function () use ($form, $of, $id): void {
            app()->call($form(ControlRoomMemberController::class, 'store', [$of(ControlRoom::class), app(Audits::class)], ['user_id' => $id['member']]));
        },
        'room' => (fn ($room) => fn () => app(RoomProvisioner::class)->provision($room))($of(ControlRoom::class)),
        'mines' => $form(MinesConnectionController::class, 'update', [$of(ControlRoom::class)], ['base_url' => 'https://mines.infodot.co.za', 'api_token' => 'made-up', 'provider_cadence_seconds' => 900, 'timezone' => 'UTC']),
        'memory' => $form(MemoryConnectionController::class, 'update', [app(Audits::class)], ['base_url' => 'https://memory.infodot.co.za', 'api_token' => 'made-up', 'enabled' => true]),
        'machine' => (fn ($c) => fn () => app(MinesSynchroniser::class)->applyResource($c, ['id' => $id['machine'], 'name' => 'New truck', 'status' => 'active']))($of(MinesConnection::class)),
        'alert' => (fn ($c) => fn () => app(MinesSynchroniser::class)->applyAlert($c, ['id' => $id['alert'], 'title' => 'Low fuel', 'status' => 'active']))($of(MinesConnection::class)),
        'incident' => fn () => app(IncidentReporter::class)->evaluate($id['one']),
        'webhook' => function () use ($id, $of): Closure {
            $connection = $of(MinesConnection::class);
            $request = Request::create('/', 'POST', [], [], [], ['HTTP_X_MINES_EVENT' => 'machine.offline', 'HTTP_X_MINES_SIGNATURE' => 't='.time().',v1='.hash_hmac('sha256', time().'.'.$id['body'], (string) $connection->webhook_secret)], $id['body']);

            return function () use ($request, $connection): void {
                $status = app()->call(MinesWebhookController::class, ['request' => $request, 'connection' => $connection->id])->getStatusCode();
                $status === 200 || throw new RuntimeException("answered {$status}");
            };
        },
    };
    if ($argv[1] === 'webhook') {
        $ready = $ready();
    }
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $ready();
        echo 'fine';
    } catch (ValidationException|HttpException|ModelNotFoundException $e) {
        getenv('WHY') && fwrite(STDERR, $argv[1].': '.$e->getMessage()."\n");
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.3);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'null', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    getenv('WHY') && fwrite(STDERR, $all[1]->getErrorOutput());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() && in_array($p->getOutput(), ['fine', 'refused'], true) ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300))), $all));
    ksort($said);

    return $said;
}

$bad = 0;
/** @param int|null $fine how many should have been told yes; null when either answer is right */
$say = function (string $what, int $round, bool $ok, array $said, string $found, ?int $fine) use (&$bad): void {
    $ok = $ok && array_diff_key($said, ['fine' => 1, 'refused' => 1]) === [] && ($fine === null || ($said['fine'] ?? 0) === $fine);
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};
$count = fn (string $table, array $where): int => DB::table($table)->where($where)->count();
$audits = fn (string $type, int $id, string $action): int => $count('audit_log', ['entity_type' => $type, 'entity_id' => $id, 'action' => $action]);
$sent = tempnam(sys_get_temp_dir(), 'central');

for ($round = 1; $round <= (int) (getenv('ROUNDS') ?: 3); $round++) {
    $owner = User::factory()->withPersonalTeam()->create(['name' => 'Race owner']);
    $team = $owner->currentTeam;
    $people = User::factory()->count(6)->withPersonalTeam()->create();
    foreach ($people as $person) {
        $team->users()->attach($person, ['role' => 'administrator']);
        $person->switchTeam($team);
    }
    $here = ['people' => $people->pluck('id')->all()];
    $makeRoom = function () use ($team, $people): ControlRoom {
        $room = ControlRoom::factory()->for($team)->create();
        $room->users()->attach($people->pluck('id')->all());

        return $room;
    };
    $room = $makeRoom();
    $mines = MinesConnection::factory()->for($room)->verified()->create(['webhook_secret' => 'made-up-'.$round]);
    app(RoomProvisioner::class)->provision($room);
    [$day, $night] = [ShiftType::withoutGlobalScopes()->where('control_room_id', $room->id)->where('code', 'DAY')->value('id'), ShiftType::withoutGlobalScopes()->where('control_room_id', $room->id)->where('code', 'NIGHT')->value('id')];
    $here += ['one' => $room->id];
    $freshShift = function (ControlRoom $in): Shift {
        $type = ShiftType::withoutGlobalScopes()->where('control_room_id', $in->id)->firstOrFail();

        return Shift::factory()->for($in)->for($type, 'shiftType')->create(['shift_date' => now()->toDateString(), 'starts_at' => now()->subHours(3), 'ends_at' => now()->addHours(9), 'status' => 'OPEN']);
    };
    $otherRoom = function () use ($makeRoom): ControlRoom {
        $made = $makeRoom();
        app(RoomProvisioner::class)->provision($made);

        return $made;
    };

    $said = six('person', ['uuid' => (string) Str::uuid(), 'email' => $email = 'race-'.Str::uuid().'@example.test']);
    $found = $count('users', ['email' => $email]);
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account", 6);

    $said = six('company', $here + ['uuid' => $new = (string) Str::uuid()]);
    $made = DB::table('teams')->where('infodot_team_uuid', $new)->get();
    $found = $made->count() === 1 ? 1 + $count('team_user', ['team_id' => $made[0]->id]) : 0;
    $say('six people of a new company sign in', $round, $found === 6, $said, $made->count()." company, {$found} people", 6);
    $said = six('company', ['people' => array_fill(0, 6, $people[1]->id), 'uuid' => $new]);
    $say('one of them signs in again on six screens', $round, true, $said, 'still a member', 6);
    DB::table('users')->whereIn('id', $here['people'])->update(['current_team_id' => $team->id]);

    $said = six('invite', ['people' => array_fill(0, 6, $owner->id), 'one' => $team->id, 'email' => $email = 'guest-'.Str::uuid().'@example.test']);
    $found = $count('team_invitations', ['team_id' => $team->id, 'email' => $email]);
    $say('one person invited six times', $round, $found === 1, $said, "{$found} invitation", 1);

    $joins = User::factory()->withPersonalTeam()->create();
    $said = six('join', ['people' => array_fill(0, 6, $owner->id), 'one' => $team->id, 'email' => $joins->email]);
    $found = $count('team_user', ['team_id' => $team->id, 'user_id' => $joins->id]);
    $say('one person added six times', $round, $found === 1, $said, "{$found} membership", 1);

    $leaver = User::factory()->withPersonalTeam()->create();
    $leaves = (int) DB::table('teams')->where('user_id', $leaver->id)->value('id');
    $newcomers = User::factory()->count(6)->create();
    $said = six('leave', ['people' => array_fill(0, 6, $leaver->id), 'owner' => $leaver->id, 'one' => $leaves, 'emails' => $newcomers->pluck('email')->all()]);
    $gone = $count('users', ['id' => $leaver->id]) === 0;
    // Gone, and nobody was told they had joined; or still here, with everyone who joined.
    $lost = DB::table('team_user')->whereNotIn('team_id', DB::table('teams')->select('id'))->count();
    $say('someone deletes their account while others join their team', $round, $lost === 0 && ($gone || $count('team_user', ['team_id' => $leaves]) === 5), $said, $gone ? 'the account is gone' : 'the account stayed', $gone ? 1 : 5);

    $said = six('open', $here + ['types' => $day, 'date' => now()->toDateString()]);
    $found = $count('shifts', ['control_room_id' => $room->id]);
    $say('one shift started by six', $round, $found === 1, $said, "{$found} shift", 1);

    $second = $otherRoom();
    $types = ShiftType::withoutGlobalScopes()->where('control_room_id', $second->id)->orderBy('id')->pluck('id')->all();
    $said = six('open', ['one' => $second->id] + $here + ['types' => [$types[0], $types[1], $types[0], $types[1], $types[0], $types[1]], 'date' => now()->toDateString()]);
    $found = $count('shifts', ['control_room_id' => $second->id, 'status' => 'OPEN']);
    $say('a day and a night shift started at once', $round, $found === 1, $said, "{$found} open", 1);

    $third = $otherRoom();
    Equipment::factory()->count(4)->for($third)->create();
    $shift = $freshShift($third);
    $said = six('close', ['one' => $shift->id] + $here);
    $found = $count('shift_unit_summaries', ['shift_id' => $shift->id]);
    $say('one shift closed by six', $round, $found === 4 && $count('shift_handovers', ['shift_id' => $shift->id]) === 1, $said, "{$found} machine lines of 4", 1);

    $handover = ShiftHandover::withoutGlobalScopes()->where('shift_id', $shift->id)->firstOrFail();
    $said = six('acknowledge', ['one' => $handover->id] + $here);
    $found = $audits(ShiftHandover::class, $handover->id, 'ack');
    $say('one handover acknowledged by six', $round, $found === 1, $said, "recorded {$found} times", 6);

    DB::table('shifts')->where('id', $shift->id)->update(['status' => 'CLOSED']);
    $said = six('approve', ['one' => $shift->id] + $here);
    [$approved, $reopened] = [$audits(Shift::class, $shift->id, 'approve'), $audits(Shift::class, $shift->id, 'override')];
    $status = $shift->refresh()->status;
    $say('one shift approved and reopened', $round, $approved <= 1 && $reopened === 1 && $status === 'REOPENED', $said, "it is {$status}, approved {$approved} and reopened {$reopened} times", $approved + $reopened);

    $shift = $freshShift($otherRoom());
    $said = six('late', ['one' => $shift->id] + $here);
    $faces = $count('lineup_faces', ['shift_id' => $shift->id]);
    $handed = count((array) (json_decode((string) DB::table('shift_handovers')->where('shift_id', $shift->id)->value('snapshot'), true)['lineup']['faces'] ?? []));
    $say('faces added while the shift is closed', $round, $faces === $handed, $said, "{$faces} faces, {$handed} in the handover", 1 + $faces);

    $shift = $freshShift($fourth = $otherRoom());
    $said = six('faces', ['one' => $shift->id] + $here);
    $numbers = DB::table('lineup_faces')->where('shift_id', $shift->id)->orderBy('seq')->pluck('seq')->implode(' ');
    $say('six faces added at once', $round, $numbers === '1 2 3 4 5 6', $said, "numbers {$numbers}", 6);

    $faces = DB::table('lineup_faces')->where('shift_id', $shift->id)->orderBy('id')->pluck('id')->all();
    $truck = Equipment::factory()->for($fourth)->create(['role_class' => RoleClass::HAUL, 'mines_status' => 'active', 'last_heard_at' => now()]);
    $said = six('place', ['one' => $shift->id, 'faces' => $faces, 'unit' => $truck->id] + $here);
    $found = $count('lineup_allocations', ['equipment_id' => $truck->id, 'to_at' => null]);
    $say('one truck put on six faces', $round, $found === 1, $said, "on {$found}", 1);

    $trucks = Equipment::factory()->count(6)->for($fourth)->create(['role_class' => RoleClass::HAUL, 'mines_status' => 'active', 'last_heard_at' => now()])->pluck('id')->all();
    $said = six('loaders', ['one' => $shift->id, 'faces' => $faces, 'units' => $trucks] + $here);
    $say('three trucks placed while three faces are added', $round, $count('lineup_faces', ['shift_id' => $shift->id]) === 9, $said, $count('lineup_faces', ['shift_id' => $shift->id]).' faces', 6);

    $operators = Operator::factory()->count(6)->for($fourth)->create()->pluck('id')->all();
    $said = six('operator', ['one' => $shift->id, 'units' => $trucks, 'operators' => $operators[0]] + $here);
    $found = $count('shift_operator_assignments', ['operator_id' => $operators[0], 'to_at' => null]);
    $say('one operator given six machines', $round, $found === 1, $said, "on {$found}", 1);
    $said = six('operator', ['one' => $shift->id, 'units' => $truck->id, 'operators' => $operators] + $here);
    $found = $count('shift_operator_assignments', ['equipment_id' => $truck->id, 'to_at' => null]);
    $say('six operators given one machine', $round, $found === 1, $said, "{$found} on it", null);

    $said = six('confirm', ['one' => $shift->id] + $here);
    $found = (int) DB::table('shift_lineups')->where('shift_id', $shift->id)->value('version');
    $say('one line-up confirmed by six', $round, $found === 6, $said, "version {$found}", 6);

    $exception = OperationalException::factory()->for($room)->create();
    $said = six('decide', ['one' => $exception->id] + $here);
    $found = $count('exception_events', ['operational_exception_id' => $exception->id]);
    $say('one exception approved and rejected', $round, $found === 1, $said, "{$found} decisions, it is ".$exception->refresh()->status, 1);

    $finding = ['key' => $key = 'TEL-01|race|'.$round, 'rule_code' => 'TEL-01', 'group' => 'Telemetry', 'severity' => 'WARNING', 'outcome' => 'MISSING', 'title' => 'Silent', 'message' => 'Silent', 'fix' => 'Look', 'equipment_id' => null, 'shift_id' => null, 'detail' => null];
    $said = six('raise', $here + ['finding' => $finding]);
    $found = $count('operational_exceptions', ['control_room_id' => $room->id, 'key' => $key]);
    $say('six checks find the same thing', $round, $found === 1, $said, "{$found} exception", 6);
    $exception = OperationalException::withoutGlobalScopes()->where('key', $key)->where('control_room_id', $room->id)->firstOrFail();
    $exception->forceFill(['status' => 'RESOLVED', 'resolved_by' => null, 'resolved_at' => now()])->save();
    $said = six('raise', $here + ['finding' => $finding]);
    $found = $count('exception_events', ['operational_exception_id' => $exception->id, 'action' => 'reopened']);
    $say('six checks find it again', $round, $found === 1, $said, "opened again {$found} times", 6);

    foreach (['ack' => 'acknowledged', 'resolve' => 'resolved'] as $what => $word) {
        $alert = Alert::factory()->for($room)->create(['source' => 'dot_mines', 'external_id' => (string) random_int(1, 2_000_000_000)]);
        file_put_contents($sent, '');
        $said = six($what, ['one' => $alert->id, 'sent' => $sent] + $here);
        [$found, $asked] = [$count('alert_events', ['alert_id' => $alert->id]), count(file($sent))];
        $say("one alert {$word} by six", $round, $found === 1 && $asked === 1, $said, "recorded {$found} times, Dot.Mines told {$asked} times", 6);
    }
    $alert = Alert::factory()->for($room)->create();
    $said = six('escalate', ['one' => $alert->id] + $here);
    $found = $count('alert_events', ['alert_id' => $alert->id]);
    $say('one alert escalated by six', $round, $found === 1, $said, "recorded {$found} times, level ".$alert->refresh()->escalation_level, 6);

    DB::table('team_user')->where('team_id', $team->id)->whereIn('user_id', $here['people'])->update(['role' => 'supervisor']);
    $said = six('dispatch', $here);
    $numbers = DB::table('dispatch_decisions')->where('control_room_id', $room->id)->orderBy('sequence')->pluck('sequence')->implode(' ');
    $say('six dispatch decisions', $round, $numbers === '1 2 3 4 5 6', $said, "numbers {$numbers}", 6);

    $session = OperatorSession::factory()->for($second)->create(['started_at' => now()->subHours(12), 'ended_at' => null]);
    $said = six('scan', $here);
    [$alerts, $proposals] = [$count('alerts', ['control_room_id' => $second->id]), $count('stale_session_proposals', ['operator_session_id' => $session->id])];
    $say('one silent session seen by six scans', $round, $alerts === 1 && $proposals === 1, $said, "{$alerts} alert, {$proposals} proposal", 6);

    $proposal = StaleSessionProposal::withoutGlobalScopes()->where('operator_session_id', $session->id)->firstOrFail();
    $said = six('stale', ['one' => $proposal->id] + $here);
    $status = $proposal->refresh()->status;
    $say('one proposal accepted and dismissed', $round, ($status === 'ended') === ($session->refresh()->ended_at !== null), $said, "it is {$status}, the session ".($session->ended_at === null ? 'goes on' : 'ended'), 6);
    $session->forceFill(['ended_at' => now()])->save();
    DB::table('team_user')->where('team_id', $team->id)->whereIn('user_id', $here['people'])->update(['role' => 'administrator']);

    $said = six('code', $here);
    $found = $count('shift_types', ['control_room_id' => $room->id, 'code' => 'EXTRA']);
    $say('one shift type added six times', $round, $found === 1, $said, "{$found} shift type", 1);

    $said = six('settings', $here);
    $found = $count('control_room_settings', ['control_room_id' => $room->id, 'key' => 'idle_minutes_threshold']);
    $say('one threshold set by six', $round, $found === 1, $said, "{$found} setting", 6);

    $said = six('member', $here + ['member' => $joins->id]);
    $found = $count('control_room_user', ['control_room_id' => $room->id, 'user_id' => $joins->id]);
    $say('one person let into a room six times', $round, $found === 1, $said, "{$found} place", 6);

    $bare = $makeRoom();
    $said = six('room', ['one' => $bare->id] + $here);
    [$types, $reasons] = [$count('shift_types', ['control_room_id' => $bare->id]), $count('downtime_reasons', ['control_room_id' => $bare->id])];
    $say('one new room set up six times', $round, $types === 2 && $reasons === count(RoomProvisioner::defaultReasons()), $said, "{$types} shift types, {$reasons} reasons", 6);

    $said = six('mines', ['one' => $bare->id] + $here);
    $found = $count('mines_connections', ['control_room_id' => $bare->id]);
    $say('one connection to Dot.Mines saved by six', $round, $found === 1, $said, "{$found} connection", 6);
    $said = six('memory', $here);
    $found = $count('memory_connections', ['team_id' => $team->id]);
    $say('one connection to Dot.Memory saved by six', $round, $found === 1, $said, "{$found} connection", 6);

    $said = six('machine', ['one' => $mines->id, 'machine' => $machine = random_int(200_000, 2_000_000_000)] + $here);
    $found = $count('equipment', ['control_room_id' => $room->id, 'mines_machine_id' => $machine]);
    $say('one new machine arrives six times', $round, $found === 1, $said, "{$found} machine", 6);
    $said = six('alert', ['one' => $mines->id, 'alert' => $machine] + $here);
    $found = $count('alerts', ['control_room_id' => $room->id, 'external_id' => (string) $machine]);
    $say('one new alert arrives six times', $round, $found === 1, $said, "{$found} alert", 6);

    $body = json_encode(['event' => 'machine.offline', 'occurred_at' => now()->toIso8601String(), 'data' => ['machine' => ['id' => $machine, 'name' => 'New truck', 'status' => 'active']]]);
    IntegrationWebhookDelivery::create(['mines_connection_id' => $mines->id, 'delivery_id' => 'sha256:'.hash('sha256', $body), 'event' => 'machine.offline', 'payload' => json_decode($body, true), 'status' => 'retryable']);
    $said = six('webhook', ['one' => $mines->id, 'body' => $body] + $here);
    $unit = Equipment::withoutGlobalScopes()->where('mines_machine_id', $machine)->value('id');
    $found = $count('equipment_status_events', ['equipment_id' => $unit, 'to_value' => 'offline']);
    $say('one delivery taken up again six times', $round, $found === 1, $said, "applied {$found} times", 6);

    MinesConnection::withoutGlobalScopes()->whereKey($mines->id)->update(['status' => 'credential_invalid']);
    MemoryConnection::withoutGlobalScopes()->where('team_id', $team->id)->update(['status' => 'verified', 'enabled' => true]);
    $said = six('incident', ['one' => $team->id] + $here);
    $found = $count('memory_incidents', ['team_id' => $team->id, 'component' => DB::table('memory_incidents')->where('team_id', $team->id)->value('component')]);
    $say('one fault reported by six runs', $round, $found === 1, $said, "{$found} incident", 6);
}

echo $bad === 0 ? "EVERY RACE CAME OUT RIGHT\n" : "{$bad} RACES WENT WRONG\n";
exit($bad === 0 ? 0 : 1);
