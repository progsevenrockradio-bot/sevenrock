<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class PressSubmissionServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, function ($schedule): void {
            $schedule->command('press-submissions:notify --limit=25')->cron('0 6,12,20 * * *')->timezone('Europe/Madrid')->withoutOverlapping();
        });
    }
}
