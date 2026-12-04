<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('external_news_notifications')) {
            Schema::create('external_news_notifications', function (Blueprint $table): void {
                $table->id();
                $table->string('publishable_type', 120);
                $table->unsignedBigInteger('publishable_id');
                $table->string('recipient_email', 191);
                $table->string('recipient_type', 30)->default('neutral');
                $table->string('contact_name', 191)->nullable();
                $table->string('band_name', 191)->nullable();
                $table->string('public_url', 500)->nullable();
                $table->string('status', 40)->default('pending')->index();
                $table->boolean('promo_invite_included')->default(false);
                $table->text('failure_reason')->nullable();
                $table->string('message_id', 191)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamps();

                $table->unique(['publishable_type', 'publishable_id', 'recipient_email'], 'enn_pub_recipient_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('external_news_notifications');
    }
};

