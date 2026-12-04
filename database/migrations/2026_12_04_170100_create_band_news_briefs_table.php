<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('band_news_briefs')) {
            Schema::create('band_news_briefs', function (Blueprint $table): void {
                $table->id();
                $table->string('slug', 191)->unique();
                $table->string('artist_name', 191)->index();
                $table->string('headline', 255);
                $table->string('link_url', 500);
                $table->string('link_label', 40)->default('Escuchar');
                $table->string('thumbnail_url', 500)->nullable();
                $table->string('status', 30)->default('held')->index();
                $table->timestamp('published_at')->nullable()->index();
                $table->timestamp('expires_at')->nullable()->index();
                $table->foreignId('promoted_post_id')->nullable()->constrained('posts')->nullOnDelete();
                $table->string('source_mailbox', 191)->nullable();
                $table->string('sender_email', 191)->nullable()->index();
                $table->string('source_name', 191)->nullable();
                $table->string('contact_name', 191)->nullable();
                $table->string('source_message_id', 191)->nullable()->index();
                $table->string('entity_event_key', 191)->nullable()->index();
                $table->text('block_reason')->nullable();
                $table->text('required_action')->nullable();
                $table->json('meta')->nullable();
                $table->timestamps();

                $table->index(['status', 'published_at', 'expires_at'], 'bnb_active_window_idx');
            });
        }

        if (Schema::hasTable('editorial_incidents') && ! Schema::hasColumn('editorial_incidents', 'band_news_brief_id')) {
            Schema::table('editorial_incidents', function (Blueprint $table): void {
                $table->foreignId('band_news_brief_id')->nullable()->after('post_id')->constrained('band_news_briefs')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('editorial_incidents') && Schema::hasColumn('editorial_incidents', 'band_news_brief_id')) {
            Schema::table('editorial_incidents', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('band_news_brief_id');
            });
        }

        Schema::dropIfExists('band_news_briefs');
    }
};

