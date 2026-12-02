<x-form-section submit="save">
    <x-slot name="title">{{ __('Alert email') }}</x-slot>

    <x-slot name="description">
        {{ __('Which alerts in your control rooms reach you by email. You always see every alert in the bell.') }}
    </x-slot>

    <x-slot name="form">
        <div class="col-span-6 sm:col-span-4">
            <x-label for="alertEmail" value="{{ __('Send me email for') }}" />
            <select id="alertEmail" wire:model="alertEmail" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                <option value="critical">{{ __('Critical alerts and escalations') }}</option>
                <option value="warning">{{ __('Warnings, critical alerts and escalations') }}</option>
                <option value="off">{{ __('No alert email') }}</option>
            </select>
            <x-input-error for="alertEmail" class="mt-2" />
        </div>
    </x-slot>

    <x-slot name="actions">
        <x-action-message class="me-3" on="saved" role="status">{{ __('Saved.') }}</x-action-message>
        <x-button>{{ __('Save') }}</x-button>
    </x-slot>
</x-form-section>
