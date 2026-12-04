<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('external_news_ingestions')) {
            Schema::create('external_news_ingestions', function (Blueprint $table): void {
                $table->id();
                $table->string('mailbox', 191)->index();
                $table->string('message_id', 191)->index();
                $table->string('raw_message_id', 255)->nullable();
                $table->timestamp('received_at')->nullable()->index();
                $table->boolean('is_seen_in_mailbox')->default(false);
                $table->string('sender_email', 191)->nullable()->index();
                $table->string('sender_name', 191)->nullable();
                $table->string('sender_type', 40)->default('unknown')->index();
                $table->foreignId('sender_source_id')->nullable()->constrained('email_sender_sources')->nullOnDelete();
                $table->string('subject', 500)->nullable();
                $table->string('normalized_content_hash', 64)->nullable()->index();
                $table->string('canonical_url_hash', 64)->nullable()->index();
                $table->string('entity_event_key', 191)->nullable()->index();
                $table->string('classification', 40)->default('unknown')->index();
                $table->string('result_status', 40)->default('pending')->index();
                $table->foreignId('post_id')->nullable()->constrained('posts')->nullOnDelete();
                $table->foreignId('band_news_brief_id')->nullable()->constrained('band_news_briefs')->nullOnDelete();
                $table->unsignedBigInteger('duplicate_of_id')->nullable()->index();
                $table->foreignId('incident_id')->nullable()->constrained('editorial_incidents')->nullOnDelete();
                $table->text('block_reason')->nullable();
                $table->text('required_action')->nullable();
                $table->json('details')->nullable();
                $table->timestamps();

                $table->unique(['mailbox', 'message_id'], 'eni_mailbox_message_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('external_news_ingestions');
    }
};

