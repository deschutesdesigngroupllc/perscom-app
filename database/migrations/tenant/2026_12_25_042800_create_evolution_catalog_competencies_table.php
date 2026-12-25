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
        Schema::create('evolution_catalog_competencies', function (Blueprint $table): void {
            $table->foreignId('evolution_catalog_id')->constrained('evolution_catalog')->cascadeOnDelete();
            $table->foreignId('competency_id')->constrained()->cascadeOnDelete();

            $table->unique(['evolution_catalog_id', 'competency_id'], 'evolution_catalog_competencies_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('evolution_catalog_competencies');
    }
};
