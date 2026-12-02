<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\ControlRoom;
use App\Models\Team;
use App\Models\User;
use App\Notifications\AlertAssignedNotification;
use App\Services\AlertNotifier;
use App\Services\AlertWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The alert queue and its workflow. Alerts arrive from Dot.Mines and the
 * rule engine; a supervisor may also raise one by hand.
 */
class AlertController extends Controller
{
    /** Minutes before the same alert can be escalated (and mailed) again. */
    public const ESCALATION_COOLDOWN_MINUTES = 10;

    public function __construct(private readonly AlertWorkflow $workflow) {}

    public function index(Request $request): View
    {
        $roomIds = ControlRoom::accessibleBy($request->user())->pluck('id');
        $filters = $request->validate(['room' => ['nullable', 'integer'], 'sev' => ['nullable', 'string'], 'state' => ['nullable', 'string']]);
        $state = $filters['state'] ?? 'open';
        $team = $request->user()->currentTeam;

        $alerts = Alert::withoutGlobalScopes()->whereIn('control_room_id', $roomIds)->with(['equipment', 'assignee', 'controlRoom'])
            ->when($filters['room'] ?? null, fn ($q, $r) => $q->where('control_room_id', $r))
            ->when(($filters['sev'] ?? null) && $filters['sev'] !== 'ALL', fn ($q) => $q->where('severity', $filters['sev']))
            ->when($state === 'open', fn ($q) => $q->whereNull('cleared_at'))
            ->when($state === 'resolved', fn ($q) => $q->whereNotNull('cleared_at'))
            ->orderByRaw("case severity when 'critical' then 0 when 'warning' then 1 else 2 end")
            ->orderByDesc('triggered_at')
            ->paginate(50)->withQueryString();

        return view('alerts.index', [
            'alerts' => $alerts,
            'filters' => $filters + ['state' => $state],
            'rooms' => ControlRoom::accessibleBy($request->user())->orderBy('name')->get(),
            'assignees' => $team instanceof Team ? $team->allUsers()->sortBy('name')->values() : collect(),
        ]);
    }

    public function store(Request $request, ControlRoom $controlRoom): RedirectResponse
    {
        $this->authorize('create', [Alert::class, $controlRoom]);

        $validated = $request->validate([
            'severity' => ['required', 'string', Rule::in(Alert::SEVERITIES)],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'triggered_at' => ['required', 'date'],
        ]);

        $alert = Alert::query()->create($validated + ['control_room_id' => $controlRoom->id, 'source' => 'manual']);

        // EA-3 (S-12), EA-4 (E-02): only people who can see this room hear about it (never the whole team); critical alerts also go by
        // email to those whose setting asks for it.
        app(AlertNotifier::class)->raised($alert, $request->user());

        return back()->with('status', 'Alert raised.');
    }

    public function acknowledge(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorize('acknowledge', $alert);
        $outcome = $this->workflow->acknowledge($alert, $request->user(), $request->boolean('push'));

        return back()->with($outcome->requested && ! $outcome->pushed ? 'warning' : 'status', $outcome->message('Acknowledged.'));
    }

    public function assign(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorize('assign', $alert);
        // EA-8 (F-7): only a person who can see the room can be given its alert.
        $room = $alert->controlRoom;
        $assignableIds = $room->team->allUsers()->filter(fn (User $u) => $room->isAccessibleBy($u))->pluck('id')->all();
        $validated = $request->validate(['assigned_to' => ['required', 'integer', Rule::in($assignableIds)], 'note' => ['nullable', 'string', 'max:1000']]);
        $assignee = User::findOrFail($validated['assigned_to']);
        $this->workflow->assign($alert, $request->user(), $assignee, $validated['note'] ?? null);

        // EA-8 (E-2): the person it was given to is told (not when they gave it to themselves).
        if ($assignee->id !== $request->user()->id) {
            $assignee->notify(new AlertAssignedNotification($alert->fresh() ?? $alert, $request->user()->name));
        }

        return back()->with('status', 'Assigned.');
    }

    public function escalate(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorize('escalate', $alert);
        $validated = $request->validate(['note' => ['required', 'string', 'max:1000']]);

        // EA-8 (E-1): an alert escalated a moment ago is not escalated and mailed again by a second click (four clicks used to send four
        // notices and four emails to everyone eligible).
        if ($alert->escalated_at !== null && $alert->escalated_at->gt(now()->subMinutes(self::ESCALATION_COOLDOWN_MINUTES))) {
            return back()->with('warning', 'This alert was escalated '.$alert->escalated_at->diffForHumans().'. Everyone eligible has been told.');
        }

        $this->workflow->escalate($alert, $request->user(), $validated['note']);
        app(AlertNotifier::class)->escalated($alert->fresh() ?? $alert, $request->user());

        return back()->with('status', 'Escalated.');
    }

    public function resolve(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorize('resolve', $alert);
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $outcome = $this->workflow->resolve($alert, $request->user(), $validated['note'] ?? null, $request->boolean('push'));

        return back()->with($outcome->requested && ! $outcome->pushed ? 'warning' : 'status', $outcome->message('Resolved.'));
    }

    /** Legacy "clear" action kept for the room page. */
    public function update(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorize('resolve', $alert);
        $this->workflow->resolve($alert, $request->user(), 'Cleared from the control room page');

        return redirect()->route('control-rooms.show', $alert->controlRoom);
    }

    public function destroy(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorize('delete', $alert);
        $controlRoom = $alert->controlRoom;
        $alert->delete();

        return redirect()->route('control-rooms.show', $controlRoom);
    }
}
