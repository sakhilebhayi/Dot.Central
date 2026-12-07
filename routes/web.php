<?php

use App\Http\Controllers\AgentController;
use App\Http\Controllers\AgentKnowledgeController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Http\Controllers\ControlRoomAdminController;
use App\Http\Controllers\ControlRoomController;
use App\Http\Controllers\ControlRoomMemberController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\DispatchDecisionController;
use App\Http\Controllers\EquipmentController;
use App\Http\Controllers\ExceptionController;
use App\Http\Controllers\GuardianHealthController;
use App\Http\Controllers\IntegrationHealthController;
use App\Http\Controllers\MemoryConnectionController;
use App\Http\Controllers\MinesConnectionController;
use App\Http\Controllers\MinesWebhookController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OperatorSessionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SchedulerProbeController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\ShiftPagesController;
use App\Http\Controllers\StaleSessionProposalController;
use App\Http\Middleware\AuthenticateGuardian;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Livewire\FleetBoard;
use App\Livewire\Lineup;
use App\Livewire\Overview;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Fortify\Features;
use Laravel\Jetstream\Jetstream;

// EA-3 (S-11): each hit calls InfoDot's redeem endpoint, so it is throttled per address.
Route::post('/auth/ecosystem', [EcosystemAuthController::class, 'handle'])->middleware('throttle:20,1')
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])->name('ecosystem.auth');

// Links minted before the token moved into a POST body carried it in the URL. They are no longer honoured:
// the visitor is sent to the normal sign-in page and the token in the URL is never read.
Route::get('/auth/ecosystem', [EcosystemAuthController::class, 'legacy']);

// Content-Security-Policy violation reports (EA-1). Public, size-capped, throttled, logs only directive and host.
Route::post('/csp-report', CspReportController::class)
    ->withoutMiddleware([
        'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
        'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
        'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
        StartSession::class,
        ShareErrorsFromSession::class,
    ])
    ->middleware('throttle:60,1,csp-report')
    ->name('csp.report');

// Signed deliveries from Dot.Mines (no session; verified by HMAC, see MinesWebhookController).
Route::post('/webhooks/mines/{connection}', MinesWebhookController::class)->whereNumber('connection')
    ->middleware('throttle:300,1')->name('webhooks.mines');
// Guardian observability report for Dot.Brain (dot-guardian/v1): operational
// internals, so bearer-authenticated with a dedicated token (503 when none is
// configured) rather than public like /up and /up/scheduler.
Route::get('/guardian/health', GuardianHealthController::class)
    ->middleware(AuthenticateGuardian::class)
    ->name('guardian.health');

Route::get('/', function () {
    return view('welcome');
});

// Public liveness of the scheduler and the queue worker (no data beyond
// ages): 200 while both heartbeats are fresh, 503 otherwise. Read by
// .github/workflows/scheduler-watchdog.yml every 15 minutes.
Route::get('/up/scheduler', SchedulerProbeController::class)->name('up.scheduler');

// Cookie Policy — Jetstream's termsAndPrivacyPolicy feature covers terms.show/policy.show
// natively. There's no Jetstream equivalent for a Cookie Policy, so this one is wired by hand,
// following the exact same Markdown-source convention.
Route::get('/cookies', function () {
    return view('cookies', [
        'cookies' => Str::markdown(file_get_contents(Jetstream::localizedMarkdownPath('cookies.md'))),
    ]);
})->name('cookies');

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    // R-81: first, the person's companies follow InfoDot during the session (does nothing unless DOTCONNECT_ENABLED), so
    // the company check below reads a membership the person still has. On this group only, never in the web group.
    FollowBusinessContext::class,
    // R-50: the company being worked in must still hold Dot.Central. Mines webhook, Guardian report, health and
    // scheduler probes, sign-in and the public pages are all outside this group on purpose.
    EnsureCompanyEntitled::class,
])->group(function () {
    Route::get('/dashboard', Overview::class)->name('dashboard');

    Route::get('/search', [SearchController::class, 'index'])->name('search');

    Route::get('/agent-hub', [AgentController::class, 'hub'])->name('agents.hub');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/audit', [AuditLogController::class, 'index'])->name('audit.index');

    Route::get('/exceptions', [ExceptionController::class, 'index'])->name('exceptions.index');
    Route::get('/approvals', [ExceptionController::class, 'approvals'])->name('approvals.index');
    Route::get('/quality', [ExceptionController::class, 'quality'])->name('quality.index');
    Route::post('/exceptions/{exception}/explain', [ExceptionController::class, 'explain'])->name('exceptions.explain');
    Route::post('/exceptions/{exception}/approve', [ExceptionController::class, 'approve'])->name('exceptions.approve');
    Route::post('/exceptions/{exception}/reject', [ExceptionController::class, 'reject'])->name('exceptions.reject');
    Route::post('/exceptions/{exception}/dismiss', [ExceptionController::class, 'dismiss'])->name('exceptions.dismiss');
    Route::post('/exceptions/{exception}/resolve', [ExceptionController::class, 'resolve'])->name('exceptions.resolve');
    Route::post('/shifts/{shift}/rerun', [ExceptionController::class, 'rerun'])->name('shifts.rerun');

    Route::get('/health', [IntegrationHealthController::class, 'index'])->name('health.index');
    Route::post('/health/connections/{connection}/sync', [IntegrationHealthController::class, 'sync'])->middleware('throttle:6,1')->name('health.sync');
    Route::post('/health/connections/{connection}/test', [IntegrationHealthController::class, 'test'])->middleware('throttle:6,1')->name('health.test');
    Route::post('/health/memory', [MemoryConnectionController::class, 'update'])->name('health.memory.update');
    Route::post('/health/memory/test', [MemoryConnectionController::class, 'test'])->middleware('throttle:6,1')->name('health.memory.test');

    Route::get('control-rooms/{controlRoom}/shifts', [ShiftController::class, 'index'])->name('control-rooms.shifts.index');
    Route::get('control-rooms/{controlRoom}/shifts/start', [ShiftController::class, 'start'])->name('control-rooms.shifts.start');
    Route::post('control-rooms/{controlRoom}/shifts', [ShiftController::class, 'store'])->name('control-rooms.shifts.store');
    Route::get('shifts/{shift}', [ShiftController::class, 'show'])->name('shifts.show');
    Route::get('shifts/{shift}/review', [ShiftController::class, 'review'])->name('shifts.review');
    Route::post('shifts/{shift}/close', [ShiftController::class, 'close'])->name('shifts.close');
    Route::post('shifts/{shift}/acknowledge', [ShiftController::class, 'acknowledge'])->name('shifts.acknowledge');
    Route::post('shifts/{shift}/approve', [ShiftController::class, 'approve'])->name('shifts.approve');
    Route::post('shifts/{shift}/reopen', [ShiftController::class, 'reopen'])->name('shifts.reopen');
    Route::get('control-rooms/{controlRoom}/fleet', FleetBoard::class)->name('control-rooms.fleet');
    Route::get('shifts/{shift}/hours', [ShiftPagesController::class, 'hours'])->name('shifts.hours');
    Route::get('shifts/{shift}/production', [ShiftPagesController::class, 'production'])->name('shifts.production');
    Route::get('shifts/{shift}/downtime', [ShiftPagesController::class, 'downtime'])->name('shifts.downtime');
    Route::post('shifts/{shift}/downtime/classify', [ShiftPagesController::class, 'classify'])->name('shifts.downtime.classify');

    Route::get('control-rooms/{controlRoom}/equipment', [EquipmentController::class, 'index'])->name('control-rooms.equipment.index');
    Route::get('control-rooms/{controlRoom}/equipment/{equipment}', [EquipmentController::class, 'show'])->name('control-rooms.equipment.show');

    Route::resource('agents', AgentController::class)->except(['destroy']);
    Route::resource('agent-knowledge', AgentKnowledgeController::class)->only(['index', 'create', 'store', 'destroy']);

    // Mining-dispatch domain (MVP scaffold) — control rooms are the tenant
    // root, dispatch decisions/alerts/operator sessions nest underneath.
    Route::resource('control-rooms', ControlRoomController::class);

    Route::post('control-rooms/{controlRoom}/members', [ControlRoomMemberController::class, 'store'])
        ->name('control-rooms.members.store');
    Route::delete('control-rooms/{controlRoom}/members/{user}', [ControlRoomMemberController::class, 'destroy'])
        ->name('control-rooms.members.destroy');

    Route::get('control-rooms/{controlRoom}/connection', [MinesConnectionController::class, 'edit'])
        ->name('control-rooms.connection.edit');
    Route::put('control-rooms/{controlRoom}/connection', [MinesConnectionController::class, 'update'])
        ->name('control-rooms.connection.update');

    Route::post('control-rooms/{controlRoom}/dispatch-decisions', [DispatchDecisionController::class, 'store'])
        ->name('control-rooms.dispatch-decisions.store');
    Route::delete('dispatch-decisions/{dispatchDecision}', [DispatchDecisionController::class, 'destroy'])
        ->name('dispatch-decisions.destroy');

    Route::post('control-rooms/{controlRoom}/alerts', [AlertController::class, 'store'])
        ->name('control-rooms.alerts.store');
    Route::patch('alerts/{alert}', [AlertController::class, 'update'])
        ->name('alerts.update');
    Route::get('shifts/{shift}/lineup', Lineup::class)->name('shifts.lineup');
    Route::get('/alerts', [AlertController::class, 'index'])->name('alerts.index');
    Route::post('alerts/{alert}/acknowledge', [AlertController::class, 'acknowledge'])->name('alerts.acknowledge');
    Route::post('alerts/{alert}/assign', [AlertController::class, 'assign'])->name('alerts.assign');
    Route::post('alerts/{alert}/escalate', [AlertController::class, 'escalate'])->name('alerts.escalate');
    Route::post('alerts/{alert}/resolve', [AlertController::class, 'resolve'])->name('alerts.resolve');
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('control-rooms/{controlRoom}/admin', [ControlRoomAdminController::class, 'index'])->name('control-rooms.admin');
    Route::post('control-rooms/{controlRoom}/admin/shift-types', [ControlRoomAdminController::class, 'storeShiftType'])->name('control-rooms.admin.shift-types');
    Route::post('control-rooms/{controlRoom}/admin/shift-types/{shiftType}/toggle', [ControlRoomAdminController::class, 'toggleShiftType'])->name('control-rooms.admin.shift-types.toggle');
    Route::post('control-rooms/{controlRoom}/admin/reasons', [ControlRoomAdminController::class, 'storeReason'])->name('control-rooms.admin.reasons');
    Route::post('control-rooms/{controlRoom}/admin/reasons/{reason}/toggle', [ControlRoomAdminController::class, 'toggleReason'])->name('control-rooms.admin.reasons.toggle');
    Route::post('control-rooms/{controlRoom}/admin/settings', [ControlRoomAdminController::class, 'updateSettings'])->name('control-rooms.admin.settings');
    Route::post('control-rooms/{controlRoom}/admin/operators', [ControlRoomAdminController::class, 'storeOperator'])->name('control-rooms.admin.operators');
    Route::post('control-rooms/{controlRoom}/admin/operators/{operator}/toggle', [ControlRoomAdminController::class, 'toggleOperator'])->name('control-rooms.admin.operators.toggle');
    Route::post('control-rooms/{controlRoom}/admin/equipment/{equipment}/role', [ControlRoomAdminController::class, 'updateEquipmentRole'])->name('control-rooms.admin.equipment-role');
    Route::delete('alerts/{alert}', [AlertController::class, 'destroy'])
        ->name('alerts.destroy');

    Route::post('control-rooms/{controlRoom}/operator-sessions', [OperatorSessionController::class, 'store'])
        ->name('control-rooms.operator-sessions.store');
    Route::patch('operator-sessions/{operatorSession}', [OperatorSessionController::class, 'update'])
        ->name('operator-sessions.update');
    Route::delete('operator-sessions/{operatorSession}', [OperatorSessionController::class, 'destroy'])
        ->name('operator-sessions.destroy');

    Route::patch('stale-session-proposals/{staleSessionProposal}/end', [StaleSessionProposalController::class, 'end'])
        ->name('stale-session-proposals.end');
    Route::patch('stale-session-proposals/{staleSessionProposal}/dismiss', [StaleSessionProposalController::class, 'dismiss'])
        ->name('stale-session-proposals.dismiss');

    Route::post('agents/{agent}/conversations', [ConversationController::class, 'store'])
        ->name('agents.conversations.store');
    Route::get('agents/{agent}/chat/{conversation}', [ConversationController::class, 'show'])
        ->name('agents.chat');
});

// Public sign-up is closed (accounts are created by InfoDot at first sign-in). Keep the named route so any link or
// invitation email that points at it still works. R-54: it used to land on /login (a dead end for a person with no
// password here); it now opens InfoDot's register page (DOT_SIGNUP_URL). While DOTSSO_ENABLED the package's
// interception answers first and sends it to /sso/login?screen=register.
if (! Features::enabled(Features::registration())) {
    Route::redirect('/register', (string) config('ecosystem.signup_url', 'https://infodot.co.za/register'))->name('register');
}
