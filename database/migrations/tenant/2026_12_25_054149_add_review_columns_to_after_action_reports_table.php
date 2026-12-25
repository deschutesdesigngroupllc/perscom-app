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
        Schema::table('after_action_reports', function (Blueprint $table): void {
            $table->text('review_comment')->nullable()->after('status');
            $table->foreignId('reviewed_by_id')
                ->nullable()
                ->after('submitted_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by_id');
            $table->foreignId('returned_by_id')
                ->nullable()
                ->after('reviewed_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('returned_at')->nullable()->after('returned_by_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('after_action_reports', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('returned_by_id');
            $table->dropConstrainedForeignId('reviewed_by_id');
            $table->dropColumn(['review_comment', 'reviewed_at', 'returned_at']);
        });
    }
};
