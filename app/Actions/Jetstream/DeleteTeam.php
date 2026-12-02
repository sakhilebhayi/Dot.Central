<?php

namespace App\Actions\Jetstream;

use App\Models\Team;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesTeams;

class DeleteTeam implements DeletesTeams
{
    public static function isACompany(Team $team): bool
    {
        return ! empty($team->infodot_team_uuid) || $team->controlRooms()->exists();
    }

    /**
     * Delete the given team.
     */
    public function delete(Team $team): void
    {
        // EA-8 (S-2): deleting a team deletes its control rooms and everything under them. A team that comes from InfoDot, or already
        // holds control rooms, is a company, not an empty space: it is not deleted from here.
        if (self::isACompany($team)) {
            throw ValidationException::withMessages(['team' => 'This team is a company with control rooms. It cannot be deleted from here; ask the Dot.Central operator.']);
        }

        $team->purge();
    }
}
