<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['posts', 'new_releases'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->softDeletes();
                $t->unsignedBigInteger('trashed_by_user_id')->nullable();
                $t->json('trash_snapshot')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['posts', 'new_releases'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropSoftDeletes();
                $t->dropColumn(['trashed_by_user_id', 'trash_snapshot']);
            });
        }
    }
};
