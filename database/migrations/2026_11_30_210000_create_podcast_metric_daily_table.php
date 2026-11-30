<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('podcast_metric_daily')) {
            return;
        }

        // Recuento diario agregado por episodio y métrica. Sin IP, usuario ni identificadores personales.
        Schema::create('podcast_metric_daily', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('radio_program_id');
            $table->unsignedBigInteger('master_program_id')->nullable()->index();
            $table->string('metric', 32);
            $table->date('metric_date');
            $table->unsignedInteger('count')->default(0);
            $table->timestamps();

            $table->unique(['radio_program_id', 'metric', 'metric_date'], 'podcast_metric_daily_unique');
            $table->index(['metric', 'metric_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('podcast_metric_daily');
    }
};

