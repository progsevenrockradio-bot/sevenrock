<?php

namespace App\Services\ReleaseIntake;

use App\Models\NewRelease;
use App\Models\ReleaseIntakeSetting;
use App\Services\ExternalPrograms\ExternalProgramTelegramNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReleaseTelegramDigest
{
    public function capture(NewRelease $release, ?string $failure = null): void
    {
        if (! filter_var(ReleaseIntakeSetting::getValue('telegram_enabled', '0'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        $event = $failure !== null ? 'failed' : ($release->isPubliclyAccessible() ? 'published' : 'pending');
        if ($event === 'pending' && $release->effectiveReviewStatus() !== NewRelease::REVIEW_PENDING) {
            return;
        }
        if ($event === 'pending' && DB::table('release_telegram_events')->where('new_release_id', $release->id)->where('event', 'failed')->exists()) {
            return;
        }
        $reasons = $release->missingFieldsSummary();
        if (in_array($release->security_status, ['held_security', 'rejected', 'failed_metadata'], true)) {
            $reasons[] = 'Retención de seguridad';
        }
        if ($release->is_embargo_active && ($release->embargo_until === null || $release->embargo_until->isFuture())) {
            $reasons[] = 'Embargo activo';
        }
        $networks = [];
        foreach (ReleaseSocialLinks::HOSTS as $n => $hosts) {
            if (app(ReleaseSocialLinks::class)->normalize((string) $release->{$n.'_url'}, $n)) {
                $networks[] = $n;
            }
        }
        $payload = ['title' => Str::limit($release->artist_name.' — '.$release->title, 140), 'ready' => $reasons === [], 'reasons' => $reasons, 'networks' => $networks, 'error' => $failure];
        // A publication notification belongs to one actual approval, not every later metadata edit.
        $fingerprint = hash('sha256', $release->id.'|'.$event.'|'.($event === 'published' ? (string) $release->published_at : json_encode($payload)));
        DB::table('release_telegram_events')->insertOrIgnore(['new_release_id' => $release->id, 'event' => $event, 'fingerprint' => $fingerprint, 'payload' => json_encode($payload), 'created_at' => now(), 'updated_at' => now()]);
        if ($event === 'pending') {
            DB::table('release_telegram_events')->where('new_release_id', $release->id)->where('event', 'pending')->where('fingerprint', '!=', $fingerprint)->whereNull('notified_at')->update(['notified_at' => now(), 'last_error' => 'superseded']);
        }
    }

    /**
     * Registra un aviso único de incidencia editorial/IA con enlace administrativo para corregirla.
     */
    public function captureReviewIncident(NewRelease $release, string $reason): void
    {
        if (! filter_var(ReleaseIntakeSetting::getValue('telegram_enabled', '0'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $cleanReason = Str::limit(trim(strip_tags($reason)), 300);
        if ($cleanReason === '') {
            $cleanReason = 'Falta o falló la validación de la reseña editorial bilingüe.';
        }

        $reasons = $release->missingFieldsSummary();
        $networks = [];
        foreach (ReleaseSocialLinks::HOSTS as $n => $hosts) {
            if (app(ReleaseSocialLinks::class)->normalize((string) $release->{$n.'_url'}, $n)) {
                $networks[] = $n;
            }
        }

        $payload = [
            'title' => Str::limit($release->artist_name.' — '.$release->title, 140),
            'ready' => false,
            'reasons' => $reasons,
            'networks' => $networks,
            'error' => $cleanReason,
            'edit_url' => route('admin.new-releases.edit', $release),
        ];

        $fingerprint = hash('sha256', $release->id.'|failed|bilingual_review|'.$cleanReason);

        DB::table('release_telegram_events')->insertOrIgnore([
            'new_release_id' => $release->id,
            'event' => 'failed',
            'fingerprint' => $fingerprint,
            'payload' => json_encode($payload),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function captureRecent(): void
    {
        if (! filter_var(ReleaseIntakeSetting::getValue('telegram_enabled', '0'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        $since = ReleaseIntakeSetting::getValue('telegram_since');
        if (! $since) {
            return;
        }
        NewRelease::where('origin', 'email')->where('updated_at', '>=', $since)->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $r) {
                $this->capture($r);
            }
        });
    }

    public function failure(NewRelease $release, \Throwable $error): void
    {
        try {
            $reason = $error instanceof ValidationException
             ? implode('; ', array_merge(...array_values($error->errors())))
             : 'No se pudo completar la aprobación. Revisar el registro del servidor.';
            $this->capture($release, Str::limit(strip_tags($reason), 300));
        } catch (\Throwable $ignored) {
            Log::warning('ReleaseTelegramDigest: no se pudo registrar el aviso de fallo.');
        }
    }

    public function send(): array
    {
        $this->captureRecent();
        if (! filter_var(ReleaseIntakeSetting::getValue('telegram_enabled', '0'), FILTER_VALIDATE_BOOLEAN)) {
            return ['sent' => 0, 'reason' => 'disabled'];
        }
        $notifier = app(ExternalProgramTelegramNotifier::class);
        $token = $notifier->resolveBotToken();
        $chat = $notifier->resolveAdminChatId();
        if (! $token || ! $chat) {
            return ['sent' => 0, 'reason' => 'missing_telegram_configuration'];
        }
        $sent = 0;
        foreach (['pending', 'published', 'failed'] as $type) {
            $events = DB::table('release_telegram_events')->where('event', $type)->whereNull('notified_at')->where(fn ($q) => $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()))->orderBy('id')->limit(10)->get();
            // Do not send an obsolete pending alert after the editor already published/rejected it.
            $events = $events->filter(function ($e) use ($type) {
                $r = NewRelease::find($e->new_release_id);
                $valid = $r && ($type !== 'pending' || $r->effectiveReviewStatus() === NewRelease::REVIEW_PENDING);
                if (! $valid) {
                    DB::table('release_telegram_events')->where('id', $e->id)->update(['notified_at' => now(), 'last_error' => 'superseded']);
                }

                return $valid;
            });
            if ($events->isEmpty()) {
                continue;
            }
            $ready = $events->filter(fn ($e) => (json_decode($e->payload, true)['ready'] ?? false))->count();
            $heading = match ($type) {
                'pending' => '🎸 Lanzamientos pendientes de tu aprobación','published' => '✅ Lanzamientos publicados en SevenRock','failed' => '⚠️ Publicaciones no completadas'
            };
            $lines = [$heading, 'Cantidad: '.$events->count()];
            if ($type === 'pending') {
                $lines[] = 'Listos para revisión final: '.$ready.' · Incompletos o retenidos: '.($events->count() - $ready)."\nNo se publican sin tu aprobación.";
            }
            foreach ($events as $e) {
                $p = json_decode($e->payload, true);
                $lines[] = "\n#".$e->new_release_id.' '.$p['title'];
                $lines[] = 'Redes: '.($p['networks'] ? implode(', ', $p['networks']) : 'no incluidas');
                if ($type === 'pending' && $p['reasons']) {
                    $lines[] = 'Falta/revisar: '.Str::limit(implode(', ', $p['reasons']), 200);
                }
                if ($type === 'failed') {
                    $lines[] = $p['error'];
                    $lines[] = 'Corregir: '.($p['edit_url'] ?? route('admin.new-releases.edit', $e->new_release_id));
                }
            }
            $lines[] = "\nRevisar: ".url('/admin/new-releases?tab='.($type === 'published' ? 'published' : 'pending_review'));
            try {
                $response = Http::timeout(12)->post('https://api.telegram.org/bot'.$token.'/sendMessage', ['chat_id' => $chat, 'text' => implode("\n", $lines), 'disable_web_page_preview' => true]);
                $ok = $response->successful() && $response->json('ok') === true;
                $reason = $ok ? null : 'telegram_http_'.$response->status();
            } catch (\Throwable $ignored) {
                $ok = false;
                $reason = 'telegram_connection_error';
            }
            foreach ($events as $e) {
                DB::table('release_telegram_events')->where('id', $e->id)->update(['notified_at' => $ok ? now() : null, 'attempts' => $e->attempts + 1, 'last_error' => $reason, 'next_retry_at' => $ok ? null : now()->addMinutes(min(360, 5 * (2 ** min($e->attempts, 6)))), 'updated_at' => now()]);
            }
            if ($ok) {
                $sent += $events->count();
            }
        }

        return ['sent' => $sent, 'pending' => DB::table('release_telegram_events')->whereIn('event',['pending','published','failed'])->whereNull('notified_at')->count()];
    }
}
