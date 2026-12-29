<?php

namespace App\Actions\Ecosystem;

use App\Models\ControlRoom;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use App\Services\Audits;
use App\Services\InfoDot\CompanyMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Makes a person's membership of a company here follow InfoDot while they work (EA-3, finding S-01).
 *
 * On the central sign-in path the ID token carries no companies, so nothing used to remove an offboarded person:
 * they kept their team role and control-room access indefinitely. The entitlement middleware now asks InfoDot, through
 * a one-minute cache, whether the person is still in the company whose control room they are working in:
 * - "not a member": the person is detached from the team and from every control room of that team, the team stops
 *   being their current one, and the change is audited. A local owner cannot be detached (the team would be orphaned);
 *   they are refused instead and the case is logged for an administrator.
 * - "member" with a role: the local role follows InfoDot (owner/admin → administrator, editor → operator, anything
 *   else → manager, as in SyncTeamsFromInfoDot), audited when it changes.
 * - "unknown" (InfoDot unreachable, not configured, an older InfoDot): nothing changes. Access is never removed on a
 *   guess.
 */
class ApplyInfoDotMembership
{
    public const REMOVED = 'removed';

    public const OWNER_REFUSED = 'owner_refused';

    public const KEPT = 'kept';

    public function __construct(private readonly CompanyMembership $membership, private readonly Audits $audits) {}

    /** @return self::REMOVED|self::OWNER_REFUSED|self::KEPT */
    public function __invoke(User $user, Team $team): string
    {
        $person = (string) $user->infodot_user_uuid;

        if ($team->personal_team || blank($team->infodot_team_uuid) || $person === '') {
            return self::KEPT;
        }

        $answer = $this->membership->of((string) $team->infodot_team_uuid, $person);

        if ($answer['state'] === CompanyMembership::NOT_MEMBER) {
            return $this->remove($user, $team);
        }

        if ($answer['state'] === CompanyMembership::MEMBER && $answer['role'] !== null && $team->user_id !== $user->id) {
            $this->followRole($user, $team, SyncTeamsFromInfoDot::localRole($answer['role']));
        }

        return self::KEPT;
    }

    private function remove(User $user, Team $team): string
    {
        if ($team->user_id === $user->id) {
            Log::warning('InfoDot says the local owner of a company is no longer a member; access refused, team kept.', ['team_id' => $team->id, 'user_id' => $user->id]);

            return self::OWNER_REFUSED;
        }

        if (! $user->belongsToTeam($team)) {
            return self::REMOVED;
        }

        DB::transaction(function () use ($user, $team) {
            // Two pages that load at once both hear it; the first one takes the membership away and writes it down.
            if (Membership::query()->where('team_id', $team->id)->where('user_id', $user->id)->lockForUpdate()->first() === null) {
                return;
            }

            $rooms = ControlRoom::withoutGlobalScopes()->where('team_id', $team->id)->pluck('id');
            $user->controlRooms()->detach($rooms->all());
            $team->users()->detach($user->id);

            if ($user->current_team_id === $team->id) {
                $personal = $user->allTeams()->first(fn ($t) => $t->personal_team && $t->user_id === $user->id);
                $user->forceFill(['current_team_id' => $personal instanceof Team ? $personal->id : null])->save();
            }

            $this->audits->record('deleted', $user, ['team_membership' => ['old' => $team->id, 'new' => null]],
                reason: 'InfoDot reports the person is no longer a member of the company', actor: null, automatic: true,
                entityType: 'team_membership', team: $team);
        });

        $user->unsetRelation('teams')->unsetRelation('currentTeam');

        return self::REMOVED;
    }

    private function followRole(User $user, Team $team, string $role): void
    {
        $current = Membership::query()->where('team_id', $team->id)->where('user_id', $user->id)->value('role');

        if ($current === null || $current === $role) {
            return;
        }

        if (Membership::query()->where('team_id', $team->id)->where('user_id', $user->id)->where('role', $current)->update(['role' => $role]) !== 1) {
            return; // another page of theirs has just done it
        }
        $this->audits->record('updated', $user, ['team_role' => ['old' => $current, 'new' => $role]],
            reason: 'Role follows InfoDot', actor: null, automatic: true, entityType: 'team_membership', team: $team);
        $user->unsetRelation('teams');
    }
}
