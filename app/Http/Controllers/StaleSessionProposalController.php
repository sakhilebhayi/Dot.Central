<?php

namespace App\Http\Controllers;

use App\Models\StaleSessionProposal;
use App\Support\Fresh;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Resolves a StaleSessionProposal (opened by central:scan-stale-sessions
 * when an active operator session has logged no dispatch activity for a
 * while). Resolving a proposal is a supervisory action
 * (StaleSessionProposalPolicy@resolve).
 */
class StaleSessionProposalController extends Controller
{
    public function end(Request $request, StaleSessionProposal $staleSessionProposal): RedirectResponse
    {
        $this->authorize('resolve', $staleSessionProposal);
        $controlRoom = $staleSessionProposal->controlRoom;

        $this->settle($staleSessionProposal, $request, 'ended');

        return redirect()->route('control-rooms.show', $controlRoom);
    }

    public function dismiss(Request $request, StaleSessionProposal $staleSessionProposal): RedirectResponse
    {
        $this->authorize('resolve', $staleSessionProposal);
        $controlRoom = $staleSessionProposal->controlRoom;

        $this->settle($staleSessionProposal, $request, 'dismissed');

        return redirect()->route('control-rooms.show', $controlRoom);
    }

    /** The first answer counts: a session is not ended by one supervisor after another dismissed the proposal. */
    private function settle(StaleSessionProposal $proposal, Request $request, string $status): void
    {
        Fresh::of($proposal, function () use ($proposal, $request, $status): void {
            if ($proposal->status !== 'pending') {
                return;
            }

            if ($status === 'ended') {
                $proposal->operatorSession()->whereNull('ended_at')->update(['ended_at' => now()]);
            }
            $proposal->update(['status' => $status, 'resolved_at' => now(), 'resolved_by' => $request->user()->id]);
        });
    }
}
