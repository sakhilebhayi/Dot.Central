<?php

namespace App\Livewire\Profile;

use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Livewire\Component;

/**
 * EA-6 (D-01): account deletion that works for people who sign in through InfoDot. Jetstream's form asks for a password these people
 * never set, so it could not be used. Here the person types their own email address to confirm, and the same deletion action runs
 * (it refuses while they own a company that someone else would lose). Their InfoDot account is not touched: that belongs to InfoDot.
 */
class DeleteAccountForm extends Component
{
    public bool $confirming = false;

    public string $email = '';

    public function confirm(): void
    {
        $this->resetErrorBag();
        $this->email = '';
        $this->confirming = true;
    }

    public function deleteAccount(Request $request, DeletesUsers $deleter, StatefulGuard $auth)
    {
        $this->resetErrorBag();
        $user = Auth::user();

        if (strcasecmp(trim($this->email), (string) $user->email) !== 0) {
            throw ValidationException::withMessages(['email' => 'Type your email address exactly as shown to confirm.']);
        }

        try {
            $deleter->delete($user->fresh());
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['email' => $e->errors()['account'] ?? ['This account cannot be deleted yet.']]);
        }

        $auth->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect(config('fortify.redirects.logout') ?? '/');
    }

    public function render()
    {
        return view('profile.delete-account-form');
    }
}
