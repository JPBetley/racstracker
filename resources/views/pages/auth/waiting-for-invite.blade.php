<x-layouts::auth :title="__('Waiting for an invite')">
    <div class="mt-4 flex flex-col gap-6">
        <div class="flex flex-col gap-2 text-center">
            <flux:heading size="lg">{{ __('You\'re signed up') }}</flux:heading>

            <flux:text>
                {{ __('An alliance admin needs to add you before you can see anything. Once they invite :email, the email will link you straight in.', ['email' => auth()->user()->email]) }}
            </flux:text>
        </div>

        <div class="flex flex-col items-center justify-between space-y-3">
            <flux:button :href="route('waiting-for-invite')" variant="primary" class="w-full" data-test="check-again-button">
                {{ __('Check again') }}
            </flux:button>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <flux:button variant="ghost" type="submit" class="cursor-pointer text-sm" data-test="logout-button">
                    {{ __('Log out') }}
                </flux:button>
            </form>
        </div>
    </div>
</x-layouts::auth>
