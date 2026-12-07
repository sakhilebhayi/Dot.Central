<?php

namespace App\Sso;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Central's users table. Matching rules and the claim flow live in
 * the package; this class only reads and writes users. It never touches a password, two-factor settings or tokens, and
 * with Dot Connect off (the default) no team or control-room membership either; with it on (R-81) the person joins the
 * companies InfoDot lists for them after signing in. The stored `infodot_user_uuid` and the email lock (R-52) are the same ones the
 * /auth/ecosystem fallback receiver uses.
 */
class CentralProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', strtolower($uuid))->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => strtolower($uuid)])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // Company teams are not in the OIDC token; the personal workspace is made at creation. R-81: with Dot Connect on,
        // the companies InfoDot lists are joined now, through the same sync the older sign-in uses, and the person opens
        // in the business they are working in. With Connect off this reads nothing and no team or control-room
        // membership is touched. If InfoDot cannot be asked they land where they were, and their next page asks again.
        if (! $user instanceof User) {
            return;
        }

        try {
            app(FollowInfoDotContext::class)($user, atSignIn: true);
            $user->unsetRelation('currentTeam');
        } catch (ConnectUnavailable $e) {
            Log::warning('Dot Connect: the business context could not be read at sign-in.', ['reason' => $e->reason]);
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        if ($user instanceof User) {
            Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
        }
    }
}
