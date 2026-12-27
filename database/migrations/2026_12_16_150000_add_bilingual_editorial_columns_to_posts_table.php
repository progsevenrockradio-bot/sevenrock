<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            if (! Schema::hasColumn('posts', 'title_en')) {
                $table->string('title_en')->nullable()->after('title');
            }
            if (! Schema::hasColumn('posts', 'excerpt_en')) {
                $table->text('excerpt_en')->nullable()->after('excerpt');
            }
            if (! Schema::hasColumn('posts', 'content_en')) {
                $table->longText('content_en')->nullable()->after('content');
            }
            if (! Schema::hasColumn('posts', 'editorial_readiness')) {
                $table->json('editorial_readiness')->nullable()->after('status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $cols = array_filter(
                ['title_en', 'excerpt_en', 'content_en', 'editorial_readiness'],
                static fn (string $c): bool => Schema::hasColumn('posts', $c)
            );
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
