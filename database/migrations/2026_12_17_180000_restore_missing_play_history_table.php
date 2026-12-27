<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Some installations record the original migration as run without its table.
        // Reuse the canonical schema and leave existing listening history untouched.
        if (! Schema::hasTable('play_history')) {
            $original = require __DIR__.'/2026_05_13_000004_create_play_history_table.php';
            $original->up();
        }
    }

    public function down(): void
    {
        // Repair only: rolling this change back must never delete listening history.
    }
};
