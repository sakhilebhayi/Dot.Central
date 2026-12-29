<?php

namespace App\Http\Controllers;

use App\Models\ControlRoom;
use App\Models\User;
use App\Services\Audits;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Administrators assign team members to a control room (site scope).
 */
class ControlRoomMemberController extends Controller
{
    public function store(Request $request, ControlRoom $controlRoom, Audits $audits): RedirectResponse
    {
        $this->authorize('manage', $controlRoom);

        $teamUserIds = $controlRoom->team->allUsers()->pluck('id')->all();

        $validated = $request->validate([
            'user_id' => ['required', 'integer', Rule::in($teamUserIds)],
        ]);

        try {
            $added = $controlRoom->users()->syncWithoutDetaching([$validated['user_id']])['attached'];
        } catch (UniqueConstraintViolationException) {
            $added = []; // added at the same moment by someone else, and audited there
        }

        // EA-3 (S-08): who may see a room is an access change, audited like one.
        if ($added !== []) {
            $audits->record('created', $controlRoom, ['member' => ['old' => null, 'new' => (int) $validated['user_id']]], entityType: 'control_room_member');
        }

        return redirect()->route('control-rooms.show', $controlRoom);
    }

    public function destroy(Request $request, ControlRoom $controlRoom, User $user, Audits $audits): RedirectResponse
    {
        $this->authorize('manage', $controlRoom);

        if ($controlRoom->users()->detach($user->id) > 0) {
            $audits->record('deleted', $controlRoom, ['member' => ['old' => $user->id, 'new' => null]], entityType: 'control_room_member');
        }

        return redirect()->route('control-rooms.show', $controlRoom);
    }
}
