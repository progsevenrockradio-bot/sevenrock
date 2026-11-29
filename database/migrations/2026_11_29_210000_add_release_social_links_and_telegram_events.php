<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('new_releases', function (Blueprint $t) {
            $t->string('facebook_url', 2048)->nullable();
            $t->string('instagram_url', 2048)->nullable();
        });
        Schema::create('release_telegram_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('new_release_id')->constrained('new_releases')->cascadeOnDelete();
            $t->string('event', 30);
            $t->string('fingerprint', 64)->unique();
            $t->json('payload');
            $t->timestamp('notified_at')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->string('last_error')->nullable();
            $t->timestamp('next_retry_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('release_telegram_events');
        Schema::table('new_releases', fn (Blueprint $t) => $t->dropColumn(['facebook_url', 'instagram_url']));
    }
};
