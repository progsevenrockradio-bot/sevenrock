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
            if (! Schema::hasColumn('new_releases', 'description_en')) {
                $table->longText('description_en')->nullable()->after('description');
            }
            if (! Schema::hasColumn('new_releases', 'review_content_hash')) {
                $table->string('review_content_hash', 64)->nullable()->after('description_en');
                $table->index('review_content_hash', 'new_releases_review_content_hash_idx');
            }
            if (! Schema::hasColumn('new_releases', 'review_generated_at')) {
                $table->timestamp('review_generated_at')->nullable()->after('review_content_hash');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('new_releases')) {
            return;
        }

        Schema::table('new_releases', function (Blueprint $table): void {
            if (Schema::hasColumn('new_releases', 'review_generated_at')) {
                $table->dropColumn('review_generated_at');
            }
            if (Schema::hasColumn('new_releases', 'review_content_hash')) {
                $table->dropIndex('new_releases_review_content_hash_idx');
                $table->dropColumn('review_content_hash');
            }
            if (Schema::hasColumn('new_releases', 'description_en')) {
                $table->dropColumn('description_en');
            }
        });
    }
};

