<?php

namespace App\Http\Controllers;

use App\Models\ControlRoom;
use App\Models\MinesConnection;
use App\Rules\IntegrationUrl;
use App\Support\Fresh;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Administrators configure a control room's Dot.Mines connection. The API
 * token is write-only: it is never echoed back and a blank submission keeps
 * the stored token.
 */
class MinesConnectionController extends Controller
{
    public function edit(Request $request, ControlRoom $controlRoom): View
    {
        $this->authorize('manage', $controlRoom);

        return view('control-rooms.connection', [
            'controlRoom' => $controlRoom,
            'connection' => $controlRoom->minesConnection,
            'timezones' => DateTimeZone::listIdentifiers(),
        ]);
    }

    public function update(Request $request, ControlRoom $controlRoom): RedirectResponse
    {
        $this->authorize('manage', $controlRoom);

        $validated = $request->validate([
            'base_url' => ['required', 'url', 'max:255', new IntegrationUrl],
            'mines_team_id' => ['nullable', 'integer', 'min:1'],
            'api_token' => ['nullable', 'string', 'max:2000'],
            'webhook_secret' => ['nullable', 'string', 'max:2000'],
            'provider_cadence_seconds' => ['required', 'integer', 'min:60', 'max:86400'],
            'timezone' => ['required', 'string', Rule::in(DateTimeZone::listIdentifiers())],
            'status' => ['nullable', Rule::in(['unverified', 'disabled'])],
        ]);

        // The room is held: two people who save it at the same moment both see what is really stored.
        Fresh::of($controlRoom, fn () => $this->store($controlRoom, $controlRoom->minesConnection()->first(), $validated));

        return redirect()->route('control-rooms.show', $controlRoom)->with('status', 'Dot.Mines connection saved.');
    }

    /** @param array<string, mixed> $validated */
    private function store(ControlRoom $controlRoom, ?MinesConnection $existing, array $validated): void
    {
        $baseUrl = rtrim($validated['base_url'], '/');

        // EA-3 (S-04): the stored token is never sent to a new address on its own. Changing the address means typing
        // the token again, so whoever moves the connection must already hold the credential.
        if ($existing !== null && $existing->api_token !== null && $existing->base_url !== $baseUrl && ($validated['api_token'] ?? '') === '') {
            throw ValidationException::withMessages(['api_token' => 'Enter the API token again: the address changed, and the saved token is never sent to a new address.']);
        }

        $attributes = [
            'base_url' => $baseUrl,
            'mines_team_id' => $validated['mines_team_id'] ?? null,
            'provider_cadence_seconds' => $validated['provider_cadence_seconds'],
            'timezone' => $validated['timezone'],
        ];

        if (($validated['api_token'] ?? '') !== '') {
            $attributes['api_token'] = $validated['api_token'];
            // A new credential starts unverified until a sync confirms it.
            $attributes['status'] = 'unverified';
            $attributes['consecutive_failures'] = 0;
            $attributes['last_error'] = null;
        }

        if (($validated['webhook_secret'] ?? '') !== '') {
            $attributes['webhook_secret'] = $validated['webhook_secret'];
        }

        if (isset($validated['status'])) {
            $attributes['status'] = $validated['status'];
        }

        $connection = $existing ?? new MinesConnection(['control_room_id' => $controlRoom->id]);
        $connection->fill($attributes)->save();
    }
}
