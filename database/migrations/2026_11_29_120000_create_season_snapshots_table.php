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
        Schema::create('season_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('season_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('taken_at');
            $table->unsignedSmallInteger('round')->nullable();
            $table->boolean('ended')->default(false);
            $table->unsignedTinyInteger('our_faction')->nullable();
            $table->json('factions');
            $table->json('server_ids');
            $table->json('failed_reads');
            $table->timestamp('observed_since')->nullable();
            $table->json('alliances');
            $table->timestamps();

            $table->index(['season_id', 'taken_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('season_snapshots');
    }
};
