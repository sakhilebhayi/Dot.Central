<?php

namespace App\Providers;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Listeners\AuditAccessChanges;
use App\Models\Agent;
use App\Models\AgentKnowledge;
use App\Models\Team;
use App\Models\User;
use App\Policies\AgentPolicy;
use App\Services\Rules\ExceptionShiftBlockers;
use App\Services\Shifts\ShiftBlockers;
use App\Support\EssentialCron;
use App\Support\Role;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ShiftBlockers::class, ExceptionShiftBlockers::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // EA-3 (S-08): access changes, sign-ins and refusals are audited.
        Event::subscribe(AuditAccessChanges::class);

        // EA-3 (S-07): one policy decides who shapes agents and their knowledge.
        Gate::policy(Agent::class, AgentPolicy::class);
        Gate::policy(AgentKnowledge::class, AgentPolicy::class);

        // /up checks the things a release can break (EA-2, O-04): the database answers a query and the cache
        // round-trips. A failure makes /up answer 500, which fails the deploy's health check.
        Event::listen(DiagnosingHealth::class, static function (): void {
            DB::select('select 1');
            $key = 'dot.health.'.bin2hex(random_bytes(4));
            Cache::put($key, 1, 10);
            if (Cache::pull($key) !== 1) {
                throw new \RuntimeException('Cache round-trip failed.');
            }
        });

        EssentialCron::listen();

        // R-50: Livewire updates from a page in the signed-in area carry that page's entitlement check with them.
        // R-81: and, ahead of it, the follow of the person's companies (does nothing unless DOTCONNECT_ENABLED). A page
        // without them carries neither.
        Livewire::addPersistentMiddleware([FollowBusinessContext::class, EnsureCompanyEntitled::class]);

        // Integration health is readable by supervisors and above; only
        // administrators act on it (docs/dot-central/07-security-and-permissions.md).
        Gate::define('view-health', function (User $user): bool {
            $team = $user->currentTeam;

            return $team instanceof Team && $user->hasAnyRoleOn($team, Role::Supervisor, Role::Manager, Role::Administrator);
        });

        Gate::define('export-reports', function (User $user): bool {
            $team = $user->currentTeam;

            return $team instanceof Team && $user->hasAnyRoleOn($team, Role::Supervisor, Role::Manager, Role::Administrator);
        });

        Gate::define('act-on-health', function (User $user): bool {
            $team = $user->currentTeam;

            return $team instanceof Team && $user->hasAnyRoleOn($team, Role::Administrator);
        });
    }
}
