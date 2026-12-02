<x-app-layout>
    <div style="padding:2rem 2.5rem;max-width:520px;">
        <h1 style="font-family:var(--font-display);font-size:1.4rem;font-weight:800;color:var(--text-primary);margin:0 0 1.5rem;">Edit Control Room</h1>

        <x-validation-errors class="mb-4" />

        <form method="POST" action="{{ route('control-rooms.update', $controlRoom) }}">
            @csrf
            @method('PUT')

            <div style="margin-bottom:1rem;">
                <x-label for="name" value="Name" />
                <x-input id="name" name="name" type="text" class="mt-1 block w-full" value="{{ old('name', $controlRoom->name) }}" required autofocus />
            </div>


            <div style="margin-bottom:1.5rem;">
                <label style="display:flex;align-items:center;gap:0.5rem;font-size:0.85rem;color:var(--text-secondary);">
                    <input type="checkbox" name="is_active" value="1" {{ $controlRoom->is_active ? 'checked' : '' }} />
                    Active
                </label>
            </div>

            <x-button>Save Changes</x-button>
        </form>

        <form method="POST" action="{{ route('control-rooms.destroy', $controlRoom) }}" style="margin-top:2rem;" data-confirm="Delete this control room and all its dispatch decisions, alerts, and operator sessions?">
            @csrf
            @method('DELETE')
            <div style="margin-bottom:0.75rem;">
                <x-label for="confirm_name" value="Type {{ $controlRoom->name }} to confirm" />
                <x-input id="confirm_name" name="confirm_name" type="text" autocomplete="off" required style="margin-top:0.25rem;display:block;width:100%;" />
                <x-input-error for="confirm_name" style="margin-top:0.25rem;" />
            </div>
            <x-danger-button type="submit">Delete Control Room</x-danger-button>
        </form>
    </div>
</x-app-layout>
