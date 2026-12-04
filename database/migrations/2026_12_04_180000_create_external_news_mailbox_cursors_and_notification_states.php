<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('external_news_mailbox_cursors')) {
            Schema::create('external_news_mailbox_cursors', function (Blueprint $table): void {
                $table->id();
                $table->string('mailbox', 191)->unique();
                $table->unsignedBigInteger('last_uid')->default(0);
                $table->timestamp('last_internal_date')->nullable();
                $table->timestamp('last_polled_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('external_news_ingestions') && ! Schema::hasColumn('external_news_ingestions', 'declared_at')) {
            Schema::table('external_news_ingestions', function (Blueprint $table): void {
                $table->timestamp('declared_at')->nullable()->after('received_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('external_news_ingestions') && Schema::hasColumn('external_news_ingestions', 'declared_at')) {
            Schema::table('external_news_ingestions', function (Blueprint $table): void {
                $table->dropColumn('declared_at');
            });
        }

        Schema::dropIfExists('external_news_mailbox_cursors');
    }
};

