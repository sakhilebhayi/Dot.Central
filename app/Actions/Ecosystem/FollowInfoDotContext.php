<?php

namespace App\Actions\Ecosystem;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a person's companies here in step with InfoDot while they work, not only when they sign in (R-81).
 *
 * The central sign-in says who the person is and nothing about their companies. This reads the rest from InfoDot (the
 * package keeps the answer for a minute) and, when the answer differs from the one applied last:
 * - joins the person to the companies InfoDot lists, with InfoDot's role and name, through the same sync the older
 *   sign-in uses (SyncTeamsFromInfoDot: an owner or administrator creates the company's team here, a member joins one
 *   that exists, a company that may not use Dot.Central is left exactly as it is);
 * - for a company they hold here that InfoDot no longer lists, asks InfoDot's membership question through
 *   ApplyInfoDotMembership, the removal the company check has used since EA-3. So leaving always happens one way and
 *   never on this answer alone: only a clear "not a member" detaches the person from the team AND from every control
 *   room of that team, moves them to their own workspace, and writes the audit entry; an unclear answer changes
 *   nothing; a team the person owns here is never detached (it is logged for an administrator instead).
 *
 * Nothing else about the company changes when a person leaves: its control rooms, shifts, line-ups, alerts,
 * exceptions, agents, the Dot.Mines and Dot.Memory connections and every audit line that names the person stay as
 * they are. Control-room roles, policies and the operator and owner views are not touched here at all.
 *
 * An ordinary page load costs two cache reads here (the answer the package holds, the fingerprint applied last) and no
 * write: the sync runs only when the answer changed. While a company InfoDot no longer lists is still held here (the
 * membership question gave no clear answer), the answer is applied again after a minute instead of being kept for the
 * day.
 *
 * The business InfoDot says is active becomes the current team at sign-in only. During a session the person stays
 * where they are unless they lose that company.
 */
class FollowInfoDotContext
{
    /** Connect is off, the account is not linked to InfoDot, or InfoDot does not know the person: nothing was read or changed. */
    public const SKIPPED = 'skipped';

    public const UNCHANGED = 'unchanged';

    public const APPLIED = 'applied';

    /** InfoDot says the person is suspended or unverified: the caller ends the session. */
    public const ENDED = 'ended';

    /** How long an applied answer is remembered, and how soon one that left something unsettled is applied again. */
    private const SETTLED_SECONDS = 86400;

    private const UNSETTLED_SECONDS = 60;

    public function __construct(
        private readonly PersonContext $context,
        private readonly SyncTeamsFromInfoDot $sync,
        private readonly ApplyInfoDotMembership $membership,
    ) {}

    /**
     * @throws ConnectUnavailable when InfoDot cannot be reached and no recent answer is held
     */
    public function __invoke(User $user, bool $atSignIn = false): string
    {
        $uuid = (string) $user->infodot_user_uuid;

        if (! Connect::enabled() || $uuid === '') {
            return self::SKIPPED;
        }

        $context = $this->context->for($uuid);

        if ($context === null) {
            return self::SKIPPED;
        }

        if (($context['person']['status'] ?? null) !== 'active') {
            return self::ENDED;
        }

        $identity = self::identity($context);
        $fingerprint = hash('sha256', (string) json_encode($identity));
        $key = self::appliedKey($user);

        if (! $atSignIn && Cache::get($key) === $fingerprint) {
            return self::UNCHANGED;
        }

        ($this->sync)($user, $identity, followActive: $atSignIn, revoke: false);

        $listed = array_column($identity['teams'], 'uuid');

        foreach ($this->unlisted($user, $listed) as $team) {
            ($this->membership)($user, $team);
        }

        // What InfoDot says about the personal workspace is kept for the session, as the older sign-in keeps it.
        if (request()->hasSession()) {
            $personal = self::personalAnswer($identity);

            if ($personal === null) {
                request()->session()->forget(EnsureCompanyEntitled::PERSONAL);
            } else {
                request()->session()->put(EnsureCompanyEntitled::PERSONAL, $personal);
            }
        }

        Cache::put($key, $fingerprint, $this->unlisted($user, $listed, heldByOthers: true) === [] ? self::SETTLED_SECONDS : self::UNSETTLED_SECONDS);

        return self::APPLIED;
    }

    /** Where the fingerprint of the answer applied last for a person is kept. */
    public static function appliedKey(User $user): string
    {
        return 'dotconnect:applied:'.$user->getKey();
    }

    /**
     * The companies the person holds here that InfoDot's answer does not list.
     *
     * @param  list<string>  $listed
     * @param  bool  $heldByOthers  leave out the companies the person owns here: an owner is never detached
     * @return list<Team>
     */
    private function unlisted(User $user, array $listed, bool $heldByOthers = false): array
    {
        $user->unsetRelation('teams')->unsetRelation('ownedTeams');

        return $user->allTeams()
            ->filter(fn (Team $team) => ! $team->personal_team && filled($team->infodot_team_uuid) && ! in_array($team->infodot_team_uuid, $listed, true))
            ->reject(fn (Team $team) => $heldByOthers && $team->user_id === $user->id)
            ->values()
            ->all();
    }

    /**
     * InfoDot's answer about the person's personal workspace: true only when it may use Dot.Central, null when the
     * answer lists no personal workspace.
     *
     * @param  array{teams: list<array{uuid: string, name: string, personal: bool, role: string, entitled: bool, access: ?string}>, current_team_uuid: ?string}  $identity
     */
    private static function personalAnswer(array $identity): ?bool
    {
        foreach ($identity['teams'] as $team) {
            if ($team['personal']) {
                return $team['entitled'];
            }
        }

        return null;
    }

    /**
     * The context in the shape the sign-in sync already reads: one entry per company with the role older platforms
     * understand and whether the company may use Dot.Central.
     *
     * @param  array<string, mixed>  $context
     * @return array{teams: list<array{uuid: string, name: string, personal: bool, role: string, entitled: bool, access: ?string}>, current_team_uuid: ?string}
     */
    private static function identity(array $context): array
    {
        $teams = [];

        foreach ((array) ($context['companies'] ?? []) as $company) {
            if (! is_array($company) || blank($company['uuid'] ?? null)) {
                continue;
            }

            $teams[] = [
                'uuid' => (string) $company['uuid'],
                'name' => (string) ($company['name'] ?? ''),
                'personal' => (bool) ($company['personal'] ?? false),
                'role' => (string) ($company['role'] ?? ''),
                'entitled' => ($company['access']['allowed'] ?? false) === true,
                'access' => is_string($company['access']['reason'] ?? null) ? $company['access']['reason'] : null,
            ];
        }

        $active = $context['active_company_uuid'] ?? null;

        return ['teams' => $teams, 'current_team_uuid' => is_string($active) && $active !== '' ? $active : null];
    }
}
