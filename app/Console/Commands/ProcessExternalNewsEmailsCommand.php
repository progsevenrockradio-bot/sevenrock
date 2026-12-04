<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ThemeSetting;
use App\Services\ExternalNewsIntakeService;
use Illuminate\Console\Command;

class ProcessExternalNewsEmailsCommand extends Command
{
    protected $signature = 'emails:process-external-news
                            {--audit : Muestra únicamente el estado de los buzones y fecha de inicio sin conectar IMAP}
                            {--set-start-now : Establece external_news_intake_started_at a la fecha/hora actual si aún no existe}
                            {--mailbox= : Limita la lectura a un buzón concreto (press.sevenrockradio@gmail.com o sevenrockradio@gmail.com)}
                            {--limit=25 : Tamaño de lote por página incremental IMAP (no descarta correos anteriores)}
                            {--dry-run : Simulación editorial completa sin persistir publicaciones ni enviar correos/Telegram}';

    protected $description = 'Procesa noticias externas y avisos breves desde press.sevenrockradio@gmail.com y sevenrockradio@gmail.com (separado de Darth Vader y programas).';

    public function handle(ExternalNewsIntakeService $service): int
    {
        $settings = ThemeSetting::current();

        if ($this->option('set-start-now')) {
            if ($settings->external_news_intake_started_at === null) {
                $settings->external_news_intake_started_at = now();
                $settings->save();
                $this->info('Fecha de inicio del circuito establecida en: ' . $settings->external_news_intake_started_at->toDateTimeString());
            } else {
                $this->info('Fecha de inicio existente conservada: ' . $settings->external_news_intake_started_at->toDateTimeString());
            }
        }

        if ($this->option('audit')) {
            $configs = $service->inspectMailboxConfiguration($settings);
            $this->info('Auditoría de buzones de noticias externas (sin credenciales):');
            foreach ($configs as $mailbox => $cfg) {
                $status = $cfg['connected'] ? 'CONECTADO' : 'PENDIENTE DE CREDENCIALES';
                $this->line(" - {$mailbox}: {$status} (origen={$cfg['source']}, imap=" . ($cfg['has_imap'] ? 'sí' : 'no') . ', smtp=' . ($cfg['has_smtp'] ? 'sí' : 'no') . ')');
            }
            $this->line(' - external_news_intake_started_at: ' . ($settings->external_news_intake_started_at?->toDateTimeString() ?? 'no definida (usará inicio del día actual)'));
            $this->line(' - email_daily_posts_limit efectivo: ' . (int) ($settings->email_daily_posts_limit ?? ExternalNewsIntakeService::DEFAULT_EFFECTIVE_DAILY_POSTS_LIMIT));
            $this->line(' - email_processing_enabled: ' . ($settings->email_processing_enabled ? 'true' : 'false'));
            $this->line(' - email_auto_publish: ' . ($settings->email_auto_publish ? 'true' : 'false'));
            $this->line(' - external_news_notifications_enabled: ' . ($settings->external_news_notifications_enabled ? 'true' : 'false'));
            $this->line(' - external_news_promo_invite_enabled: ' . ($settings->external_news_promo_invite_enabled ? 'true' : 'false'));

            return self::SUCCESS;
        }

        if (! (bool) ($settings->email_processing_enabled ?? false)) {
            $this->info('El procesamiento de correos está deshabilitado (email_processing_enabled=false).');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));
        $mailbox = $this->option('mailbox') ? (string) $this->option('mailbox') : null;

        $outcome = $service->pollMailboxes($dryRun, $limit, $mailbox);

        if ($outcome['missing_mailboxes'] !== []) {
            $this->warn('Buzones sin credenciales IMAP conectadas: ' . implode(', ', $outcome['missing_mailboxes']));
        }

        $r = $outcome['results'];
        if ($dryRun) {
            $this->info(sprintf('Simulación editorial completa [dry-run]: %d mensajes evaluados sin modificar BD ni enviar notificaciones.', $r['processed']));
            foreach ($outcome['dry_run_items'] as $item) {
                $this->line(sprintf(
                    '  • %s => clase=%s | resultado=%s',
                    $item['subject'] ?: '(sin asunto)',
                    $item['classification'] ?? 'n/a',
                    $item['would_result'] ?? 'n/a'
                ));
            }

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Circuito noticias externas [%d buzones]: procesados=%d, publicados=%d, avisos=%d, duplicados=%d, incidencias=%d, retenidos=%d, aplazados=%d, históricos=%d (recuperados=%d)',
            $outcome['mailboxes_checked'],
            $r['processed'],
            $r['published'],
            $r['briefs'],
            $r['duplicates'],
            $r['incidents'],
            $r['held'],
            $r['deferred'],
            $r['historical'],
            $outcome['pending_recovery']['retried'] ?? 0
        ));

        return self::SUCCESS;
    }
}

