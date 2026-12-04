<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('theme_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('theme_settings', 'external_news_intake_started_at')) {
                $table->timestamp('external_news_intake_started_at')->nullable()->after('email_daily_news_limit');
            }
            if (! Schema::hasColumn('theme_settings', 'external_news_brief_ttl_days')) {
                $table->unsignedSmallInteger('external_news_brief_ttl_days')->default(14)->after('external_news_intake_started_at');
            }
            if (! Schema::hasColumn('theme_settings', 'external_news_brief_daily_limit')) {
                $table->unsignedSmallInteger('external_news_brief_daily_limit')->default(15)->after('external_news_brief_ttl_days');
            }
            if (! Schema::hasColumn('theme_settings', 'external_news_notifications_enabled')) {
                $table->boolean('external_news_notifications_enabled')->default(false)->after('external_news_brief_daily_limit');
            }
            if (! Schema::hasColumn('theme_settings', 'external_news_notification_test_recipient')) {
                $table->string('external_news_notification_test_recipient', 191)->nullable()->after('external_news_notifications_enabled');
            }
            if (! Schema::hasColumn('theme_settings', 'external_news_promo_invite_enabled')) {
                $table->boolean('external_news_promo_invite_enabled')->default(false)->after('external_news_notification_test_recipient');
            }
        });
    }

    public function down(): void
    {
        Schema::table('theme_settings', function (Blueprint $table): void {
            foreach ([
                'external_news_promo_invite_enabled',
                'external_news_notification_test_recipient',
                'external_news_notifications_enabled',
                'external_news_brief_daily_limit',
                'external_news_brief_ttl_days',
                'external_news_intake_started_at',
            ] as $column) {
                if (Schema::hasColumn('theme_settings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};

