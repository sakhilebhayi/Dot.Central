<?php

namespace App\Listeners;

use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use App\Services\Audits;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Jetstream\Events\InvitingTeamMember;
use Laravel\Jetstream\Events\TeamMemberAdded;
use Laravel\Jetstream\Events\TeamMemberRemoved;
use Laravel\Jetstream\Events\TeamMemberUpdated;
use Throwable;

/**
 * Records who gained, lost or changed access to the control room (EA-3, finding S-08): team membership and roles,
 * invitations, sign-ins and refused requests. The operational actions were already audited; access changes were not.
 * Writing an audit row can never break the action that caused it.
 */
class AuditAccessChanges
{
    public function __construct(private readonly Audits $audits) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(TeamMemberAdded::class, fn (TeamMemberAdded $e) => $this->membership('created', $e->team, $e->user, null, $this->role($e->team, $e->user)));
        $events->listen(TeamMemberRemoved::class, fn (TeamMemberRemoved $e) => $this->membership('deleted', $e->team, $e->user, 'member', null));
        $events->listen(TeamMemberUpdated::class, fn (TeamMemberUpdated $e) => $this->membership('updated', $e->team, $e->user, null, $this->role($e->team, $e->user)));
        $events->listen(InvitingTeamMember::class, fn (InvitingTeamMember $e) => $this->safely(fn () => $this->audits->record(
            'created', null, ['email' => ['old' => null, 'new' => $e->email], 'role' => ['old' => null, 'new' => $e->role]],
            entityType: 'team_invitation', team: $e->team,
        )));
        $events->listen(Login::class, fn (Login $e) => $e->user instanceof User ? $this->safely(fn () => $this->audits->record(
            'login', $e->user, entityType: 'session', actor: $e->user, automatic: false,
            team: $e->user->currentTeam instanceof Team ? $e->user->currentTeam : null,
        )) : null);
    }

    /** A refused request by a signed-in person, at most once a minute per person and address. */
    public function denied(Request $request): void
    {
        $user = $request->user();

        if (! $user instanceof User || ! Cache::add('audit:denied:'.$user->id.':'.sha1($request->path()), 1, 60)) {
            return;
        }

        $this->safely(fn () => $this->audits->record(
            'permission_denied', null, ['request' => ['old' => null, 'new' => $request->method().' /'.mb_substr($request->path(), 0, 200)]],
            entityType: 'request', actor: $user, automatic: false,
        ));
    }

    private function membership(string $action, Team $team, User $user, ?string $old, ?string $new): void
    {
        $this->safely(fn () => $this->audits->record(
            $action, $user, ['team_role' => ['old' => $old, 'new' => $new]], entityType: 'team_membership', team: $team,
        ));
    }

    private function role(Team $team, User $user): ?string
    {
        $role = Membership::query()->where('team_id', $team->id)->where('user_id', $user->id)->value('role');

        return is_string($role) ? $role : null;
    }

    private function safely(callable $write): void
    {
        try {
            $write();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
