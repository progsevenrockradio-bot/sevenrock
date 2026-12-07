<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('press_submissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('fingerprint', 64)->unique();
            $table->string('kind', 20);
            $table->string('artist', 200);
            $table->string('title', 200);
            $table->text('payload'); // encrypted:array; original material, not public content
            $table->json('files');
            $table->string('storage_disk');
            $table->string('storage_prefix');
            $table->string('status', 30)->default('pending_review')->index();
            $table->string('target_type')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->index(['target_type', 'target_id']);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('verification_sent_at')->nullable();
            $table->timestamp('publication_notified_at')->nullable();
            $table->string('mail_state', 30)->nullable();
            $table->timestamp('mail_attempted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('press_submissions'); }
};
