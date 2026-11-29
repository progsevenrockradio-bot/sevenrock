<?php

namespace App\Console\Commands;

use App\Services\ReleaseIntake\ReleaseTelegramDigest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SendReleaseTelegramDigest extends Command
{
    protected $signature = 'releases:telegram-digest';

    protected $description = 'Envía resúmenes deduplicados de propuestas y publicaciones de lanzamientos';

    public function handle(ReleaseTelegramDigest $digest): int
    {
        $lock = Cache::lock('release-telegram-digest', 300);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            $this->line(json_encode($digest->send(), JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
