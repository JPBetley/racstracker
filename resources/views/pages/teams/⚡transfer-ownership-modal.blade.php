<?php

use App\Actions\Teams\TransferTeamOwnership;
use App\Models\Team;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

new class extends Component {
    public Team $team;

    public int $memberId;

    public string $memberName = '';

    public string $modalName = '';

    public function mount(Team $team, int $memberId, string $memberName, string $modalName): void
    {
        $this->team = $team;
        $this->memberId = $memberId;
        $this->memberName = $memberName;
        $this->modalName = $modalName;
    }

    public function transferOwnership(TransferTeamOwnership $transferTeamOwnership): void
    {
        Gate::authorize('transferOwnership', $this->team);

        $transferTeamOwnership->handle($this->team, Auth::user(), User::findOrFail($this->memberId));

        $this->dispatch('close-modal', name: $this->modalName);

        Flux::toast(variant: 'success', text: __('Ownership transferred to :name.', ['name' => $this->memberName]));

        $this->redirectRoute('teams.edit', ['team' => $this->team->slug], navigate: true);
    }
}; ?>

<flux:modal :name="$modalName" focusable class="max-w-lg">
    <form wire:submit="transferOwnership" class="space-y-6">
        <div>
            <flux:heading size="lg">{{ __('Transfer ownership') }}</flux:heading>
            <flux:subheading>
                {{ __('Make :name the owner of this team? You will become an admin and can no longer manage members, transfer ownership or delete the team.', ['name' => $memberName]) }}
            </flux:subheading>
        </div>

        <flux:error name="newOwner" />

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <flux:modal.close>
                <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
            </flux:modal.close>
            <flux:button variant="danger" type="submit" data-test="transfer-ownership-confirm">{{ __('Transfer ownership') }}</flux:button>
        </div>
    </form>
</flux:modal>
