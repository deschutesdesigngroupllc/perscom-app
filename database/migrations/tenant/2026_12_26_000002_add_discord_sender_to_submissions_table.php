<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table): void {
            $table->string('discord_sender_id')->nullable()->after('user_id');
            $table->string('discord_sender_name')->nullable()->after('discord_sender_id');
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table): void {
            $table->dropColumn(['discord_sender_id', 'discord_sender_name']);
        });
    }
};
