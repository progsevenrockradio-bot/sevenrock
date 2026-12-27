<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('radio_material_items')) {
            Schema::create('radio_material_items', function (Blueprint $table): void {
                $table->id();
                $table->string('dedupe_key', 191)->unique();
                $table->string('artist_name', 255)->nullable()->index();
                $table->string('release_title', 255)->nullable();
                $table->string('subject', 500)->nullable();
                $table->string('sender_email', 255)->nullable()->index();
                $table->string('reply_to_email', 255)->nullable();
                $table->string('verified_contact_email', 255)->nullable()->index();
                $table->boolean('is_technical_sender')->default(false);
                $table->dateTime('received_at')->nullable()->index();
                $table->string('primary_mailbox', 191)->nullable()->index();
                $table->string('primary_message_id', 255)->nullable()->index();
                $table->json('mailboxes')->nullable();
                $table->json('source_references')->nullable();
                $table->string('folder_scope', 32)->default('inbox_archive')->index(); // inbox_archive | spam_trash
                $table->string('material_status', 40)->default('insufficient_material')->index(); // mp3_available | folder_pending | listening_link | expired_link | insufficient_material
                $table->string('file_format', 32)->nullable();
                $table->unsignedInteger('file_duration_seconds')->nullable();
                $table->unsignedBigInteger('file_size_bytes')->nullable();
                $table->string('file_storage_disk', 64)->nullable();
                $table->string('file_storage_path', 500)->nullable();
                $table->string('broadcast_permission', 32)->default('unknown'); // authorized | pending | restricted | unknown
                $table->json('public_links')->nullable();
                $table->json('press_links')->nullable();
                $table->unsignedSmallInteger('attached_images_count')->default(0);
                $table->unsignedSmallInteger('linked_images_count')->default(0);
                $table->unsignedBigInteger('post_id')->nullable()->index();
                $table->unsignedBigInteger('new_release_id')->nullable()->index();
                $table->unsignedBigInteger('ingestion_id')->nullable()->index();
                $table->boolean('selected_for_radio')->default(false)->index();
                $table->dateTime('radio_broadcast_at')->nullable();
                $table->string('selection_notice_status', 32)->default('none'); // none | sent | failed
                $table->dateTime('selection_notice_sent_at')->nullable();
                $table->string('selection_notice_recipient', 255)->nullable();
                $table->string('missing_request_status', 32)->default('none'); // none | sent | replied | failed
                $table->string('missing_request_type', 32)->nullable(); // cover | mp3 | both
                $table->dateTime('missing_request_sent_at')->nullable();
                $table->string('missing_request_message_id', 255)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('radio_material_items');
    }
};