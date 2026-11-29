<?php

namespace App\Console\Commands;

use App\Services\ReleaseIntake\ReleasePromoterNotice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SendReleasePromoterNotices extends Command
{
    protected $signature = 'releases:notify-promoters';

    protected $description = 'Notifica al promotor autenticado después de la publicación web';

    public function handle(ReleasePromoterNotice $notices): int
    {
        $lock = Cache::lock('release-promoter-notices', 300);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            $this->line(json_encode($notices->send(), JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
