<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('external_news_mailbox_cursors')
            && ! Schema::hasColumn('external_news_mailbox_cursors', 'uid_validity')
        ) {
            Schema::table('external_news_mailbox_cursors', function (Blueprint $table): void {
                $table->unsignedBigInteger('uid_validity')->nullable()->after('last_uid');
            });
        }

        if (Schema::hasTable('producer_telegram_notifications')) {
            Schema::table('producer_telegram_notifications', function (Blueprint $table): void {
                if (! Schema::hasColumn('producer_telegram_notifications', 'attempts')) {
                    $table->unsignedSmallInteger('attempts')->default(0)->after('status');
                }
                if (! Schema::hasColumn('producer_telegram_notifications', 'telegram_message_id')) {
                    $table->string('telegram_message_id', 64)->nullable()->after('attempts');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('producer_telegram_notifications')) {
            Schema::table('producer_telegram_notifications', function (Blueprint $table): void {
                foreach (['telegram_message_id', 'attempts'] as $col) {
                    if (Schema::hasColumn('producer_telegram_notifications', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('external_news_mailbox_cursors')
            && Schema::hasColumn('external_news_mailbox_cursors', 'uid_validity')
        ) {
            Schema::table('external_news_mailbox_cursors', function (Blueprint $table): void {
                $table->dropColumn('uid_validity');
            });
        }
    }
};

