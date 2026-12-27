<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('editorial_supervisor_state')) {
            Schema::create('editorial_supervisor_state', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 64)->unique();
                $table->boolean('enabled')->default(false);
                $table->timestamp('checkpoint_updated_at')->nullable();
                $table->unsignedBigInteger('checkpoint_post_id')->default(0);
                $table->timestamp('last_run_started_at')->nullable();
                $table->timestamp('last_run_finished_at')->nullable();
                $table->string('last_run_status', 32)->nullable();
                $table->json('last_run_summary')->nullable();
                $table->date('daily_date')->nullable();
                $table->unsignedInteger('daily_reviewed_count')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('editorial_supervisor_runs')) {
            Schema::create('editorial_supervisor_runs', function (Blueprint $table): void {
                $table->id();
                $table->string('status', 32)->index();
                $table->timestamp('started_at')->nullable()->index();
                $table->timestamp('finished_at')->nullable();
                $table->unsignedInteger('reviewed_count')->default(0);
                $table->unsignedInteger('skipped_unchanged_count')->default(0);
                $table->unsignedInteger('findings_created_count')->default(0);
                $table->unsignedInteger('errors_count')->default(0);
                $table->json('checkpoint_from')->nullable();
                $table->json('checkpoint_to')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('editorial_supervisor_post_states')) {
            Schema::create('editorial_supervisor_post_states', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('post_id')->unique();
                $table->string('last_fingerprint', 64)->index();
                $table->timestamp('last_checked_at')->nullable();
                $table->unsignedInteger('consecutive_errors')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('editorial_supervisor_findings')) {
            Schema::create('editorial_supervisor_findings', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('run_id')->nullable()->index();
                $table->unsignedBigInteger('post_id')->index();
                $table->string('content_fingerprint', 64)->index();
                $table->string('language', 16)->index();
                $table->string('reason_code', 64)->index();
                $table->string('severity', 32)->index();
                $table->string('title', 255);
                $table->text('evidence')->nullable();
                $table->text('private_suggestion')->nullable();
                $table->string('status', 32)->default('open')->index();
                $table->timestamp('detected_at')->index();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_note')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->string('resolved_by_fingerprint', 64)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('editorial_supervisor_findings');
        Schema::dropIfExists('editorial_supervisor_post_states');
        Schema::dropIfExists('editorial_supervisor_runs');
        Schema::dropIfExists('editorial_supervisor_state');
    }
};

