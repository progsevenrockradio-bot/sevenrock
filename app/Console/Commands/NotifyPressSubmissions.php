<?php

namespace App\Console\Commands;

use App\Models\PressSubmission;
use App\Services\PressSubmissionNotifications;
use Illuminate\Console\Command;

class NotifyPressSubmissions extends Command
{
    protected $signature = 'press-submissions:notify {--limit=25}';
    protected $description = 'Procesa avisos de recepción y publicación del formulario, sin publicar contenido';

    public function handle(PressSubmissionNotifications $notifier): int
    {
        if (! config('press_submissions.notifications_enabled')) {
            $this->info('Avisos desactivados.');
            return self::SUCCESS;
        }

        $configuredRecipient = config('press_submissions.notifications_test_recipient');
        $hasConfiguredRecipient = is_string($configuredRecipient)
            ? trim($configuredRecipient) !== ''
            : $configuredRecipient !== null;

        if (config('press_submissions.notifications_test_mode') || $hasConfiguredRecipient) {
            $this->info('Modo prueba activo: el lote programado no procesa envíos reales.');
            return self::SUCCESS;
        }

        $cutoffResult = $notifier->resolveLiveCutoff();
        if (! $cutoffResult['ok']) {
            $this->error($cutoffResult['message']);
            return self::FAILURE;
        }

        $query = PressSubmission::real()
            ->whereNull('publication_notified_at')
            ->where('created_at', '>=', $cutoffResult['cutoff'])
            ->where(function ($q) {
                $q->whereNull('mail_state')->orWhereNotIn('mail_state', ['sending', 'requires_review']);
            });

        $results = [];
        $query
            ->orderByRaw('CASE WHEN mail_attempted_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('mail_attempted_at')
            ->orderBy('created_at')
            ->limit(max(1, min(100, (int) $this->option('limit'))))
            ->get()
            ->each(function ($s) use ($notifier, &$results) {
                $result = $notifier->process($s);
                $results[$result] = ($results[$result] ?? 0) + 1;
                if (! in_array($result, ['not_test_fixture', 'test_fixture_excluded_from_live', 'invalid_test_recipient', 'invalid_test_fixture_recipient', 'before_notifications_cutoff', 'missing_notifications_since', 'invalid_notifications_since'], true)) {
                    // Rotate non-send candidates as well; do not starve newer submissions.
                    $s->refresh()->update(['mail_attempted_at' => now()]);
                }
            });

        $this->line(json_encode($results));
        return self::SUCCESS;
    }
}
