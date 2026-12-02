<?php

namespace App\Policies;

use App\Models\Agent;
use App\Models\AgentKnowledge;
use App\Models\Team;
use App\Models\User;
use App\Support\Role;

/**
 * Who may shape the team's AI agents (EA-3, finding S-07).
 *
 * An agent's system prompt and knowledge are instructions every colleague's chat follows, so changing them is an
 * administrator's act, like changing a control room's settings. Every member of the team may use (chat with) the
 * team's active agents. Agent and AgentKnowledge are team-scoped, so another team's records never resolve here.
 */
class AgentPolicy
{
    public function view(User $user, Agent $agent): bool
    {
        return $this->member($user, $agent->team);
    }

    public function create(User $user): bool
    {
        return $this->administrator($user, $this->current($user));
    }

    public function update(User $user, Agent $agent): bool
    {
        return $this->administrator($user, $agent->team);
    }

    public function manageKnowledge(User $user, ?AgentKnowledge $knowledge = null): bool
    {
        return $this->administrator($user, ($knowledge !== null ? $knowledge->team : null) ?? $this->current($user));
    }

    private function current(User $user): ?Team
    {
        return $user->currentTeam instanceof Team ? $user->currentTeam : null;
    }

    private function member(User $user, ?Team $team): bool
    {
        return $team instanceof Team && $user->belongsToTeam($team);
    }

    private function administrator(User $user, ?Team $team): bool
    {
        return $team instanceof Team && $user->hasAnyRoleOn($team, Role::Administrator);
    }
}
