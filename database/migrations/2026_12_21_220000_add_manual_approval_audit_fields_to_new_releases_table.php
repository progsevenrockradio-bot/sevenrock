<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('new_releases')) {
            return;
        }

        Schema::table('new_releases', function (Blueprint $table): void {
            if (! Schema::hasColumn('new_releases', 'manual_approved_by')) {
                $table->unsignedBigInteger('manual_approved_by')->nullable()->after('reviewed_at')->index();
            }
            if (! Schema::hasColumn('new_releases', 'manual_approved_at')) {
                $table->timestamp('manual_approved_at')->nullable()->after('manual_approved_by');
            }
            if (! Schema::hasColumn('new_releases', 'manual_approval_warnings')) {
                $table->json('manual_approval_warnings')->nullable()->after('manual_approved_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('new_releases')) {
            return;
        }

        Schema::table('new_releases', function (Blueprint $table): void {
            foreach (['manual_approval_warnings', 'manual_approved_at', 'manual_approved_by'] as $col) {
                if (Schema::hasColumn('new_releases', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

