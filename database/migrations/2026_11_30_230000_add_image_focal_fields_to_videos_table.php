<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('videos', function (Blueprint $table): void {
            if (! Schema::hasColumn('videos', 'image_focal_mode')) {
                $table->string('image_focal_mode', 16)->default('auto')->after('image');
            }
            if (! Schema::hasColumn('videos', 'image_focal_x')) {
                $table->unsignedTinyInteger('image_focal_x')->nullable()->after('image_focal_mode');
            }
            if (! Schema::hasColumn('videos', 'image_focal_y')) {
                $table->unsignedTinyInteger('image_focal_y')->nullable()->after('image_focal_x');
            }
        });
    }

    public function down(): void
    {
        Schema::table('videos', function (Blueprint $table): void {
            $drop = array_values(array_filter(
                ['image_focal_mode', 'image_focal_x', 'image_focal_y'],
                static fn (string $col): bool => Schema::hasColumn('videos', $col)
            ));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};

