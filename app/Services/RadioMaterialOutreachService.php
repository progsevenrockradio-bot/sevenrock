<?php

declare(strict_types=1);

namespace App\Services;

use App\Mail\PressSubmissionNotice;
use App\Models\EmailPostSanitizedMeta;
use App\Models\ExternalNewsIngestion;
use App\Models\MarketingMailAccount;
use App\Models\Post;
use App\Models\RadioMaterialItem;
use App\Models\ReleaseDataRequest;
use App\Models\ThemeSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Avisos individuales de selecciÃ³n para radio, solicitudes iniciales de materiales faltantes
 * y procesamiento de respuestas, enviados exclusivamente desde press.sevenrockradio@gmail.com.
 */
class RadioMaterialOutreachService
{
    public const PRESS_SENDER = 'press.sevenrockradio@gmail.com';

    public function sendSelectionNotice(
        RadioMaterialItem $item,
        ?string $confirmedBroadcastAt = null,
        bool $dryRun = false,
        ?string $testRecipient = null
    ): array {
        if (! $item->selected_for_radio) {
            return ['ok' => false, 'status' => 'not_selected', 'message' => 'La pieza no estÃ¡ marcada como seleccionada para radio (publicar noticia no implica selecciÃ³n).'];
        }
        if ($item->selection_notice_status === 'sent') {
            return ['ok' => false, 'status' => 'already_sent', 'message' => 'El aviso de selecciÃ³n ya fue enviado anteriormente para este registro.'];
        }

        $recipient = $testRecipient ?: $item->verified_contact_email;
        if (! $recipient || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'status' => 'no_verified_contact', 'message' => 'Sin contacto humano verificado (remitente tÃ©cnico o ausente).'];
        }

        $artist = $item->artist_name ?: 'su proyecto';
        $piece = $item->release_title ?: ($item->subject ?: 'su propuesta musical');
        $confirmedAt = $confirmedBroadcastAt ?: ($item->radio_broadcast_at?->format('d/m/Y H:i'));
        $scheduleLine = $confirmedAt ? "\nFecha y hora confirmadas de emisiÃ³n: {$confirmedAt} (hora peninsular espaÃ±ola).\n" : '';

        $subject = "SelecciÃ³n para programaciÃ³n de Seven Rock Radio | {$artist}";
        $body = "Hola:\n\nNos complace confirmar que Â«{$piece}Â» de {$artist} ha sido seleccionado para la programaciÃ³n musical de Seven Rock Radio.\n{$scheduleLine}\nGracias por compartir su mÃºsica con nuestra audiencia.\n\nAtentamente,\nSeven Rock Radio";

        if ($dryRun) {
            return ['ok' => true, 'status' => 'dry_run', 'recipient' => $recipient, 'subject' => $subject, 'body' => $body];
        }

        $sent = $this->sendViaPressMailer($recipient, $subject, $body);
        if (! $sent['ok']) {
            $item->update(['selection_notice_status' => 'failed']);

            return ['ok' => false, 'status' => 'send_failed', 'message' => $sent['message']];
        }

        $item->update([
            'selection_notice_status'    => 'sent',
            'selection_notice_sent_at'   => now(),
            'selection_notice_recipient' => $recipient,
        ]);

        return ['ok' => true, 'status' => 'sent', 'recipient' => $recipient, 'subject' => $subject];
    }

    public function sendMissingMaterialRequest(
        RadioMaterialItem $item,
        bool $dryRun = false,
        ?string $testRecipient = null,
        bool $enforceCutoff = false,
        ?Carbon $since = null
    ): array {
        $item = $item->fresh() ?? $item;

        $statusNow = (string) ($item->missing_request_status ?? 'none');
        if ($statusNow === 'sent') {
            return ['ok' => false, 'status' => 'already_sent', 'message' => 'Ya se enviÃ³ una solicitud inicial para este caso; no se repite en cada ronda.'];
        }
        if ($statusNow === 'replied') {
            return ['ok' => false, 'status' => 'already_replied', 'message' => 'El caso ya recibiÃ³ respuesta; no se reenvÃ­a solicitud.'];
        }
        if ($statusNow === 'sending') {
            return ['ok' => false, 'status' => 'in_progress', 'message' => 'EnvÃ­o en curso por otro proceso; omitido por concurrencia.'];
        }
        if ($statusNow === 'uncertain') {
            return ['ok' => false, 'status' => 'uncertain_pending_verification', 'message' => 'Resultado SMTP previo incierto; pendiente de verificaciÃ³n antes de reintentar.'];
        }
        if ($statusNow === 'failed') {
            return ['ok' => false, 'status' => 'previous_failed', 'message' => 'Fallo previo confirmado en solicitud; no se reenvÃ­a automÃ¡ticamente.'];
        }

        $recipient = $testRecipient ?: $item->verified_contact_email;
        if (! $recipient || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'status' => 'no_verified_contact', 'message' => 'Sin contacto humano verificado para solicitar materiales.'];
        }

        $resolved = $this->resolveLinkedPostAndIngestion($item);
        if (! empty($resolved['ambiguous'])) {
            return ['ok' => false, 'status' => 'ambiguous_post_association', 'message' => (string) ($resolved['reason'] ?? 'AsociaciÃ³n ambigua con noticias existentes; requiere revisiÃ³n.')];
        }
        $post = $resolved['post'];
        $ingestion = $resolved['ingestion'];
        $item = $item->fresh() ?? $item;

        $eligibility = $this->evaluateMusicalEligibility($item, $post, $ingestion);
        if (! $eligibility['eligible']) {
            return ['ok' => false, 'status' => 'ineligible', 'message' => $eligibility['reason']];
        }

        if ($enforceCutoff && $item->received_at !== null) {
            $cutoff = $since ?? $this->resolveOutreachCutoff();
            if ($item->received_at->lt($cutoff)) {
                return ['ok' => false, 'status' => 'before_cutoff', 'message' => 'Registro anterior al corte temporal vigente.'];
            }
        }

        if ($item->material_status === RadioMaterialItem::STATUS_FOLDER_PENDING) {
            return ['ok' => false, 'status' => 'analysis_pending', 'message' => 'AnÃ¡lisis o descarga de material de prensa pendiente; no se declara ausente todavÃ­a.'];
        }
        if ($post?->sanitizedMeta && in_array((string) $post->sanitizedMeta->image_recovery_status, ['pending_retry', 'in_progress'], true)) {
            return ['ok' => false, 'status' => 'analysis_pending', 'message' => 'RecuperaciÃ³n de portada en curso o pendiente de reintento.'];
        }

        $recoveredBeforeSend = false;
        if ($post && trim((string) ($post->featured_image ?? '')) === '') {
            $recRes = app(EditorialRecoveryService::class)->reevaluatePost($post, isManualAction: false, attemptAutoPublish: false);
            if (! empty($recRes['image_recovered'])) {
                $recoveredBeforeSend = true;
            }
            $post = $post->fresh(['sanitizedMeta']);
            $item = $item->fresh() ?? $item;
        }

        $hasCover = $post
            ? (trim((string) ($post->featured_image ?? '')) !== '' || (int) $item->attached_images_count > 0 || (int) $item->linked_images_count > 0)
            : ((int) $item->attached_images_count > 0 || (int) $item->linked_images_count > 0);
        $needsCover = ! $hasCover;

        $blocks = (array) ($post?->editorial_readiness['blocking_reasons'] ?? []);
        $incidentStr = mb_strtolower((string) ($post?->sanitizedMeta?->incident_reason ?? ''));
        $needsCoverPermissionOnly = $hasCover && (
            in_array('missing_image_credit', $blocks, true)
            || in_array('missing_image_permission', $blocks, true)
            || str_contains($incidentStr, 'crÃ©dito')
            || str_contains($incidentStr, 'credito')
            || str_contains($incidentStr, 'autorizaciÃ³n')
            || str_contains($incidentStr, 'autorizacion')
            || str_contains($incidentStr, 'permiso')
            || in_array((string) $item->broadcast_permission, ['pending_credit', 'pending_permission'], true)
        );

        $hasValidMp3 = $item->material_status === RadioMaterialItem::STATUS_MP3_AVAILABLE
            && ($item->file_format === null || strtolower((string) $item->file_format) === 'mp3');
        $needsMp3 = ! $hasValidMp3;

        if (! $needsCover && ! $needsCoverPermissionOnly && ! $needsMp3) {
            return ['ok' => false, 'status' => 'nothing_missing', 'recovered_before_send' => $recoveredBeforeSend, 'message' => 'No faltan portada, permiso ni MP3; no es necesario enviar solicitud.'];
        }

        if ($needsCover && $needsMp3) {
            $missingType = 'both';
        } elseif ($needsCoverPermissionOnly && $needsMp3) {
            $missingType = 'cover_permission_mp3';
        } elseif ($needsCover) {
            $missingType = 'cover';
        } elseif ($needsCoverPermissionOnly) {
            $missingType = 'cover_permission';
        } else {
            $missingType = 'mp3';
        }

        $caseKey = $this->resolveCaseIdentityKey($item, $recipient);
        if ($this->hasExistingCaseRequest($item, $caseKey, $recipient)) {
            return ['ok' => false, 'status' => 'duplicate_case_already_requested', 'recovered_before_send' => $recoveredBeforeSend, 'message' => 'El mismo caso ya tiene una solicitud activa o enviada en otro registro o buzÃ³n.'];
        }

        $artist = $item->artist_name ?: 'su banda';
        $piece = $item->release_title ?: ($item->subject ?: 'la pieza');

        $parts = [];
        if ($needsCover) {
            $parts[] = '- Imagen promocional o portada utilizable (JPG/PNG) junto con autorizaciÃ³n expresa para su publicaciÃ³n editorial en Seven Rock Radio.';
        } elseif ($needsCoverPermissionOnly) {
            $parts[] = '- AutorizaciÃ³n expresa de uso editorial y crÃ©dito fotogrÃ¡fico de la imagen ya recibida para su publicaciÃ³n en Seven Rock Radio.';
        }
        if ($needsMp3) {
            $parts[] = '- Archivo de audio exclusivamente en formato MP3 (nunca WAV ni FLAC) para valorar su posible inclusiÃ³n en programaciÃ³n de radio (la falta de MP3 no bloquea una noticia editorial completa y este pedido no implica compromiso de emisiÃ³n ni selecciÃ³n).';
        }

        $subject = "Solicitud de material pendiente | {$artist} â€” {$piece} [#{$item->id}]";
        $body = "Hola:\n\nRespecto a Â«{$piece}Â» de {$artist}, necesitamos Ãºnicamente el siguiente material pendiente:\n\n"
            . implode("\n", $parts)
            . "\n\nPueden responder directamente a este correo adjuntando el archivo o facilitando un enlace directo de descarga.\n\nGracias,\nSeven Rock Radio";

        if ($dryRun) {
            return [
                'ok'                    => true,
                'status'                => 'dry_run',
                'missing_type'          => $missingType,
                'recipient'             => $recipient,
                'subject'               => $subject,
                'body'                  => $body,
                'case_key'              => $caseKey,
                'recovered_before_send' => $recoveredBeforeSend,
            ];
        }

        $lock = Cache::lock('radio:missing_request:' . sha1($caseKey), 30);
        if (! $lock->get()) {
            return ['ok' => false, 'status' => 'concurrent_lock', 'recovered_before_send' => $recoveredBeforeSend, 'message' => 'Otro proceso estÃ¡ tramitando este mismo caso.'];
        }

        try {
            if ($this->hasExistingCaseRequest($item, $caseKey, $recipient)) {
                return ['ok' => false, 'status' => 'duplicate_case_already_requested', 'recovered_before_send' => $recoveredBeforeSend, 'message' => 'El mismo caso ya fue solicitado concurrentemente.'];
            }

            if (! $dryRun) {
                $tz = config('app.timezone', 'Europe/Madrid');
                $todayStartApp = now($tz)->startOfDay()->setTimezone(config('app.timezone', 'UTC'));
                $dailyLimit = max(1, (int) config('services.radio_outreach.daily_limit', 2));

                if ($this->isContactInCooldown($recipient, $todayStartApp)) {
                    return ['ok' => false, 'status' => 'contact_cooldown_active', 'recovered_before_send' => $recoveredBeforeSend, 'message' => 'El contacto ya recibió una solicitud hoy (enfriamiento vigente).'];
                }

                if ($this->countSharedSentToday($todayStartApp) >= $dailyLimit) {
                    return ['ok' => false, 'status' => 'daily_limit_reached', 'recovered_before_send' => $recoveredBeforeSend, 'message' => "Límite diario compartido alcanzado ({$dailyLimit}/día)."];
                }
            }

            $claimed = RadioMaterialItem::query()
                ->where('id', $item->id)
                ->where('missing_request_status', 'none')
                ->update([
                    'missing_request_status' => 'sending',
                    'missing_request_type'   => $missingType,
                    'updated_at'             => now(),
                ]);

            if ($claimed === 0) {
                return ['ok' => false, 'status' => 'already_claimed_or_sent', 'recovered_before_send' => $recoveredBeforeSend, 'message' => 'El registro ya fue reclamado o enviado por otra ejecuciÃ³n.'];
            }

            $sent = $this->sendViaPressMailer($recipient, $subject, $body);
            if (! $sent['ok']) {
                $nextStatus = ! empty($sent['uncertain']) ? 'uncertain' : 'failed';
                $noteStamp = '[' . strtoupper($nextStatus) . ' ' . now()->format('Y-m-d H:i') . "] {$sent['message']}";
                RadioMaterialItem::query()->where('id', $item->id)->update([
                    'missing_request_status'  => $nextStatus,
                    'missing_request_sent_at' => $nextStatus === 'uncertain' ? now() : null,
                    'notes'                   => trim(($item->notes ? $item->notes . "\n" : '') . $noteStamp),
                ]);

                return [
                    'ok'                    => false,
                    'status'                => $nextStatus === 'uncertain' ? 'smtp_uncertain' : 'send_failed',
                    'recovered_before_send' => $recoveredBeforeSend,
                    'message'               => $sent['message'],
                ];
            }

            $msgId = $sent['message_id'] ?? null;
            $noteStamp = '[MISSING_REQ_SENT ' . now()->format('Y-m-d H:i') . " type={$missingType} to={$recipient}" . ($msgId ? " msgid={$msgId}" : '') . ']';
            RadioMaterialItem::query()->where('id', $item->id)->update([
                'missing_request_status'     => 'sent',
                'missing_request_type'       => $missingType,
                'missing_request_sent_at'    => now(),
                'missing_request_message_id' => $msgId,
                'notes'                      => trim(($item->notes ? $item->notes . "\n" : '') . $noteStamp),
            ]);

            return [
                'ok'                    => true,
                'status'                => 'sent',
                'missing_type'          => $missingType,
                'recipient'             => $recipient,
                'message_id'            => $msgId,
                'case_key'              => $caseKey,
                'recovered_before_send' => $recoveredBeforeSend,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{post: ?Post, ingestion: ?ExternalNewsIngestion, ambiguous: bool, reason: ?string}
     */
    protected function resolveLinkedPostAndIngestion(RadioMaterialItem $item): array
    {
        $post = $item->post_id ? Post::with('sanitizedMeta')->find($item->post_id) : null;
        $ingestion = $item->ingestion_id ? ExternalNewsIngestion::find($item->ingestion_id) : null;

        if ($post && $ingestion) {
            return ['post' => $post, 'ingestion' => $ingestion, 'ambiguous' => false, 'reason' => null];
        }

        $msgIds = [];
        if (! empty($item->primary_message_id)) {
            $msgIds[] = trim((string) $item->primary_message_id, "<> \t\r\n");
        }
        foreach ((array) ($item->source_references ?? []) as $ref) {
            if (! empty($ref['message_id'])) {
                $msgIds[] = trim((string) $ref['message_id'], "<> \t\r\n");
            }
        }
        $msgIds = array_values(array_unique(array_filter($msgIds)));

        if ($msgIds !== []) {
            if (! $ingestion) {
                $ings = ExternalNewsIngestion::query()->whereIn('message_id', $msgIds)->get();
                $ingPostIds = $ings->pluck('post_id')->filter()->unique()->values();
                if ($ingPostIds->count() > 1) {
                    return ['post' => null, 'ingestion' => null, 'ambiguous' => true, 'reason' => 'MÃºltiples ingestas con distinto post_id coinciden por Message-ID.'];
                }
                if ($ings->count() === 1) {
                    $ingestion = $ings->first();
                    if (! $post && $ingestion->post_id) {
                        $post = Post::with('sanitizedMeta')->find($ingestion->post_id);
                    }
                }
            }

            if (! $post) {
                $metas = EmailPostSanitizedMeta::query()->whereIn('source_message_id', $msgIds)->get();
                $metaPostIds = $metas->pluck('post_id')->filter()->unique()->values();
                if ($metaPostIds->count() > 1) {
                    return ['post' => null, 'ingestion' => null, 'ambiguous' => true, 'reason' => 'MÃºltiples noticias coinciden por source_message_id.'];
                }
                if ($metaPostIds->count() === 1) {
                    $post = Post::with('sanitizedMeta')->find((int) $metaPostIds->first());
                }
            }
        }

        $subj = trim((string) $item->subject);
        if (! $post && $subj !== '') {
            $subjMetas = EmailPostSanitizedMeta::query()->where('source_subject', $subj)->get();
            $subjPostIds = $subjMetas->pluck('post_id')->filter()->unique()->values();
            if ($subjPostIds->count() > 1) {
                $senders = array_values(array_unique(array_filter([
                    strtolower(trim((string) $item->sender_email)),
                    strtolower(trim((string) $item->verified_contact_email)),
                ])));
                if ($senders !== []) {
                    $narrowed = $subjMetas->filter(fn ($m) => in_array(strtolower(trim((string) $m->sender_email)), $senders, true));
                    if ($narrowed->isNotEmpty()) {
                        $subjPostIds = $narrowed->pluck('post_id')->filter()->unique()->values();
                    }
                }
            }
            if ($subjPostIds->count() > 1) {
                return ['post' => null, 'ingestion' => null, 'ambiguous' => true, 'reason' => 'AsociaciÃ³n ambigua: mÃºltiples noticias comparten source_subject.'];
            }
            if ($subjPostIds->count() === 1) {
                $post = Post::with('sanitizedMeta')->find((int) $subjPostIds->first());
            }
        }

        $updates = [];
        if ($post && ! $item->post_id) {
            $updates['post_id'] = $post->id;
        }
        if ($ingestion && ! $item->ingestion_id) {
            $updates['ingestion_id'] = $ingestion->id;
        }
        if ($updates !== []) {
            RadioMaterialItem::query()->where('id', $item->id)->update($updates);
        }

        return ['post' => $post, 'ingestion' => $ingestion, 'ambiguous' => false, 'reason' => null];
    }

    public function resolveCaseIdentityKey(RadioMaterialItem $item, ?string $recipient = null): string
    {
        if (! empty($item->primary_message_id)) {
            return 'msgid:' . strtolower(trim((string) $item->primary_message_id));
        }
        if (! empty($item->dedupe_key)) {
            return 'dedupe:' . strtolower(trim((string) $item->dedupe_key));
        }
        if (! empty($item->post_id)) {
            return 'post:' . (string) $item->post_id;
        }
        $artist = strtolower(trim((string) $item->artist_name));
        $release = strtolower(trim((string) $item->release_title));
        $rcpt = strtolower(trim((string) ($recipient ?? $item->verified_contact_email)));

        return 'case:' . sha1($artist . '|' . $release . '|' . $rcpt);
    }

    protected function hasExistingCaseRequest(RadioMaterialItem $item, string $caseKey, string $recipient): bool
    {
        $activeStatuses = ['sending', 'sent', 'uncertain', 'replied'];

        $inOutreach = RadioMaterialItem::query()
            ->where('id', '!=', $item->id)
            ->whereIn('missing_request_status', $activeStatuses)
            ->where(function ($q) use ($item, $recipient): void {
                if (! empty($item->primary_message_id)) {
                    $q->orWhere('primary_message_id', $item->primary_message_id);
                }
                if (! empty($item->dedupe_key)) {
                    $q->orWhere('dedupe_key', $item->dedupe_key);
                }
                if (! empty($item->post_id)) {
                    $q->orWhere('post_id', $item->post_id);
                }
                $artist = trim((string) $item->artist_name);
                $release = trim((string) $item->release_title);
                if ($artist !== '' && $release !== '') {
                    $q->orWhere(function ($sub) use ($artist, $release, $recipient): void {
                        $sub->whereRaw('LOWER(artist_name) = ?', [strtolower($artist)])
                            ->whereRaw('LOWER(release_title) = ?', [strtolower($release)])
                            ->whereRaw('LOWER(verified_contact_email) = ?', [strtolower($recipient)]);
                    });
                }
            })
            ->exists();

        if ($inOutreach) {
            return true;
        }

        if (! Schema::hasTable('release_data_requests')) {
            return false;
        }

        $releaseTitle = mb_strtolower(trim((string) $item->release_title));
        $subject = mb_strtolower(trim((string) $item->subject));

        return ReleaseDataRequest::query()
            ->whereRaw('LOWER(recipient_email) = ?', [strtolower(trim($recipient))])
            ->whereIn('status', [
                ReleaseDataRequest::STATUS_SENDING,
                ReleaseDataRequest::STATUS_SENT,
                'uncertain',
                ReleaseDataRequest::STATUS_SUBMITTED,
                ReleaseDataRequest::STATUS_REPLIED,
            ])
            ->whereHas('newRelease', function ($q) use ($releaseTitle, $subject, $item): void {
                $q->where(function ($sub) use ($releaseTitle, $subject, $item): void {
                    if ($releaseTitle !== '') {
                        $sub->orWhereRaw('LOWER(TRIM(title)) = ?', [$releaseTitle]);
                    }
                    if ($subject !== '') {
                        $sub->orWhereRaw('LOWER(TRIM(source_subject)) = ?', [$subject]);
                    }
                    if (! empty($item->primary_message_id)) {
                        $sub->orWhere('source_message_id', trim((string) $item->primary_message_id, "<> \t\r\n"));
                    }
                });
            })
            ->exists();
    }

    protected function countSharedSentToday(Carbon $todayStartApp): int
    {
        $outreachSent = RadioMaterialItem::query()
            ->whereIn('missing_request_status', ['sent', 'uncertain'])
            ->where('missing_request_sent_at', '>=', $todayStartApp)
            ->count();

        $releaseSent = Schema::hasTable('release_data_requests')
            ? ReleaseDataRequest::query()
                ->whereIn('status', [
                    ReleaseDataRequest::STATUS_SENDING,
                    ReleaseDataRequest::STATUS_SENT,
                    'uncertain',
                    ReleaseDataRequest::STATUS_SUBMITTED,
                    ReleaseDataRequest::STATUS_REPLIED,
                ])
                ->where('sent_at', '>=', $todayStartApp)
                ->count()
            : 0;

        return $outreachSent + $releaseSent;
    }

    protected function isContactInCooldown(string $recipient, Carbon $todayStartApp): bool
    {
        $lower = strtolower(trim($recipient));
        if ($lower === '') {
            return false;
        }

        $inOutreach = RadioMaterialItem::query()
            ->whereRaw('LOWER(verified_contact_email) = ?', [$lower])
            ->whereIn('missing_request_status', ['sending', 'sent', 'uncertain'])
            ->where('missing_request_sent_at', '>=', $todayStartApp)
            ->exists();

        if ($inOutreach) {
            return true;
        }

        if (! Schema::hasTable('release_data_requests')) {
            return false;
        }

        return ReleaseDataRequest::query()
            ->whereRaw('LOWER(recipient_email) = ?', [$lower])
            ->whereIn('status', [
                ReleaseDataRequest::STATUS_SENDING,
                ReleaseDataRequest::STATUS_SENT,
                'uncertain',
                ReleaseDataRequest::STATUS_SUBMITTED,
                ReleaseDataRequest::STATUS_REPLIED,
            ])
            ->where('sent_at', '>=', $todayStartApp)
            ->exists();
    }

    public function linkReplyToMissingRequest(
        string $senderEmail,
        string $subject,
        ?string $inReplyTo = null,
        ?string $references = null
    ): ?RadioMaterialItem {
        $threadTokens = [];
        foreach ([$inReplyTo, $references] as $hdr) {
            if ($hdr && preg_match_all('/<([^>\s]+)>/', $hdr, $matches)) {
                foreach ($matches[1] as $tok) {
                    $threadTokens[] = strtolower(trim($tok));
                    $threadTokens[] = '<' . strtolower(trim($tok)) . '>';
                }
            } elseif ($hdr && trim($hdr) !== '') {
                $threadTokens[] = strtolower(trim($hdr));
            }
        }
        $threadTokens = array_values(array_unique(array_filter($threadTokens)));

        if ($threadTokens !== []) {
            $byThread = RadioMaterialItem::query()
                ->whereIn('missing_request_status', ['sent', 'replied'])
                ->where(function ($q) use ($threadTokens): void {
                    foreach ($threadTokens as $tok) {
                        $q->orWhereRaw('LOWER(missing_request_message_id) = ?', [$tok]);
                    }
                })
                ->first();
            if ($byThread) {
                if ($byThread->missing_request_status !== 'replied') {
                    $byThread->update(['missing_request_status' => 'replied']);
                }

                return $byThread;
            }
        }

        $sender = strtolower(trim($senderEmail));
        if ($sender === '') {
            return null;
        }

        if (preg_match('/\[#(\d+)\]/', $subject, $idMatch)) {
            $byId = RadioMaterialItem::query()
                ->where('id', (int) $idMatch[1])
                ->whereIn('missing_request_status', ['sent', 'replied'])
                ->where(function ($q) use ($sender): void {
                    $q->whereRaw('LOWER(verified_contact_email) = ?', [$sender])
                        ->orWhereRaw('LOWER(sender_email) = ?', [$sender]);
                })
                ->first();
            if ($byId) {
                if ($byId->missing_request_status !== 'replied') {
                    $byId->update(['missing_request_status' => 'replied']);
                }

                return $byId;
            }
        }

        $candidates = RadioMaterialItem::query()
            ->where('missing_request_status', 'sent')
            ->where(function ($q) use ($sender): void {
                $q->whereRaw('LOWER(verified_contact_email) = ?', [$sender])
                    ->orWhereRaw('LOWER(sender_email) = ?', [$sender]);
            })
            ->latest('missing_request_sent_at')
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        $subjLower = mb_strtolower($subject);
        $matched = $candidates->filter(function (RadioMaterialItem $cand) use ($subjLower): bool {
            $artist = mb_strtolower(trim((string) $cand->artist_name));
            $release = mb_strtolower(trim((string) $cand->release_title));
            $artistOk = $artist !== '' && mb_strlen($artist) >= 3 && str_contains($subjLower, $artist);
            $releaseOk = $release !== '' && mb_strlen($release) >= 3 && str_contains($subjLower, $release);

            return $artistOk || $releaseOk;
        })->values();

        if ($matched->count() !== 1) {
            return null;
        }

        $winner = $matched->first();
        $winner->update(['missing_request_status' => 'replied']);

        return $winner;
    }

    /**
     * @return array<string, mixed>
     */
    public function processIncomingReplyForMissingRequest(array $payload): array
    {
        $sender = (string) ($payload['sender_email'] ?? '');
        $subject = (string) ($payload['subject'] ?? '');
        $inReplyTo = $payload['in_reply_to'] ?? null;
        $references = $payload['references'] ?? null;

        $item = $this->linkReplyToMissingRequest($sender, $subject, $inReplyTo, $references);
        if (! $item) {
            return ['matched' => false, 'status' => 'unmatched_or_ambiguous', 'published' => false, 'notice_sent' => false];
        }

        $item = $item->fresh() ?? $item;
        $post = $item->post_id ? Post::with('sanitizedMeta')->find($item->post_id) : null;
        $attachments = (array) ($payload['attachments'] ?? []);

        $invService = app(HistoricalMusicInventoryService::class);
        $mp3Updated = false;
        $coverUpdated = false;
        $validationNotes = [];

        $privateDisk = config('filesystems.disks.r2_private.bucket') ? 'r2_private' : 'local';

        foreach ($attachments as $att) {
            $name = is_array($att) ? (string) ($att['name'] ?? '') : '';
            $mime = strtolower(is_array($att) ? (string) ($att['mime'] ?? '') : '');
            $bytes = is_array($att) ? (string) ($att['content'] ?? '') : '';
            if ($bytes === '') {
                continue;
            }

            if (str_contains($mime, 'audio') || preg_match('/\.(mp3|wav|aac|flac|ogg|m4a)$/i', $name)) {
                $mp3Check = $invService->validateMp3Bytes($bytes, $name);
                if ($mp3Check['valid']) {
                    $relPath = 'prensa/materiales/replies/' . $item->id . '-' . substr(sha1($bytes), 0, 12) . '.mp3';
                    Storage::disk($privateDisk)->put($relPath, $bytes);
                    $item->material_status = RadioMaterialItem::STATUS_MP3_AVAILABLE;
                    $item->file_format = 'mp3';
                    $item->file_duration_seconds = $mp3Check['duration_seconds'];
                    $item->file_size_bytes = strlen($bytes);
                    $item->file_storage_disk = $privateDisk;
                    $item->file_storage_path = $relPath;
                    $item->selected_for_radio = false;
                    $mp3Updated = true;
                } else {
                    $validationNotes[] = "Audio rechazado ({$name}): {$mp3Check['reason']}";
                }
                continue;
            }

            if (str_contains($mime, 'image') || preg_match('/\.(jpe?g|png|webp|gif)$/i', $name)) {
                $info = @getimagesizefromstring($bytes);
                if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || ($info[0] ?? 0) < 200 || ($info[1] ?? 0) < 200) {
                    $validationNotes[] = "Imagen rechazada ({$name}): formato o dimensiones invÃ¡lidas.";
                    continue;
                }

                $extFinal = match ($info[2]) {
                    IMAGETYPE_PNG  => 'png',
                    IMAGETYPE_WEBP => 'webp',
                    default        => 'jpg',
                };
                $privImgPath = 'prensa/materiales/replies/' . $item->id . '-cover-' . substr(sha1($bytes), 0, 12) . '.' . $extFinal;
                Storage::disk($privateDisk)->put($privImgPath, $bytes);
                $item->attached_images_count = (int) $item->attached_images_count + 1;

                if ($post) {
                    $meta = $post->sanitizedMeta;
                    $isProtected = $post->is_published || $post->trashed() || $post->status === 'rejected'
                        || (bool) ($meta?->manually_edited_at) || (bool) ($meta?->is_embargo_active);
                    if (! $isProtected && trim((string) ($post->featured_image ?? '')) === '') {
                        $targetDisk = config('filesystems.disks.r2.bucket') ? 'r2' : 'public';
                        $publicRel = 'catalog/posts/recovered-' . $post->id . '-' . substr(sha1($bytes), 0, 12) . '.' . $extFinal;
                        $written = Storage::disk($targetDisk)->put($publicRel, $bytes, ['visibility' => 'public']);
                        if ($written && Storage::disk($targetDisk)->exists($publicRel)) {
                            $publicUrl = $targetDisk === 'r2'
                                ? rtrim((string) config('filesystems.disks.r2.url', ''), '/') . '/' . ltrim($publicRel, '/')
                                : '/storage/' . ltrim($publicRel, '/');
                            $post->featured_image = $publicUrl;
                            $post->image_source = 'press_material';
                            $post->image_fetch_error = null;
                            $post->save();
                            if ($meta) {
                                $cleanedIncident = app(EditorialRecoveryService::class)->stripImagePendingBlocker((string) ($meta->incident_reason ?? ''));
                                $meta->incident_reason = $cleanedIncident !== '' ? $cleanedIncident : null;
                                $meta->image_recovery_status = EditorialRecoveryService::STATUS_RECOVERED;
                                $meta->image_recovery_last_error = null;
                                $meta->save();
                            }
                            $coverUpdated = true;
                        }
                    }
                } else {
                    $coverUpdated = true;
                }
            }
        }

        if ($validationNotes !== []) {
            $item->notes = trim(($item->notes ? $item->notes . "\n" : '') . '[REPLY_VALIDATION ' . now()->format('Y-m-d H:i') . '] ' . implode(' | ', $validationNotes));
        }
        $item->save();

        $publishedNow = false;
        $noticeSent = false;
        $evalOutcome = 'no_post';

        if ($post) {
            $post = $post->fresh(['sanitizedMeta']);
            $meta = $post->sanitizedMeta;
            $isManuallyProtected = (bool) ($meta?->manually_edited_at) || $post->trashed() || $post->status === 'rejected' || (bool) ($meta?->is_embargo_active);

            if ($post->is_published) {
                $evalOutcome = 'already_published';
            } elseif ($isManuallyProtected) {
                $evalOutcome = 'protected_or_manual';
                $item->notes = trim(($item->notes ? $item->notes . "\n" : '') . '[REPLY_SKIP_PUBLISH ' . now()->format('Y-m-d H:i') . '] Borrador protegido/manual/embargado.');
                $item->save();
            } else {
                $evalRes = app(EditorialRecoveryService::class)->reevaluatePost($post, isManualAction: false, attemptAutoPublish: true);
                $evalOutcome = (string) ($evalRes['outcome'] ?? 'evaluated');
                $publishedNow = ! empty($evalRes['published']);

                if ($publishedNow) {
                    $noticeRes = $this->sendSinglePublicationNoticeForItem($item->fresh(), $post->fresh());
                    $noticeSent = ! empty($noticeRes['sent']);
                } elseif (! empty($evalRes['remaining_blockers'])) {
                    $item->notes = trim(($item->notes ? $item->notes . "\n" : '') . '[PENDING_AFTER_REPLY ' . now()->format('Y-m-d H:i') . '] ' . implode('; ', (array) $evalRes['remaining_blockers']));
                    $item->save();
                }
            }
        }

        return [
            'matched'          => true,
            'item_id'          => $item->id,
            'mp3_updated'      => $mp3Updated,
            'cover_updated'    => $coverUpdated,
            'validation_notes' => $validationNotes,
            'eval_outcome'     => $evalOutcome,
            'published'        => $publishedNow,
            'notice_sent'      => $noticeSent,
        ];
    }

    protected function sendSinglePublicationNoticeForItem(RadioMaterialItem $item, Post $post): array
    {
        if (! $post->is_published) {
            return ['sent' => false, 'reason' => 'not_published'];
        }
        $marker = "[PUB_NOTICE_SENT post=#{$post->id}]";
        if (str_contains((string) $item->notes, $marker)) {
            return ['sent' => false, 'reason' => 'already_notified'];
        }

        $recipient = $item->verified_contact_email;
        if (! $recipient || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'reason' => 'no_recipient'];
        }

        $lock = Cache::lock('radio:pub_notice:' . $post->id, 60);
        if (! $lock->get()) {
            return ['sent' => false, 'reason' => 'locked'];
        }

        try {
            $fresh = $item->fresh();
            if ($fresh && str_contains((string) $fresh->notes, $marker)) {
                return ['sent' => false, 'reason' => 'already_notified'];
            }

            $publicUrl = url('/noticia/' . $post->slug);
            $artist = $item->artist_name ?: $post->title;
            $subject = "PublicaciÃ³n confirmada en Seven Rock Radio | {$artist}";
            $body = "Hola:\n\nSu nota sobre Â«{$post->title}Â» ya se encuentra publicada en Seven Rock Radio:\n{$publicUrl}\n\nGracias por compartir su mÃºsica.\n\nAtentamente,\nSeven Rock Radio";

            $sent = $this->sendViaPressMailer($recipient, $subject, $body);
            if (! $sent['ok']) {
                return ['sent' => false, 'reason' => $sent['message']];
            }

            $item->update([
                'notes' => trim(($fresh?->notes ? $fresh->notes . "\n" : '') . $marker . ' ' . now()->format('Y-m-d H:i') . " to={$recipient}"),
            ]);

            return ['sent' => true, 'recipient' => $recipient];
        } finally {
            $lock->release();
        }
    }

    protected function sendViaPressMailer(string $recipient, string $subject, string $text): array
    {
        $account = MarketingMailAccount::query()->where('email', self::PRESS_SENDER)->where('is_active', true)->first();
        if (! $account || empty($account->smtp_password)) {
            return ['ok' => false, 'uncertain' => false, 'message' => 'Cuenta SMTP press.sevenrockradio@gmail.com no disponible.'];
        }

        config([
            'mail.mailers.press_notices' => [
                'transport' => 'smtp',
                'scheme'    => 'smtps',
                'host'      => $account->smtp_host ?: 'smtp.gmail.com',
                'port'      => (int) ($account->smtp_port ?: 465),
                'username'  => $account->email,
                'password'  => $account->smtp_password,
                'timeout'   => 15,
            ],
        ]);

        try {
            $notice = (new PressSubmissionNotice($subject, $text))
                ->from($account->email, 'Seven Rock Radio')
                ->replyTo($account->email, 'Seven Rock Radio');
            $sentMsg = Mail::mailer('press_notices')->to($recipient)->send($notice);
            $messageId = null;
            if (is_object($sentMsg)) {
                if (method_exists($sentMsg, 'getSymfonySentMessage') && $sentMsg->getSymfonySentMessage()) {
                    $messageId = (string) $sentMsg->getSymfonySentMessage()->getMessageId();
                } elseif (method_exists($sentMsg, 'getMessageId')) {
                    $messageId = (string) $sentMsg->getMessageId();
                }
            }

            return ['ok' => true, 'uncertain' => false, 'message' => 'Enviado correctamente.', 'message_id' => $messageId ?: null];
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $uncertain = (bool) preg_match('/timed?\s*out|connection\s+(?:closed|lost|reset)|broken\s+pipe|eof|\b421\b|\b450\b|\b451\b|\b452\b/i', $msg);

            return ['ok' => false, 'uncertain' => $uncertain, 'message' => $msg];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function processAutomaticMissingMaterialRequests(int $limit = 10, bool $dryRun = false, ?string $testRecipient = null, ?Carbon $since = null): array
    {
        if (! $dryRun && ! config('services.radio_outreach.enabled', false)) {
            return ['disabled' => true, 'checked' => 0, 'sent' => 0, 'recovered_before_send' => 0, 'skipped' => 0, 'candidates' => []];
        }

        $batchLock = Cache::lock('radio:missing-requests-batch', 300);
        if (! $batchLock->get()) {
            return ['locked' => true, 'checked' => 0, 'sent' => 0, 'recovered_before_send' => 0, 'skipped' => 0, 'candidates' => []];
        }

        try {
            $tz = config('app.timezone', 'America/Caracas');
            $todayStartApp = now($tz)->startOfDay()->setTimezone(config('app.timezone', 'UTC'));
            $dailyLimit = max(1, (int) config('services.radio_outreach.daily_limit', 2));

            $sentToday = $this->countSharedSentToday($todayStartApp);

            $remainingDaily = max(0, $dailyLimit - $sentToday);
            $effectiveLimit = $dryRun ? $limit : min($limit, $remainingDaily);

            if (! $dryRun && $effectiveLimit <= 0) {
                return [
                    'deferred_daily_limit'  => true,
                    'daily_limit'           => $dailyLimit,
                    'sent_today'            => $sentToday,
                    'checked'               => 0,
                    'sent'                  => 0,
                    'recovered_before_send' => 0,
                    'skipped'               => 0,
                    'candidates'            => [],
                ];
            }

            $outreachContacted = RadioMaterialItem::query()
                ->whereIn('missing_request_status', ['sent', 'uncertain'])
                ->where('missing_request_sent_at', '>=', $todayStartApp)
                ->pluck('verified_contact_email')
                ->filter()
                ->map(fn ($e) => strtolower(trim((string) $e)))
                ->unique()
                ->all();

            $releaseContacted = Schema::hasTable('release_data_requests')
                ? ReleaseDataRequest::query()
                    ->whereIn('status', [
                        ReleaseDataRequest::STATUS_SENDING,
                        ReleaseDataRequest::STATUS_SENT,
                        'uncertain',
                        ReleaseDataRequest::STATUS_SUBMITTED,
                        ReleaseDataRequest::STATUS_REPLIED,
                    ])
                    ->where('sent_at', '>=', $todayStartApp)
                    ->pluck('recipient_email')
                    ->filter()
                    ->map(fn ($e) => strtolower(trim((string) $e)))
                    ->unique()
                    ->all()
                : [];

            $contactedToday = array_values(array_unique(array_merge($outreachContacted, $releaseContacted)));

            $cutoff = $since ?? $this->resolveOutreachCutoff();

            $items = RadioMaterialItem::query()
                ->where('missing_request_status', 'none')
                ->where('folder_scope', RadioMaterialItem::SCOPE_INBOX_ARCHIVE)
                ->where('is_technical_sender', false)
                ->whereNotNull('verified_contact_email')
                ->whereNotNull('received_at')
                ->where('received_at', '>=', $cutoff)
                ->orderByDesc('received_at')
                ->limit(max(50, $limit * 10))
                ->get();

            $checked = 0;
            $sent = 0;
            $recoveredBeforeSend = 0;
            $skipped = 0;
            $candidates = [];

            foreach ($items as $item) {
                if ($sent >= $effectiveLimit) {
                    break;
                }
                $checked++;

                $contactLower = strtolower(trim((string) $item->verified_contact_email));
                if (! $dryRun && in_array($contactLower, $contactedToday, true)) {
                    $skipped++;
                    continue;
                }

                $res = $this->sendMissingMaterialRequest(
                    $item->fresh() ?? $item,
                    dryRun: $dryRun,
                    testRecipient: $testRecipient,
                    enforceCutoff: true,
                    since: $cutoff
                );
                if (! empty($res['recovered_before_send'])) {
                    $recoveredBeforeSend++;
                }

                if ($res['ok'] && in_array($res['status'], ['sent', 'dry_run'], true)) {
                    $sent++;
                    $contactedToday[] = $contactLower;
                    $candidates[] = [
                        'id'            => $item->id,
                        'artist_name'   => $item->artist_name,
                        'release_title' => $item->release_title,
                        'recipient'     => $testRecipient ?: $item->verified_contact_email,
                        'missing_type'  => $res['missing_type'] ?? null,
                        'status'        => $res['status'],
                        'message_id'    => $res['message_id'] ?? null,
                    ];
                } else {
                    $skipped++;
                }
            }

            return [
                'cutoff'                => $cutoff->toIso8601String(),
                'daily_limit'           => $dailyLimit,
                'sent_today'            => $sentToday,
                'checked'               => $checked,
                'sent'                  => $sent,
                'recovered_before_send' => $recoveredBeforeSend,
                'skipped'               => $skipped,
                'candidates'            => $candidates,
            ];
        } finally {
            $batchLock->release();
        }
    }

    protected function resolveOutreachCutoff(): Carbon
    {
        try {
            $raw = ThemeSetting::current()->external_news_intake_started_at ?? null;
            if ($raw) {
                return Carbon::parse((string) $raw);
            }
        } catch (\Throwable) {}

        return now()->subDay();
    }

    /**
     * @return array{eligible: bool, reason: string}
     */
    public function evaluateMusicalEligibility(RadioMaterialItem $item, ?Post $post, ?ExternalNewsIngestion $ingestion): array
    {
        $contact = strtolower(trim((string) $item->verified_contact_email));
        $sender = strtolower(trim((string) $item->sender_email));
        if ($contact === '' || ! filter_var($contact, FILTER_VALIDATE_EMAIL)) {
            return ['eligible' => false, 'reason' => 'Sin contacto verificado vÃ¡lido.'];
        }
        if (in_array($contact, ['sevenrockradio@gmail.com', 'press.sevenrockradio@gmail.com', 'prog.sevenrockradio@gmail.com', 'dark.vader.agent@gmail.com'], true)
            || str_ends_with($contact, '@sevenrockradio.com')) {
            return ['eligible' => false, 'reason' => 'DirecciÃ³n interna de la emisora excluida.'];
        }

        foreach ((array) ($item->source_references ?? []) as $ref) {
            if (! empty($ref['incomplete_header_only'])) {
                return ['eligible' => false, 'reason' => 'Inventario incompleto solo por cabeceras (pendiente de anÃ¡lisis del mensaje).'];
            }
        }

        if ($item->folder_scope === RadioMaterialItem::SCOPE_SPAM_TRASH || $item->is_technical_sender) {
            return ['eligible' => false, 'reason' => 'Origen Spam/Papelera o remitente tÃ©cnico excluido.'];
        }

        if ((string) $item->broadcast_permission === 'restricted') {
            return ['eligible' => false, 'reason' => 'RestricciÃ³n de emisiÃ³n o derechos vigente.'];
        }

        $platformDomains = ['tiktok.com', 'youtube.com', 'facebookmail.com', 'facebook.com', 'instagram.com', 'twitter.com', 'x.com', 'spotify.com', 'apple.com'];
        foreach ([$contact, $sender] as $addr) {
            if ($addr === '') { continue; }
            $dom = Str::after($addr, '@');
            foreach ($platformDomains as $pDom) {
                if ($dom === $pDom || str_ends_with($dom, '.' . $pDom)) {
                    return ['eligible' => false, 'reason' => "Aviso o soporte de plataforma externa ({$dom}) excluido."];
                }
            }
        }
        if ($sender !== '' && preg_match('/^(?:newsletter|no-?reply|notify|updates|info|support)@/i', $sender)
            && preg_match('/(?:support|help|noreply)@/i', $contact)) {
            return ['eligible' => false, 'reason' => 'Remitente de boletÃ­n/plataforma con contacto de soporte excluido.'];
        }

        $subjectTrim = trim((string) $item->subject);
        if (preg_match('/^(?:re|fwd?|rv)\s*:/i', $subjectTrim) || strtolower(trim((string) $item->artist_name)) === 're') {
            return ['eligible' => false, 'reason' => 'Respuesta o reenvÃ­o excluido de solicitud automÃ¡tica.'];
        }
        if (preg_match('/^(?:gracias|muchas\s+gracias|thank\s+you|thanks)\b/iu', $subjectTrim)) {
            return ['eligible' => false, 'reason' => 'Respuesta de agradecimiento excluida.'];
        }

        $haystack = strtolower(trim(implode(' ', [
            $subjectTrim,
            (string) $item->artist_name,
            $contact,
            $sender,
        ])));

        if (preg_match('/\b(welcome to|vivaldi|factura|invoice|receipt|recibo|pedido|order\s*#|shipping|envÃ­o\s+de\s+pedido|verification\s+code|cÃ³digo\s+de\s+verificaciÃ³n|security\s+alert|amazon|paypal|stripe|mercadolibre|aliexpress|ebay|bank|banco|propuesta\s+de\s+programa|web\s+para\s+tu\s+radio|streaming\s+incluido|discount\s+offer|offer\s+ends|promo\s+code|buy\s+now|shop\s+now|consulta\s+para|c[oÃ³]mo\s+enviar|formato\s+de\s+env[iÃ­]o|v[iÃ­]a\s+de\s+env[iÃ­]o|noticia\s+publicada\s+en\s+seven\s+rock\s+radio|lan[Ã§c]amentos\s+da\s+semana|weekly\s+digest|publicÃ³:|unsubscribe)\b/iu', $haystack)) {
            return ['eligible' => false, 'reason' => 'BoletÃ­n ajeno, aviso de plataforma, consulta o correo comercial excluido.'];
        }

        if ($ingestion) {
            $cls = strtolower(trim((string) ($ingestion->classification ?? '')));
            $res = strtolower(trim((string) ($ingestion->result_status ?? '')));

            $blockedClassifications = [
                'non_music', 'submission_inquiry', 'inquiry', 'spam_technical',
                'spam', 'incident', 'rectification', 'unknown', 'reply', 'thank_you',
            ];
            $blockedResults = [
                'rejected_non_music', 'rejected_inquiry', 'rejected_spam', 'rejected_spoofing',
                'rejected_untrusted', 'held_review', 'held_embargo', 'held', 'discarded',
                'failed', 'duplicate', 'skipped_historical', 'needs_review', 'rectification_incident',
            ];

            if (in_array($cls, $blockedClassifications, true) || in_array($res, $blockedResults, true)) {
                return ['eligible' => false, 'reason' => "Ingesta excluida ({$cls}/{$res})."];
            }

            if (! in_array($cls, ['article', 'brief'], true) || ! in_array($res, ['published_post', 'published', 'draft', 'deferred_limit', 'deferred_lock'], true)) {
                return ['eligible' => false, 'reason' => "Ingesta sin clasificaciÃ³n/estado musical elegible ({$cls}/{$res})."];
            }
        }

        if ($post) {
            if ($post->trashed() || $post->status === 'rejected' || $post->sanitizedMeta?->is_embargo_active || $post->sanitizedMeta?->rights_status === 'restricted') {
                return ['eligible' => false, 'reason' => 'PublicaciÃ³n rechazada, en papelera, restringida o con embargo.'];
            }
        }

        $hasLinks = ! empty($item->public_links) || ! empty($item->press_links);
        $hasMusicalSubject = (bool) preg_match('/\b(single|album|Ã¡lbum|ep|lp|track|canciÃ³n|estreno|lanzamiento|release|prensa|press|banda|band|rock|metal|propuesta\s+musical|proyecto\s+musical|presentaci[Ã³o]n|debut|videoclip|video|airplay)\b/iu', $subjectTrim);
        $hasValidPost = $post !== null && trim((string) $post->title) !== '';

        if ($hasLinks || $hasMusicalSubject || $hasValidPost) {
            $ctx = $ingestion ? " (ingesta #{$ingestion->id} {$ingestion->classification}/{$ingestion->result_status})" : '';
            return ['eligible' => true, 'reason' => 'EnvÃ­o musical o presentaciÃ³n de banda elegible' . $ctx . '.'];
        }

        return ['eligible' => false, 'reason' => 'Sin evidencia musical positiva ni contacto apropiado de banda o prensa.'];
    }
}

