<?php

namespace App\Http\Controllers;

use App\Models\ControlRoom;
use App\Models\DispatchDecision;
use App\Support\Fresh;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Minimal CRUD (create + delete) for dispatch decisions, nested under a
 * control room. No update endpoint — decisions are treated as an
 * append-only log in this MVP, matching their "unit of record" role.
 */
class DispatchDecisionController extends Controller
{
    public function store(Request $request, ControlRoom $controlRoom): RedirectResponse
    {
        $this->authorize('create', [DispatchDecision::class, $controlRoom]);

        $validated = $request->validate([
            'workflow_type' => ['required', 'string', 'in:'.implode(',', DispatchDecision::WORKFLOW_TYPES)],
            'decided_at' => ['required', 'date'],
            'summary' => ['nullable', 'string', 'max:2000'],
        ]);

        // The number is read and used while the room is held, so two decisions never want the same one.
        Fresh::of($controlRoom, fn () => $controlRoom->dispatchDecisions()->create([
            'workflow_type' => $validated['workflow_type'],
            'sequence' => $controlRoom->dispatchDecisions()->max('sequence') + 1,
            'decided_at' => $validated['decided_at'],
            'decided_by_user_id' => $request->user()->id,
            'summary' => $validated['summary'] ?? null,
        ]));

        return redirect()->route('control-rooms.show', $controlRoom);
    }

    public function destroy(Request $request, DispatchDecision $dispatchDecision): RedirectResponse
    {
        $this->authorize('delete', $dispatchDecision);
        $controlRoom = $dispatchDecision->controlRoom;

        $dispatchDecision->delete();

        return redirect()->route('control-rooms.show', $controlRoom);
    }
}
