<x-action-section>
    <x-slot name="title">{{ __('Delete Account') }}</x-slot>

    <x-slot name="description">{{ __('Remove your account from Dot.Central.') }}</x-slot>

    <x-slot name="content">
        <div class="max-w-xl text-sm text-gray-600 dark:text-gray-400">
            {{ __('Deleting your account removes you and your own data from Dot.Central. The records you made for a company (shifts, line-ups, audit lines) stay with the company, with your name taken off. Your InfoDot account is not deleted; manage that in InfoDot. If you own a company here you must hand it to someone else first.') }}
        </div>

        <div class="mt-5">
            <x-danger-button wire:click="confirm" wire:loading.attr="disabled">{{ __('Delete Account') }}</x-danger-button>
        </div>

        <x-dialog-modal wire:model.live="confirming">
            <x-slot name="title">{{ __('Delete Account') }}</x-slot>

            <x-slot name="content">
                {{ __('To confirm, type your email address:') }} <strong>{{ auth()->user()->email }}</strong>

                <div class="mt-4">
                    <x-label for="delete-email" value="{{ __('Your email address') }}" class="sr-only" />
                    <x-input id="delete-email" type="email" class="mt-1 block w-3/4" autocomplete="off" wire:model="email" wire:keydown.enter="deleteAccount" />
                    <x-input-error for="email" class="mt-2" />
                </div>
            </x-slot>

            <x-slot name="footer">
                <x-secondary-button wire:click="$toggle('confirming')" wire:loading.attr="disabled">{{ __('Cancel') }}</x-secondary-button>
                <x-danger-button class="ms-3" wire:click="deleteAccount" wire:loading.attr="disabled">{{ __('Delete Account') }}</x-danger-button>
            </x-slot>
        </x-dialog-modal>
    </x-slot>
</x-action-section>
