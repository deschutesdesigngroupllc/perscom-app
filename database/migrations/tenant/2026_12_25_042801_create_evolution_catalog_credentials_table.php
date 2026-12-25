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
        Schema::create('evolution_catalog_credentials', function (Blueprint $table): void {
            $table->foreignId('evolution_catalog_id')->constrained('evolution_catalog')->cascadeOnDelete();
            $table->foreignId('credential_id')->constrained()->cascadeOnDelete();

            $table->unique(['evolution_catalog_id', 'credential_id'], 'evolution_catalog_credentials_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('evolution_catalog_credentials');
    }
};
