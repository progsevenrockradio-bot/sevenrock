<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('radio_programs')) {
            Schema::table('radio_programs', function (Blueprint $table): void {
                if (! Schema::hasColumn('radio_programs', 'first_published_at')) {
                    $table->timestamp('first_published_at')->nullable()->after('editorial_approved_at')->index();
                }
                if (! Schema::hasColumn('radio_programs', 'download_expires_at')) {
                    $table->timestamp('download_expires_at')->nullable()->after('first_published_at')->index();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('radio_programs')) {
            Schema::table('radio_programs', function (Blueprint $table): void {
                foreach (['download_expires_at', 'first_published_at'] as $col) {
                    if (Schema::hasColumn('radio_programs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};

