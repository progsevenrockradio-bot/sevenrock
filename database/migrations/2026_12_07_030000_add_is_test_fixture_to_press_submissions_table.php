<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('press_submissions', 'is_test_fixture')) {
            Schema::table('press_submissions', function (Blueprint $table): void {
                $table->boolean('is_test_fixture')->default(false)->index()->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('press_submissions', 'is_test_fixture')) {
            Schema::table('press_submissions', function (Blueprint $table): void {
                $table->dropIndex(['is_test_fixture']);
                $table->dropColumn('is_test_fixture');
            });
        }
    }
};

