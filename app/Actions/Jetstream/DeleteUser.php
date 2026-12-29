<?php

namespace App\Actions\Jetstream;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;

class DeleteUser implements DeletesUsers
{
    /**
     * Create a new action instance.
     */
    public function __construct(protected DeletesTeams $deletesTeams) {}

    /**
     * Delete the given user.
     */
    public function delete(User $user): void
    {
        // EA-6 (D-01): deleting a person never deletes a company. A team that is more than their own space (it has other members,
        // control rooms, or comes from InfoDot) has to be handed to someone else first.
        DB::transaction(function () use ($user) {
            // The teams are held first: nobody joins one, and no room is made in it, between this look and the deletion.
            Team::query()->where('user_id', $user->id)->orderBy('id')->lockForUpdate()->pluck('id');
            $blockers = self::teamsNeedingAnOwner($user);

            if ($blockers !== []) {
                throw ValidationException::withMessages(['account' => 'You own '.implode(', ', $blockers).'. Hand ownership to someone else in Team settings first; deleting you would delete it with its control rooms.']);
            }

            // EA-8 (S-3): the IP addresses on this person's audit lines go with them (the line itself stays with the company).
            DB::table('audit_log')->where('user_id', $user->id)->update(['ip' => null]);

            $this->deleteTeams($user);
            $user->deleteProfilePhoto();
            $user->tokens->each->delete();
            $user->delete();
        });
    }

    /**
     * Names of the teams this person owns that must not be deleted with them.
     *
     * @return list<string>
     */
    public static function teamsNeedingAnOwner(User $user): array
    {
        return Team::query()->where('user_id', $user->id)
            ->get()
            ->filter(fn (Team $team) => ! $team->personal_team
                || $team->users()->where('users.id', '!=', $user->id)->exists()
                || $team->controlRooms()->exists()
                || ! empty($team->infodot_team_uuid))
            ->map(fn (Team $team) => $team->name)
            ->values()
            ->all();
    }

    /**
     * Delete the teams and team associations attached to the user.
     */
    protected function deleteTeams(User $user): void
    {
        $user->teams()->detach();

        $user->ownedTeams->each(function (Team $team) {
            $this->deletesTeams->delete($team);
        });
    }
}
