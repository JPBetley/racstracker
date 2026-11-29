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
        Schema::create('desert_storm_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('squad', 1);
            $table->date('match_on');
            $table->timestamp('registrants_synced_at')->nullable();
            $table->timestamp('participants_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['team_id', 'squad', 'match_on']);
        });

        Schema::create('desert_storm_registrants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('desert_storm_match_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained()->nullOnDelete();
            $table->string('uid');
            $table->string('name');
            $table->string('role')->nullable();
            $table->unsignedBigInteger('hero_power')->default(0);
            $table->unsignedBigInteger('power')->default(0);
            $table->unsignedBigInteger('army_power')->default(0);
            $table->boolean('played')->nullable();
            $table->unsignedBigInteger('score')->nullable();
            $table->timestamps();

            $table->unique(['desert_storm_match_id', 'uid']);
        });

        Schema::create('desert_storm_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('desert_storm_match_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->string('name');
            $table->foreignId('desert_storm_registrant_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['desert_storm_match_id', 'position']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('desert_storm_slots');
        Schema::dropIfExists('desert_storm_registrants');
        Schema::dropIfExists('desert_storm_matches');
    }
};
