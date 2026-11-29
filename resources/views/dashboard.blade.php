{{--
    While the season's standings have been read within the last week, spice leads the
    dashboard; otherwise VS and Desert Storm take the top row.
--}}
@php($seasonIsLive = auth()->user()->currentTeam->liveSeasonSnapshot() !== null)

<x-layouts::app :title="__('Dashboard')">
    <div class="flex h-full w-full flex-1 flex-col gap-4 rounded-xl">
        @if ($seasonIsLive)
            <div class="grid auto-rows-min gap-4 md:grid-cols-3" data-test="dashboard-season-mode">
                <livewire:upcoming-conductors />

                <livewire:spice-at-risk />

                <livewire:next-desert-storm />
            </div>

            <livewire:spice-standings />

            <div class="grid auto-rows-min gap-4 md:grid-cols-2">
                <livewire:vs-minimum-week />

                <livewire:top-vs-scores />
            </div>
        @else
            <div class="grid auto-rows-min gap-4 md:grid-cols-2" data-test="dashboard-off-season-mode">
                <livewire:upcoming-conductors />

                <livewire:next-desert-storm />

                <livewire:vs-minimum-week />

                <livewire:top-vs-scores />
            </div>
        @endif
    </div>
</x-layouts::app>
