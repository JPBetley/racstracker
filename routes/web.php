<?php

use App\Http\Controllers\DesertStormLineupImageController;
use App\Http\Controllers\WaitingForInviteController;
use App\Http\Middleware\EnsureTeamMembership;
use App\Http\Middleware\EnsureUserHasTeam;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', EnsureUserHasTeam::class, EnsureTeamMembership::class])
    ->group(function () {
        Route::view('dashboard', 'dashboard')->name('dashboard');

        Route::livewire('members', 'pages::members.index')->name('members.index');

        Route::livewire('conductors', 'pages::conductors.index')->name('conductors.index');

        Route::livewire('conductors/plan', 'pages::conductors.plan')->name('conductors.plan');

        Route::livewire('desert-storm', 'pages::desert-storm.index')->name('desert-storm.index');

        Route::get('desert-storm/{desertStormMatch}/lineup-image', DesertStormLineupImageController::class)
            ->scopeBindings()
            ->name('desert-storm.lineup-image');

        Route::livewire('scores', 'pages::scores.index')->name('scores.index');

        Route::livewire('scores/import', 'pages::scores.import')->name('scores.import');

        Route::livewire('spice', 'pages::season.index')->name('season.index');

        Route::livewire('spice/setup', 'pages::season.setup')->name('season.setup');

        Route::livewire('settings', 'pages::teams.settings')->name('team-settings.edit');

        Route::livewire('settings/game-account', 'pages::teams.game-account')->name('team-settings.game-account');

        Route::view('docs', 'docs')->name('docs');
    });

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('invitations/{invitation}/accept', 'pages::teams.accept-invitation')->name('invitations.accept');

    Route::get('waiting-for-invite', WaitingForInviteController::class)->name('waiting-for-invite');
});

require __DIR__.'/settings.php';
