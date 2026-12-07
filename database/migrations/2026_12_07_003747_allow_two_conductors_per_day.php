<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The new index is added before the old one is dropped: on MySQL the old
     * index also serves the `team_id` foreign key, and dropping it first would
     * leave that constraint without an index.
     */
    public function up(): void
    {
        Schema::table('conductor_assignments', function (Blueprint $table) {
            $table->unique(['team_id', 'assigned_on', 'member_id']);
        });

        Schema::table('conductor_assignments', function (Blueprint $table) {
            $table->dropUnique(['team_id', 'assigned_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('conductor_assignments', function (Blueprint $table) {
            $table->unique(['team_id', 'assigned_on']);
        });

        Schema::table('conductor_assignments', function (Blueprint $table) {
            $table->dropUnique(['team_id', 'assigned_on', 'member_id']);
        });
    }
};
