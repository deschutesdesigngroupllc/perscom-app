<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // The new index goes on first so the event foreign key always has an index to use.
        Schema::table('evolutions', function (Blueprint $table): void {
            $table->unique(['event_id', 'event_occurrence_id']);
        });

        Schema::table('evolutions', function (Blueprint $table): void {
            $table->dropUnique(['event_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // One evolution per event leaves no room for the ones made for single dates.
        DB::table('evolutions')->whereNotNull('event_occurrence_id')->delete();

        Schema::table('evolutions', function (Blueprint $table): void {
            $table->unique('event_id');
        });

        Schema::table('evolutions', function (Blueprint $table): void {
            $table->dropUnique(['event_id', 'event_occurrence_id']);
        });
    }
};
