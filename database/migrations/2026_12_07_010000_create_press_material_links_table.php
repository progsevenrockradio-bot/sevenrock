<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('press_material_links')) {
            return;
        }

        Schema::create('press_material_links', function (Blueprint $table): void {
            $table->id();
            $table->string('linkable_type', 120);
            $table->unsignedBigInteger('linkable_id');
            $table->char('url_hash', 64);
            $table->text('encrypted_url');
            $table->string('redacted_url', 1000);
            $table->string('host', 255)->nullable();
            $table->string('provider', 50)->index();
            $table->string('provider_capability', 40)->index();
            $table->string('resource_kind', 30)->default('file');
            $table->string('link_label', 255)->nullable();
            $table->boolean('has_sensitive_token')->default(false);

            $table->string('status', 40)->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(4);
            $table->timestamp('next_retry_at')->nullable()->index();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('downloaded_at')->nullable();
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->text('last_result_reason')->nullable();

            $table->string('storage_disk', 40)->nullable();
            $table->string('storage_path', 500)->nullable();
            $table->string('original_filename', 255)->nullable();
            $table->string('detected_mime', 120)->nullable();
            $table->unsignedBigInteger('file_size_bytes')->nullable();
            $table->char('file_sha256', 64)->nullable();

            $table->string('source_mailbox', 180)->nullable();
            $table->string('source_message_id', 255)->nullable()->index();
            $table->json('seen_mailboxes')->nullable();
            $table->unsignedSmallInteger('seen_count')->default(1);
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();

            $table->boolean('requires_manual_selection')->default(false);
            $table->json('folder_inventory')->nullable();

            $table->string('telegram_notified_status', 40)->nullable();
            $table->timestamp('telegram_notified_at')->nullable();

            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['linkable_type', 'linkable_id'], 'pml_linkable_idx');
            $table->unique(['linkable_type', 'linkable_id', 'url_hash'], 'pml_linkable_url_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('press_material_links');
    }
};
