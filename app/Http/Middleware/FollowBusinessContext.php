<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Team;
use App\Models\User;
use App\Support\EntitlementRefusal;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies and roles follow InfoDot within about a minute, instead of only
 * at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, the request has the browser session, carries no bearer token, someone
 * is signed in with that session and their account is linked to InfoDot. With the switch off the first line returns:
 * nobody is looked up, nothing is read from the cache and InfoDot is not asked.
 *
 * It sits exactly where the company check (EnsureCompanyEntitled) sits, one place ahead of it: on the signed-in route
 * group (routes/web.php), on Jetstream's own pages (config/jetstream.php) and among Livewire's persistent middleware
 * (AppServiceProvider), so a component update from one of those pages follows too. The company check therefore always
 * reads a membership the person still has. It is deliberately NOT in the web group and not on the API: the home page,
 * sign-in and sign-out, the hand-off receiver, the cookie page, the CSP report, the Dot.Mines webhook, the Guardian
 * report, /up and /up/scheduler, /api/user (bearer tokens) and Dot Connect's own routes never reach this class.
 * Jetstream's group also holds the two public legal pages (PUBLIC_PAGES): they are passed through before anyone is
 * looked up, so a remembered browser resolves nobody there.
 *
 * No page timer is passed through. Central's three timers (the fleet board every 15 seconds, the overview every 30,
 * the bell every 60) cost two cache reads each when nothing changed, and the fleet board authorises its control room
 * only when the page opens, so a timer that skipped the follow would miss a removal.
 *
 * A person who has just lost the company they were working in is refused exactly as the company check refuses them
 * (the "no longer a member" page, or 403 on a Livewire update, so no component action runs), except on the routes
 * that check never blocks; their next request is in their own workspace.
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Central is not one of
 * the platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). The failure is
 * logged once and InfoDot is not asked again for that person for a minute. A person InfoDot has suspended is signed out.
 */
class FollowBusinessContext
{
    /** Public pages inside Jetstream's route group: nobody is looked up there. */
    public const PUBLIC_PAGES = ['terms.show', 'policy.show'];

    /** How long InfoDot is left alone for a person after it could not be reached. */
    public const UNREACHABLE_SECONDS = 60;

    public function __construct(private readonly FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Connect::enabled() || ! $request->hasSession() || filled($request->bearerToken()) || $request->routeIs(...self::PUBLIC_PAGES)) {
            return $next($request);
        }

        // The browser session's person: the signed-in routes use `auth:sanctum`, and only a session counts here.
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        $unreachable = self::unreachableKey($user);

        if (Cache::has($unreachable)) {
            return $next($request);
        }

        $workingIn = $user->current_team_id;

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Cache::put($unreachable, true, self::UNREACHABLE_SECONDS);
            Log::warning('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome === FollowInfoDotContext::APPLIED) {
            $user->unsetRelation('currentTeam');

            if ($workingIn !== null && $user->current_team_id !== $workingIn && ! $request->routeIs(...EnsureCompanyEntitled::EXEMPT)) {
                return $this->refuse($request, $user, Team::query()->find($workingIn));
            }
        }

        return $next($request);
    }

    /** Where "InfoDot could not be reached just now" is kept for a person. */
    public static function unreachableKey(User $user): string
    {
        return 'dotconnect:unreachable:'.$user->getKey();
    }

    /** As EnsureCompanyEntitled tells it: Livewire hands a persistent middleware a copy of the page's request. */
    private function isLivewire(Request $request): bool
    {
        return $request->headers->has('X-Livewire') || request()->headers->has('X-Livewire') || $request->is('livewire/*', 'livewire-*/*');
    }

    /** The company check's own refusal for someone InfoDot no longer lists (EnsureCompanyEntitled, EA-3 S-01). */
    private function refuse(Request $request, User $user, ?Team $lost): Response
    {
        // Livewire drops a persistent middleware's non-redirect response and runs the update, so it must abort.
        if ($this->isLivewire($request)) {
            abort(403);
        }

        return EntitlementRefusal::response('not_a_member', $lost?->name, $user->allTeams()->reject(fn ($other) => $other->id === $lost?->id));
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($this->isLivewire($request)) {
            abort(401, 'Unauthenticated.');
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
