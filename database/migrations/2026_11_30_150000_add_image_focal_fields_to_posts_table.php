<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            if (! Schema::hasColumn('posts', 'image_focal_mode')) {
                $table->string('image_focal_mode', 16)->default('auto')->after('image_alt');
            }
            if (! Schema::hasColumn('posts', 'image_focal_x')) {
                $table->unsignedTinyInteger('image_focal_x')->nullable()->after('image_focal_mode');
            }
            if (! Schema::hasColumn('posts', 'image_focal_y')) {
                $table->unsignedTinyInteger('image_focal_y')->nullable()->after('image_focal_x');
            }
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $cols = array_values(array_filter(
                ['image_focal_y', 'image_focal_x', 'image_focal_mode'],
                static fn (string $c): bool => Schema::hasColumn('posts', $c)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
