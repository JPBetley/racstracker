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
        Schema::create('game_account_bindings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('email');
            $table->string('device_id')->nullable();
            $table->string('guest_uid')->nullable();
            $table->text('guest_token')->nullable();
            $table->string('guest_zone')->nullable();
            $table->string('status');
            $table->text('error')->nullable();
            $table->string('game_uid')->nullable();
            $table->string('zone')->nullable();
            $table->string('alliance_id')->nullable();
            $table->timestamp('code_sent_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('game_account_bindings');
    }
};
