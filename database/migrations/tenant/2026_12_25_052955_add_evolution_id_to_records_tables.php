<?php

declare(strict_types=1);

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
        Schema::table('records_trainings', function (Blueprint $table): void {
            $table->foreignId('evolution_id')->nullable()->after('event_occurrence_id')->constrained()->nullOnDelete();
        });

        Schema::table('records_combat', function (Blueprint $table): void {
            $table->foreignId('evolution_id')->nullable()->after('author_id')->constrained()->nullOnDelete();
        });

        Schema::table('records_service', function (Blueprint $table): void {
            $table->foreignId('evolution_id')->nullable()->after('author_id')->constrained()->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('records_service', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('evolution_id');
        });

        Schema::table('records_combat', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('evolution_id');
        });

        Schema::table('records_trainings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('evolution_id');
        });
    }
};
