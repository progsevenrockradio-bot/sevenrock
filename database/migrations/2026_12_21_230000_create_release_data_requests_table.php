<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('release_data_requests')) {
            return;
        }

        Schema::create('release_data_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('new_release_id')->index();
            $table->string('token_hash', 64)->unique();
            $table->string('request_code', 40)->unique();
            $table->string('recipient_email', 255)->index();
            $table->json('requested_fields');
            $table->json('snapshot_at_request')->nullable();
            $table->string('status', 32)->default('pending')->index();
            $table->string('sent_message_id', 255)->nullable()->index();
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('responded_at')->nullable();
            $table->string('response_channel', 32)->nullable();
            $table->string('last_submission_hash', 64)->nullable();
            $table->unsignedInteger('submissions_count')->default(0);
            $table->json('received_payload')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('release_data_requests');
    }
};

