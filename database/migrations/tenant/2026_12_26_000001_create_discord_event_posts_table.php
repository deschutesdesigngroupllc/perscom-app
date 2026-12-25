<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discord_event_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->timestamp('starts');
            $table->timestamp('ends')->nullable();
            $table->string('channel_id')->nullable();
            $table->string('message_id')->nullable();
            $table->string('message_hash')->nullable();
            $table->string('scheduled_event_id')->nullable();
            $table->string('scheduled_event_hash')->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'starts']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discord_event_posts');
    }
};
