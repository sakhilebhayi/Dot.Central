<?php

namespace App\Livewire\Profile;

use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * EA-4 (E-04): each person chooses which alerts reach them by email. The in-app notice always arrives; this only sets the email.
 */
class AlertEmailForm extends Component
{
    public string $alertEmail = 'critical';

    public function mount(): void
    {
        $this->alertEmail = (string) (auth()->user()->alert_email ?? 'critical');
    }

    public function save(): void
    {
        $this->validate(['alertEmail' => ['required', Rule::in(User::ALERT_EMAIL_CHOICES)]]);

        auth()->user()->forceFill(['alert_email' => $this->alertEmail])->save();

        $this->dispatch('saved');
    }

    public function render()
    {
        return view('profile.alert-email-form');
    }
}
