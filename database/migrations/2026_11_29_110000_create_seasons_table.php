<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('seasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('game_season_id')->nullable();
            $table->string('name');
            $table->json('faction_names');
            $table->decimal('loss_main', 5, 4);
            $table->decimal('loss_ancillary', 5, 4);
            $table->unsignedTinyInteger('max_ancillaries');
            $table->timestamps();

            $table->unique(['team_id', 'game_season_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('seasons');
    }
};
