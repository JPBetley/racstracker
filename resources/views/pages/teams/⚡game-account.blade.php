<?php

use App\Enums\GameBindingStatus;
use App\Jobs\GameAccounts\RedeemBindCode;
use App\Jobs\GameAccounts\SendBindCode;
use App\Jobs\GameAccounts\TestGameAccount;
use App\Models\GameAccount;
use App\Models\GameAccountBinding;
use App\Models\Team;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Walks a team admin through binding the game account the queued syncs log in as.
 *
 * Before a bind exists the wizard tracks its place in $phase. Once a code has been
 * requested the GameAccountBinding row drives it, and its id rides in the URL so a
 * refresh (or a trip to the email app) lands back on the same step.
 */
new #[Title('Game Account')] class extends Component
{
    /**
     * How many codes one team may request per window, so the wizard cannot be used to flood an inbox.
     */
    private const int MAX_CODES = 5;

    private const int CODE_WINDOW_SECONDS = 600;

    #[Url(as: 'setup')]
    public ?int $bindingId = null;

    /** overview, prepare or email: where the wizard is before a bind exists. */
    public string $phase = 'overview';

    public bool $acknowledged = false;

    public string $email = '';

    public string $code = '';

    public function mount(): void
    {
        Gate::authorize('update', $this->team);

        if ($this->bindingId !== null && $this->binding === null) {
            $this->bindingId = null;
        }
    }

    /**
     * Open the wizard at its first step.
     */
    public function start(): void
    {
        Gate::authorize('update', $this->team);

        $this->reset('bindingId', 'acknowledged', 'code');
        $this->phase = 'prepare';
    }

    /**
     * Leave the "before you start" step once the admin has read the consequences.
     */
    public function prepared(): void
    {
        $this->validate(['acknowledged' => ['accepted']], [
            'acknowledged.accepted' => __('Please confirm you have read the above before continuing.'),
        ]);

        $this->phase = 'email';
    }

    /**
     * Ask the game to email a verification code, from a brand-new device.
     */
    public function sendCode(): void
    {
        Gate::authorize('update', $this->team);

        $this->email = trim($this->email);
        $this->validate(['email' => ['required', 'email', 'max:255']]);

        $key = 'game-bind-code:'.$this->team->id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_CODES)) {
            $this->addError('email', __('Too many codes requested. Try again in :minutes minutes.', [
                'minutes' => (int) ceil(RateLimiter::availableIn($key) / 60),
            ]));

            return;
        }

        RateLimiter::hit($key, self::CODE_WINDOW_SECONDS);

        $binding = $this->team->gameAccountBindings()->create([
            'user_id' => Auth::id(),
            'email' => $this->email,
            'status' => GameBindingStatus::SendingCode,
        ]);

        SendBindCode::dispatch($binding);

        $this->bindingId = $binding->id;
        $this->code = '';
        unset($this->binding);
    }

    /**
     * Ask for another code to the same address, from a new guest device.
     *
     * The game matches codes by email, so an earlier code keeps working; it may also
     * ignore a repeat request that comes soon after the last one.
     */
    public function resendCode(): void
    {
        $this->email = (string) $this->binding?->email;

        $this->sendCode();
    }

    /**
     * Go back and use a different email address.
     */
    public function changeEmail(): void
    {
        $this->email = (string) $this->binding?->email;
        $this->reset('bindingId', 'code');
        $this->phase = 'email';
    }

    /**
     * Hand the emailed code to the queue to redeem for the account's credentials.
     */
    public function redeemCode(): void
    {
        Gate::authorize('update', $this->team);

        $binding = $this->binding;

        if ($binding?->status !== GameBindingStatus::CodeSent) {
            return;
        }

        $this->code = preg_replace('/\s+/', '', $this->code);
        $this->validate(['code' => ['required', 'string', 'alpha_num', 'max:12']], [
            'code.required' => __('Enter the code from the email.'),
        ]);

        $binding->update(['status' => GameBindingStatus::Verifying, 'error' => null]);

        RedeemBindCode::dispatch($binding, $this->code);

        unset($this->binding);
    }

    /**
     * Log the bound account in once to prove the credentials and find its alliance.
     */
    public function testConnection(): void
    {
        Gate::authorize('update', $this->team);

        $binding = $this->binding;

        if (! in_array($binding?->status, [GameBindingStatus::Bound, GameBindingStatus::Ready], true)) {
            return;
        }

        $binding->update(['status' => GameBindingStatus::Testing, 'error' => null]);

        TestGameAccount::dispatch($binding);

        unset($this->binding);
    }

    /**
     * Point the team at the alliance the connection test found.
     */
    public function useAllianceId(): void
    {
        Gate::authorize('update', $this->team);

        $allianceId = mb_strtolower((string) $this->binding?->alliance_id);

        if (preg_match('/^[0-9a-f]{32}$/', $allianceId) !== 1) {
            Flux::toast(variant: 'danger', text: __('The game reported an alliance ID this app does not recognize.'));

            return;
        }

        $this->team->update(['alliance_id' => $allianceId]);
        unset($this->team);

        Flux::toast(variant: 'success', text: __('Alliance ID saved.'));
    }

    /**
     * Close the wizard and return to the overview.
     */
    public function finish(): void
    {
        $this->reset('bindingId', 'acknowledged', 'email', 'code');
        $this->phase = 'overview';
        unset($this->account);
    }

    /**
     * Forget the bound account. The game keeps the device; the syncs just stop using it.
     */
    public function disconnect(): void
    {
        Gate::authorize('update', $this->team);

        $this->team->gameAccount()->delete();
        unset($this->account);

        Flux::toast(variant: 'success', text: __('Game account disconnected. Syncs will stop until a new one is set up.'));
    }

    /**
     * Called by the poll while a job is in flight; gives up on a job that has gone quiet.
     */
    public function checkProgress(): void
    {
        $binding = $this->binding;

        if ($binding?->isStale()) {
            $binding->fail(__('The game took too long to answer. Please try again.'));
        }

        unset($this->binding, $this->account);
    }

    #[Computed]
    public function team(): Team
    {
        return Auth::user()->currentTeam;
    }

    #[Computed]
    public function binding(): ?GameAccountBinding
    {
        return $this->bindingId === null
            ? null
            : $this->team->gameAccountBindings()->find($this->bindingId);
    }

    #[Computed]
    public function account(): ?GameAccount
    {
        return $this->team->gameAccount()->first();
    }

    /**
     * The wizard step on screen: 0 for the overview, then 1 to 4.
     */
    #[Computed]
    public function step(): int
    {
        return match ($this->binding?->status) {
            null => match ($this->phase) {
                'prepare' => 1,
                'email' => 2,
                default => 0,
            },
            GameBindingStatus::SendingCode, GameBindingStatus::Failed => 2,
            GameBindingStatus::CodeSent, GameBindingStatus::Verifying => 3,
            default => 4,
        };
    }
}; ?>

@php
    $binding = $this->binding;
    $status = $binding?->status;
    $steps = [1 => __('Before you start'), 2 => __('Account email'), 3 => __('Verification code'), 4 => __('Test connection')];
@endphp

<section class="w-full" data-test="game-account-page">
    <div>
        <flux:heading size="xl">{{ __('Game Account') }}</flux:heading>
        <flux:subheading>{{ __('The Last War account this app logs in as to sync your roster and VS scores') }}</flux:subheading>
    </div>

    @if ($status?->inFlight())
        <div wire:poll.2s="checkProgress" class="hidden"></div>
    @endif

    {{-- Overview --}}
    @if ($this->step === 0)
        <div class="mt-6 max-w-2xl space-y-6">
            @if ($account = $this->account)
                <div class="rounded-lg border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900" data-test="game-account-status">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <flux:heading>{{ __('Connected') }}</flux:heading>
                            <flux:text class="mt-1">{{ __('Nightly syncs log in as this account.') }}</flux:text>
                        </div>
                        <flux:badge :color="filled($account->last_error) ? 'red' : 'green'">
                            {{ filled($account->last_error) ? __('Needs attention') : __('Active') }}
                        </flux:badge>
                    </div>

                    <dl class="mt-4 grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Player ID') }}</dt>
                            <dd class="font-medium">{{ $account->game_uid }}</dd>
                        </div>
                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Server') }}</dt>
                            <dd class="font-medium">{{ $account->zone ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Last login') }}</dt>
                            <dd class="font-medium">{{ $account->last_login_at?->diffForHumans() ?? __('Never') }}</dd>
                        </div>
                    </dl>

                    @if (filled($account->last_error))
                        <flux:callout variant="danger" icon="exclamation-triangle" class="mt-4" data-test="game-account-last-error">
                            <flux:callout.heading>{{ __('The last login failed') }}</flux:callout.heading>
                            <flux:callout.text>{{ $account->last_error }}</flux:callout.text>
                            <flux:callout.text>{{ __('If the login was rejected, set the account up again to issue this app fresh credentials.') }}</flux:callout.text>
                        </flux:callout>
                    @endif

                    <div class="mt-5 flex flex-wrap gap-2">
                        <flux:button variant="primary" icon="arrow-path" wire:click="start" data-test="game-account-replace">
                            {{ __('Set up again or replace') }}
                        </flux:button>
                        <flux:button
                            variant="danger"
                            wire:click="disconnect"
                            wire:confirm="{{ __('Disconnect this game account? Roster and VS syncs stop until a new account is set up.') }}"
                            data-test="game-account-disconnect"
                        >
                            {{ __('Disconnect') }}
                        </flux:button>
                    </div>
                </div>
            @else
                <div class="rounded-lg border border-dashed border-zinc-300 p-8 text-center dark:border-zinc-600" data-test="game-account-empty">
                    <flux:icon.link-slash class="mx-auto text-zinc-400" />
                    <flux:heading class="mt-3">{{ __('No game account connected') }}</flux:heading>
                    <flux:text class="mx-auto mt-1 max-w-md">
                        {{ __('Connect a Last War account from your alliance so this app can sync your roster and VS scores automatically. Setup takes about five minutes.') }}
                    </flux:text>
                    <flux:button variant="primary" class="mt-5" wire:click="start" data-test="game-account-start">
                        {{ __('Set up a game account') }}
                    </flux:button>
                </div>
            @endif
        </div>
    @else
        {{-- Step indicator --}}
        <ol class="mt-6 flex max-w-2xl flex-wrap gap-x-6 gap-y-2" data-test="game-account-steps">
            @foreach ($steps as $number => $label)
                <li class="flex items-center gap-2 text-sm" @if ($number === $this->step) aria-current="step" @endif>
                    <span @class([
                        'flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold',
                        'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' => $number === $this->step,
                        'bg-green-600 text-white' => $number < $this->step,
                        'bg-zinc-200 text-zinc-500 dark:bg-zinc-700 dark:text-zinc-400' => $number > $this->step,
                    ])>
                        @if ($number < $this->step)
                            <flux:icon.check variant="micro" />
                        @else
                            {{ $number }}
                        @endif
                    </span>
                    <span @class([
                        'font-medium text-zinc-900 dark:text-white' => $number === $this->step,
                        'text-zinc-500 dark:text-zinc-400' => $number !== $this->step,
                    ])>{{ $label }}</span>
                </li>
            @endforeach
        </ol>

        <div class="mt-6 max-w-2xl rounded-lg border border-zinc-200 bg-white p-6 dark:border-zinc-700 dark:bg-zinc-900">
            {{-- Step 1: before you start --}}
            @if ($this->step === 1)
                <form wire:submit="prepared" class="space-y-5" data-test="game-account-step-prepare">
                    <div>
                        <flux:heading size="lg">{{ __('Before you start') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('This app signs in to Last War as its own device, the same way a new phone would.') }}</flux:text>
                    </div>

                    <div class="space-y-3 text-sm">
                        <div>
                            <div class="font-medium">{{ __('Pick the right account') }}</div>
                            <flux:text>{{ __('It must be a member of your alliance. A spare or farm account is best: you will not want to play on it while syncs run.') }}</flux:text>
                        </div>
                        <div>
                            <div class="font-medium">{{ __('It needs a linked email') }}</div>
                            <flux:text>{{ __('In the game, open your profile, then Settings, then Account, and make sure an email is bound. The verification code is sent there, so you need access to that inbox.') }}</flux:text>
                        </div>
                    </div>

                    <flux:callout variant="warning" icon="exclamation-triangle">
                        <flux:callout.heading>{{ __('What to expect') }}</flux:callout.heading>
                        <flux:callout.text>
                            {{ __('The account gets a "New Device Alert" email when setup finishes. After that, every sync logs in as the account, which kicks off anyone playing on it at the time, including you on your phone.') }}
                        </flux:callout.text>
                    </flux:callout>

                    @if ($this->account)
                        <flux:callout variant="secondary" icon="information-circle">
                            <flux:callout.text>
                                {{ __('This replaces the account connected now (player :uid). Nothing changes until the new one is verified.', ['uid' => $this->account->game_uid]) }}
                            </flux:callout.text>
                        </flux:callout>
                    @endif

                    <flux:checkbox wire:model="acknowledged" :label="__('I understand, and I can get to the email for this account')" data-test="game-account-acknowledge" />
                    <flux:error name="acknowledged" />

                    <div class="flex justify-between">
                        <flux:button variant="ghost" wire:click="finish">{{ __('Cancel') }}</flux:button>
                        <flux:button variant="primary" type="submit" data-test="game-account-continue">{{ __('Continue') }}</flux:button>
                    </div>
                </form>

            {{-- Step 2: email --}}
            @elseif ($this->step === 2)
                @if ($status === GameBindingStatus::SendingCode)
                    <div class="flex flex-col items-center gap-3 py-8 text-center" data-test="game-account-sending">
                        <flux:icon.loading />
                        <flux:heading>{{ __('Asking the game to send a code…') }}</flux:heading>
                        <flux:text>{{ __('This usually takes 10 to 30 seconds.') }}</flux:text>
                    </div>
                @else
                    <form wire:submit="sendCode" class="space-y-5" data-test="game-account-step-email">
                        <div>
                            <flux:heading size="lg">{{ __('Account email') }}</flux:heading>
                            <flux:text class="mt-1">{{ __('Enter the email linked to the game account. The game will email a verification code to it.') }}</flux:text>
                        </div>

                        @if ($status === GameBindingStatus::Failed)
                            <flux:callout variant="danger" icon="x-circle" data-test="game-account-error">
                                <flux:callout.heading>{{ __('The code could not be sent') }}</flux:callout.heading>
                                <flux:callout.text>{{ $binding->error }}</flux:callout.text>
                            </flux:callout>
                        @endif

                        <flux:input type="email" wire:model="email" :label="__('Email')" autocomplete="off" required data-test="game-account-email" />

                        <div class="flex justify-between">
                            <flux:button variant="ghost" wire:click="finish">{{ __('Cancel') }}</flux:button>
                            <flux:button variant="primary" type="submit" icon="paper-airplane" data-test="game-account-send-code">
                                <span wire:loading.remove wire:target="sendCode">{{ __('Send code') }}</span>
                                <span wire:loading wire:target="sendCode">{{ __('Sending…') }}</span>
                            </flux:button>
                        </div>
                    </form>
                @endif

            {{-- Step 3: verification code --}}
            @elseif ($this->step === 3)
                @if ($status === GameBindingStatus::Verifying)
                    <div class="flex flex-col items-center gap-3 py-8 text-center" data-test="game-account-verifying">
                        <flux:icon.loading />
                        <flux:heading>{{ __('Checking the code…') }}</flux:heading>
                        <flux:text>{{ __('This usually takes 10 to 30 seconds.') }}</flux:text>
                    </div>
                @else
                    <form wire:submit="redeemCode" class="space-y-5" data-test="game-account-step-code">
                        <div>
                            <flux:heading size="lg">{{ __('Verification code') }}</flux:heading>
                            <flux:text class="mt-1">
                                {{ __('A code was sent to :email. It can take a few minutes to arrive, so check spam too.', ['email' => $binding->email]) }}
                            </flux:text>
                        </div>

                        @if (filled($binding->error))
                            <flux:callout variant="danger" icon="x-circle" data-test="game-account-error">
                                <flux:callout.text>{{ $binding->error }}</flux:callout.text>
                            </flux:callout>
                        @endif

                        <flux:input
                            wire:model="code"
                            :label="__('Code')"
                            inputmode="numeric"
                            autocomplete="one-time-code"
                            class="max-w-48"
                            required
                            data-test="game-account-code"
                        />

                        <flux:text class="text-sm" data-test="game-account-code-hint">
                            {{ __('No email yet? Any earlier code sent to this address still works, so try that before asking for another. The game may ignore a new request that comes too soon after the last one.') }}
                        </flux:text>

                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex gap-1">
                                <flux:button variant="ghost" size="sm" wire:click="resendCode" wire:confirm="{{ __('Ask the game to email another code? Any code already sent to this address still works, and a request made too soon after the last one may be ignored.') }}" data-test="game-account-resend">{{ __('Send a new code') }}</flux:button>
                                <flux:button variant="ghost" size="sm" wire:click="changeEmail">{{ __('Use a different email') }}</flux:button>
                            </div>
                            <flux:button variant="primary" type="submit" data-test="game-account-verify">
                                <span wire:loading.remove wire:target="redeemCode">{{ __('Verify') }}</span>
                                <span wire:loading wire:target="redeemCode">{{ __('Verifying…') }}</span>
                            </flux:button>
                        </div>
                    </form>
                @endif

            {{-- Step 4: test connection --}}
            @else
                <div class="space-y-5" data-test="game-account-step-test">
                    <div>
                        <flux:heading size="lg">{{ __('Account connected') }}</flux:heading>
                        <flux:text class="mt-1">
                            {{ __('Player :uid on server :zone is now this team\'s game account.', ['uid' => $binding->game_uid, 'zone' => $binding->zone ?? '—']) }}
                        </flux:text>
                    </div>

                    @if ($status === GameBindingStatus::Testing)
                        <div class="flex flex-col items-center gap-3 py-6 text-center" data-test="game-account-testing">
                            <flux:icon.loading />
                            <flux:heading>{{ __('Logging in…') }}</flux:heading>
                            <flux:text>{{ __('This can take up to a minute.') }}</flux:text>
                        </div>
                    @elseif ($status === GameBindingStatus::Ready)
                        @php
                            $found = $binding->alliance_id;
                            $teamAlliance = $this->team->alliance_id;
                        @endphp

                        @if (blank($found))
                            <flux:callout variant="warning" icon="exclamation-triangle" data-test="game-account-no-alliance">
                                <flux:callout.heading>{{ __('Logged in, but the account is not in an alliance') }}</flux:callout.heading>
                                <flux:callout.text>{{ __('Syncs read your alliance through this account, so it needs to join your alliance first.') }}</flux:callout.text>
                            </flux:callout>
                        @elseif (blank($teamAlliance))
                            <flux:callout variant="secondary" icon="information-circle" data-test="game-account-alliance-found">
                                <flux:callout.heading>{{ __('Logged in successfully') }}</flux:callout.heading>
                                <flux:callout.text>{{ __('The account is in alliance :id. This team has no alliance ID yet. Use this one?', ['id' => $found]) }}</flux:callout.text>
                                <x-slot name="actions">
                                    <flux:button size="sm" wire:click="useAllianceId" data-test="game-account-use-alliance">{{ __('Use this alliance') }}</flux:button>
                                </x-slot>
                            </flux:callout>
                        @elseif (strcasecmp($found, $teamAlliance) === 0)
                            <flux:callout variant="success" icon="check-circle" data-test="game-account-alliance-match">
                                <flux:callout.heading>{{ __('Logged in successfully') }}</flux:callout.heading>
                                <flux:callout.text>{{ __('The account is a member of this team\'s alliance. You\'re all set.') }}</flux:callout.text>
                            </flux:callout>
                        @else
                            <flux:callout variant="warning" icon="exclamation-triangle" data-test="game-account-alliance-mismatch">
                                <flux:callout.heading>{{ __('This account is in a different alliance') }}</flux:callout.heading>
                                <flux:callout.text>{{ __('The account is in alliance :found, but this team is set to :team. Syncs may come back empty.', ['found' => $found, 'team' => $teamAlliance]) }}</flux:callout.text>
                                <x-slot name="actions">
                                    <flux:button size="sm" wire:click="useAllianceId">{{ __('Switch the team to :found', ['found' => $found]) }}</flux:button>
                                </x-slot>
                            </flux:callout>
                        @endif
                    @else
                        @if (filled($binding->error))
                            <flux:callout variant="danger" icon="x-circle" data-test="game-account-error">
                                <flux:callout.heading>{{ __('The test login failed') }}</flux:callout.heading>
                                <flux:callout.text>{{ $binding->error }}</flux:callout.text>
                            </flux:callout>
                        @endif

                        <flux:text>
                            {{ __('Test the connection to make sure the account can log in, and to check which alliance it belongs to. This is a real login, so it kicks the account off any device playing on it.') }}
                        </flux:text>
                    @endif

                    <div class="flex flex-wrap justify-between gap-2">
                        <flux:button variant="ghost" wire:click="finish" data-test="game-account-finish">
                            {{ $status === GameBindingStatus::Ready ? __('Done') : __('Skip and finish') }}
                        </flux:button>
                        @if ($status !== GameBindingStatus::Testing)
                            <flux:button
                                :variant="$status === GameBindingStatus::Ready ? 'filled' : 'primary'"
                                icon="signal"
                                wire:click="testConnection"
                                data-test="game-account-test"
                            >
                                {{ $status === GameBindingStatus::Ready ? __('Test again') : __('Test connection') }}
                            </flux:button>
                        @endif
                    </div>

                    @if ($status === GameBindingStatus::Ready && $this->team->roster()->doesntExist())
                        <flux:text class="text-sm">
                            {{ __('Next:') }}
                            <flux:link :href="route('teams.edit', $this->team)" wire:navigate>{{ __('seed your roster from the game') }}</flux:link>.
                        </flux:text>
                    @endif
                </div>
            @endif
        </div>
    @endif
</section>
