<x-guest-layout>
    <div class="min-h-screen flex flex-col items-center px-4 pt-6 pb-16 sm:pt-10">
        <x-authentication-card-logo />

        <main id="main" class="w-full sm:max-w-2xl mt-6 rounded-xl border border-[var(--line)] shadow-2xl overflow-hidden p-6 sm:p-10" style="background: var(--panel);">
            <h1 class="text-2xl font-semibold mb-4" style="color: var(--paper);">Terms of Service</h1>
            <div class="prose prose-invert max-w-none prose-a:text-[var(--gold)]" style="color: var(--paper);">
                {!! $terms !!}
            </div>
        </main>
    </div>
</x-guest-layout>
