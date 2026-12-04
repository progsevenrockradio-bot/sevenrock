<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('producer_telegram_links')) {
            Schema::create('producer_telegram_links', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
                $table->string('telegram_chat_id', 64)->nullable()->index();
                $table->string('telegram_username', 120)->nullable();
                $table->boolean('notifications_enabled')->default(true);
                $table->timestamp('linked_at')->nullable();
                $table->timestamp('unlinked_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('producer_telegram_link_tokens')) {
            Schema::create('producer_telegram_link_tokens', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('token', 64)->unique();
                $table->timestamp('expires_at')->index();
                $table->timestamp('used_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('producer_telegram_notifications')) {
            Schema::create('producer_telegram_notifications', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('radio_program_id')->constrained('radio_programs')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('event_type', 50);
                $table->string('public_url', 500)->nullable();
                $table->string('status', 30)->default('sent');
                $table->text('error_message')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                $table->unique(['radio_program_id', 'user_id', 'event_type'], 'ptn_ep_user_event_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('producer_telegram_notifications');
        Schema::dropIfExists('producer_telegram_link_tokens');
        Schema::dropIfExists('producer_telegram_links');
    }
};

