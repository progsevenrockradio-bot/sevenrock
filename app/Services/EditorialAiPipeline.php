<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AiCallAudit;
use App\Models\Post;
use App\Models\ThemeSetting;
use App\Support\AiPrompts;
use App\Support\EmbargoDetector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class EditorialAiPipeline
{
    protected EditorialCorrectionClassifier $correctionClassifier;
    protected EditorialCorrelator $correlator;
    protected EditorialIncidentManager $incidentManager;

    public function __construct(
        protected AiParserManager $aiManager,
        protected EmailContentSanitizer $sanitizer,
        protected LinkSecurityClassifier $linkClassifier,
        protected ReleaseScheduleManager $scheduleManager,
        protected FactConsistencyChecker $consistencyChecker,
        protected EmailSafetyValidator $safetyValidator,
        ?EditorialCorrectionClassifier $correctionClassifier = null,
        ?EditorialCorrelator $correlator = null,
        ?EditorialIncidentManager $incidentManager = null
    ) {
        $this->correctionClassifier = $correctionClassifier ?: app(EditorialCorrectionClassifier::class);
        $this->correlator = $correlator ?: app(EditorialCorrelator::class);
        $this->incidentManager = $incidentManager ?: app(EditorialIncidentManager::class);
    }

    /**
     * Procesa un correo entrante a través del pipeline editorial inteligente de dos etapas.
     *
     * @param array $emailData Contiene: 'subject', 'body', 'sender', 'message_id', 'account'
     * @return array Resultado del pipeline con estado, clasificación, borrador estructurado y telemetría
     */
    public function process(array $emailData): array
    {
        $subject = (string) ($emailData['subject'] ?? '');
        $rawBody = (string) ($emailData['body'] ?? '');
        $sender = (string) ($emailData['sender'] ?? '');
        $messageId = (string) ($emailData['message_id'] ?? Str::uuid()->toString());

        // ── 1. PRE-PROCESAMIENTO Y SANEAMIENTO DE SEGURIDAD (FASE 3) ──────────────
        try {
            $sanitizedResult = $this->sanitizer->sanitize($rawBody);
        } catch (\Throwable $e) {
            Log::error("EditorialAiPipeline: Excepción capturada durante el saneamiento de contenido.", [
                'message_id' => $messageId,
                'error_code' => $e->getCode(),
            ]);
            return $this->buildFallbackResult(
                $subject,
                '', // NO reutilizar cuerpo original
                $sender,
                $messageId,
                hash('sha256', $messageId),
                'Excepción crítica en el saneamiento de seguridad. Contenido retenido.',
                'sanitizer_contract_failure'
            );
        }

        if (!isset($sanitizedResult['clean_html']) || !isset($sanitizedResult['clean_text'])) {
            Log::error("EditorialAiPipeline: El saneador de contenido devolvió una respuesta no conforme con el contrato.", [
                'message_id' => $messageId,
                'keys'       => array_keys($sanitizedResult),
            ]);
            return $this->buildFallbackResult(
                $subject,
                '', // NO reutilizar cuerpo original
                $sender,
                $messageId,
                hash('sha256', $messageId),
                'Fallo en el saneamiento de seguridad: respuesta no conforme. Contenido retenido.',
                'sanitizer_contract_failure'
            );
        }

        $cleanBody = $sanitizedResult['clean_html'];
        $cleanText = $sanitizedResult['clean_text'];

        // Limpiar tokens y credenciales sensibles para no enviarlos a la IA
        $cleanTextForAi = preg_replace('/\[PROTECTED_CREDENTIAL\]/i', '[DATO CONFIDENCIAL PROTEGIDO]', $cleanText);

        // Hashing para auditoría y deduplicación
        $normalizedSubject = mb_strtolower(trim(preg_replace('/\s+/', ' ', $subject)));
        $normalizedText = mb_strtolower(trim(preg_replace('/\s+/', ' ', $cleanText)));
        $contentHash = hash('sha256', $normalizedSubject . '|' . $normalizedText);

        // ── 2. CLASIFICACIÓN DE CORRECCIONES, RETIRADAS Y EMBARGOS (FASE 5) ────────
        $correctionClass = $this->correctionClassifier->classify($subject, $cleanText);
        $isRectification = $correctionClass['is_correction'] || $this->scheduleManager->isRectification($subject, $cleanText);
        $embargoInfo = $this->scheduleManager->resolveSchedule($cleanText, now());
        $isEmbargoed = $embargoInfo['is_under_embargo'] || EmbargoDetector::isEmbargoed($cleanText) || EmbargoDetector::isEmbargoed($subject);

        $incidentResult = null;
        if ($isRectification) {
            $correlation = $this->correlator->correlate(array_merge($emailData, [
                'body' => $cleanText,
            ]));
            $incidentResult = $this->incidentManager->handleIncident($correctionClass, $correlation, $emailData);
        }

        // ── 3. DEDUPLICACIÓN CON DETECCIÓN PREVIA DE RECTIFICACIONES ───────────────
        $isControlledReprocess = !empty($emailData['reprocess_post_id']) && Post::whereKey((int) $emailData['reprocess_post_id'])->exists();
        if (!$isRectification && !$isControlledReprocess) {
            $duplicateCheck = $this->checkDuplicates($contentHash, $normalizedSubject, $normalizedText);
            if ($duplicateCheck['is_duplicate']) {
                Log::info("EditorialAiPipeline: Correo duplicado detectado. Omitiendo llamadas de IA redundantes.", [
                    'message_id' => $messageId,
                    'hash'       => $contentHash,
                    'reason'     => $duplicateCheck['reason'],
                ]);

                // Registrar en auditoría como reutilizado de caché (0 tokens, 0 coste)
                $this->recordCacheAudit($messageId, $contentHash, 'classification_extraction');

                return [
                    'status'        => 'duplicate',
                    'action'        => 'discard_duplicate',
                    'reason'        => $duplicateCheck['reason'],
                    'matched_post_id' => $duplicateCheck['matched_post_id'],
                    'content_hash'  => $contentHash,
                ];
            }
        }


        // ── 4. VERIFICAR LÍMITES DE CONSUMO DE IA ─────────────────────────────────
        $usageTracker = app(AiUsageTracker::class);
        $settings = ThemeSetting::current();
        $maxCalls = (int) ($settings->ai_daily_max_calls ?? 50);

        if ($maxCalls > 0 && $usageTracker->getCallsToday() >= $maxCalls) {
            Log::warning("EditorialAiPipeline: Límite diario de IA alcanzado ({$maxCalls}). Generando borrador seguro.");
            $fallback = $this->buildFallbackResult($subject, $cleanBody, $sender, $messageId, $contentHash, "LÃ­mite diario de IA alcanzado ({$maxCalls})", 'limit_reached');
            $fallback['stage1_data'] = $emailData['cached_stage1'] ?? null;
            return $fallback;
        }

        // ── 5. ETAPA 1: CLASIFICACIÓN Y EXTRACCIÓN ESTRUCTURADA ────────────────────
        $cachedStage1 = $emailData['cached_stage1'] ?? null;
        if (is_array($cachedStage1) && isset($cachedStage1['content_type'])) {
            $stage1Result = $cachedStage1;
        } else {
            $stage1Prompt = AiPrompts::getClassificationExtractionPrompt($subject, $cleanTextForAi);
            $stage1Schema = AiPrompts::getClassificationExtractionSchema();

            $stage1Result = $this->aiManager->generateStructured(
                $stage1Prompt,
                $stage1Schema,
                'classification_extraction',
                $messageId,
                $contentHash
            );
        }

        if (!$stage1Result || !isset($stage1Result['content_type'])) {
            $err = $this->aiManager->lastError ?? 'Fallo en Etapa 1 de IA';
            Log::warning("EditorialAiPipeline: Fallo en Etapa 1. Aplicando fallback seguro.", ['error' => $err]);
            return $this->buildFallbackResult($subject, $cleanBody, $sender, $messageId, $contentHash, $err, 'ai_failure');
        }

        $contentType = $stage1Result['content_type'];
        $importance = (int) ($stage1Result['editorial_importance'] ?? 1);
        $facts = $stage1Result['facts'] ?? [];

        // 5.1 Descarte inmediato para mensajes administrativos o comerciales ajenos
        if ($contentType === 'administrative_commercial') {
            Log::info("EditorialAiPipeline: Mensaje clasificado como administrativo/comercial. Descartado sin llamada de redacción.", [
                'message_id' => $messageId,
                'subject'    => $subject,
            ]);
            return [
                'status'        => 'discarded',
                'action'        => 'discard',
                'content_type'  => $contentType,
                'reason'        => 'Mensaje administrativo, factura o comercial ajeno a la radio',
                'stage1_data'   => $stage1Result,
                'content_hash'  => $contentHash,
            ];
        }

        // 5.2 Desvío para entregas de programas de radio y podcasts
        if ($contentType === 'radio_program_podcast') {
            Log::info("EditorialAiPipeline: Mensaje clasificado como programa de radio / podcast. Desviado fuera de noticias.", [
                'message_id' => $messageId,
                'subject'    => $subject,
            ]);
            return [
                'status'        => 'radio_program',
                'action'        => 'route_to_audio_catalog',
                'content_type'  => $contentType,
                'stage1_data'   => $stage1Result,
                'content_hash'  => $contentHash,
            ];
        }

        // ── 6. ETAPA 2: REDACCIÓN EDITORIAL (VOZ DE LA CASA) ──────────────────────
        $stage2Prompt = AiPrompts::getEditorialWritingPrompt($subject, $stage1Result);
        $stage2Schema = AiPrompts::getEditorialWritingSchema();

        $stage2Result = $this->aiManager->generateStructured(
            $stage2Prompt,
            $stage2Schema,
            'editorial_writing',
            $messageId,
            $contentHash
        );

        if (!$stage2Result || empty(trim((string) ($stage2Result['content'] ?? '')))) {
            $err2 = $this->aiManager->lastError ?? 'Fallo en Etapa 2 de redacciÃ³n editorial';
            Log::warning("EditorialAiPipeline: FallÃ³ la Etapa 2 de redacciÃ³n. Conservando original en circuito privado para reintento.", [
                'message_id' => $messageId,
                'error'      => $err2,
            ]);
            $fallback = $this->buildFallbackResult($subject, $cleanBody, $sender, $messageId, $contentHash, $err2, 'ai_failure');
            $fallback['stage1_data'] = $stage1Result;
            return $fallback;
        }

        // ── 7. VERIFICACIÓN DE CONSISTENCIA Y ANTI-ALUCINACIÓN ─────────────────────
        $consistencyCheck = $this->consistencyChecker->check($stage1Result, $stage2Result);
        if (!$consistencyCheck['is_consistent']) {
            $stage2Result['editorial_warning'] = $consistencyCheck['editorial_warning'];
            Log::warning("EditorialAiPipeline: Inconsistencia o posible alucinación detectada.", [
                'discrepancies' => $consistencyCheck['discrepancies'],
            ]);
        }

        // ── 7.5 LIMPIEZA Y AUDITORÍA DE GUÍA EDITORIAL SEVEN ROCK RADIO ─────────
        $styledDraft = \App\Support\EditorialStyleGuide::sanitizeAndAuditDraft($stage2Result, $facts);
        if ($styledDraft['title'] !== '') {
            $stage2Result['title'] = $styledDraft['title'];
        }
        if ($styledDraft['excerpt'] !== '') {
            $stage2Result['excerpt'] = $styledDraft['excerpt'];
        }
        if ($styledDraft['content'] !== '') {
            $stage2Result['content'] = $styledDraft['content'];
        }

        // ── 8. VALIDACIÓN FINAL DE SEGURIDAD (FASE 3) EN ESPAÑOL E INGLÉS ────────
        $finalDraftContent = $stage2Result['content'];
        $safetyReport = $this->safetyValidator->validateEditorialSafety([
            'title'   => $stage2Result['title'] ?? $subject,
            'excerpt' => $stage2Result['excerpt'] ?? '',
            'content' => $finalDraftContent,
        ]);

        $titleEnRaw = trim((string) ($stage2Result['title_en'] ?? ''));
        $excerptEnRaw = trim((string) ($stage2Result['excerpt_en'] ?? ''));
        $contentEnRaw = trim((string) ($stage2Result['content_en'] ?? ''));
        if ($titleEnRaw !== '' || $contentEnRaw !== '') {
            $styledEn = \App\Support\EditorialStyleGuide::sanitizeAndAuditDraft([
                'title'   => $titleEnRaw,
                'excerpt' => $excerptEnRaw,
                'content' => $contentEnRaw,
            ], $facts);
            $stage2Result['title_en'] = $styledEn['title'] !== '' ? $styledEn['title'] : $titleEnRaw;
            $stage2Result['excerpt_en'] = $styledEn['excerpt'] !== '' ? $styledEn['excerpt'] : $excerptEnRaw;
            $stage2Result['content_en'] = $styledEn['content'] !== '' ? $styledEn['content'] : $contentEnRaw;

            $safetyEn = $this->safetyValidator->validateEditorialSafety([
                'title'   => $stage2Result['title_en'],
                'excerpt' => $stage2Result['excerpt_en'],
                'content' => $stage2Result['content_en'],
            ]);
            if (!empty($safetyEn['warnings'])) {
                $safetyReport['warnings'] = array_values(array_unique(array_merge($safetyReport['warnings'] ?? [], $safetyEn['warnings'])));
                $safetyReport['is_safe'] = ($safetyReport['is_safe'] ?? true) && ($safetyEn['is_safe'] ?? true);
            }
            if (!empty($styledEn['advisories'])) {
                $styledDraft['advisories'] = array_values(array_unique(array_merge($styledDraft['advisories'] ?? [], $styledEn['advisories'])));
            }
        }

        $editorialWarning = $stage2Result['editorial_warning'] ?? null;
        if (!empty($styledDraft['advisories'])) {
            $editorialWarning = ($editorialWarning ? $editorialWarning . ' // ' : '') . implode(' | ', $styledDraft['advisories']);
        }
        if (!empty($safetyReport['warnings'])) {
            $editorialWarning = ($editorialWarning ? $editorialWarning . ' // ' : '') . implode(' | ', $safetyReport['warnings']);
        }

        if ($incidentResult && !empty($incidentResult['notes'])) {
            $editorialWarning = ($editorialWarning ? $editorialWarning . ' // ' : '') . "[INCIDENCIA EDITORIAL]: " . $incidentResult['notes'];
        }

        // ── 9. PREPARACIÓN FINAL: BORRADOR ESTRICTAMENTE PROTEGIDO ────────────────
        return [
            'status'            => 'draft_ready',
            'action'            => 'create_draft',
            'content_type'      => $contentType,
            'importance'        => $importance,
            'is_rectification'  => $isRectification,
            'incident'          => $incidentResult,
            'is_under_embargo'  => $isEmbargoed,
            'embargo_until'     => $embargoInfo['embargo_until'] ?? null,
            'publish_permitted_at' => $embargoInfo['publish_permitted_at'] ?? now(),
            'musical_release_date' => $facts['musical_release_date'] ?? null,
            'content_hash'      => $contentHash,
            'draft'             => [
                'title'             => $stage2Result['title'] ?? $subject,
                'excerpt'           => $stage2Result['excerpt'] ?? Str::limit($cleanText, 160),
                'content'           => $finalDraftContent,
                'title_en'          => isset($stage2Result['title_en']) ? trim((string) $stage2Result['title_en']) : null,
                'excerpt_en'        => isset($stage2Result['excerpt_en']) ? trim((string) $stage2Result['excerpt_en']) : null,
                'content_en'        => isset($stage2Result['content_en']) ? trim((string) $stage2Result['content_en']) : null,
                'artist_name'       => $facts['artist_name'] ?? null,
                'release_title'     => $facts['release_title'] ?? null,
                'status'            => 'draft', // SIEMPRE BORRADOR EN FASE 4 Y 5
                'is_published'      => false,  // MODO B ESTRICTAMENTE DESACTIVADO
                'origin'            => 'email',
                'editorial_warning' => $editorialWarning,
                'safety_report'     => $safetyReport,
            ],
            'stage1_facts'      => $facts,
            'consistency'       => $consistencyCheck,
        ];

    }

    /**
     * Comprueba duplicados por hash exacto o similitud textual alta en publicaciones recientes.
     */
    protected function checkDuplicates(string $contentHash, string $normalizedSubject, string $normalizedText): array
    {
        // 1. Verificación por hash exacto SOLO cuando exista un Post real guardado (no basta AiCallAudit)
        if (\Illuminate\Support\Facades\Schema::hasTable('external_news_ingestions')) {
            $savedIngestion = \App\Models\ExternalNewsIngestion::query()
                ->where('normalized_content_hash', $contentHash)
                ->whereNotNull('post_id')
                ->whereHas('post')
                ->where('created_at', '>=', now()->subDays(30))
                ->first();

            if ($savedIngestion) {
                return [
                    'is_duplicate'    => true,
                    'reason'          => "Hash exacto de contenido ya guardado en Post #{$savedIngestion->post_id}",
                    'matched_post_id' => $savedIngestion->post_id,
                ];
            }
        }

        // 2. Verificación contra posts creados recientemente
        $recentPosts = Post::where('created_at', '>=', now()->subDays(30))
            ->select('id', 'title', 'source_subject')
            ->get();

        foreach ($recentPosts as $post) {
            $postSubject = mb_strtolower(trim((string) ($post->source_subject ?: $post->title)));
            if ($postSubject === $normalizedSubject && $normalizedSubject !== '') {
                return [
                    'is_duplicate'    => true,
                    'reason'          => "Asunto idéntico a publicación previa ID {$post->id}",
                    'matched_post_id' => $post->id,
                ];
            }

            // Similitud textual alta (> 85%) en el titular/asunto
            similar_text($postSubject, $normalizedSubject, $percent);
            if ($percent > 85.0) {
                return [
                    'is_duplicate'    => true,
                    'reason'          => "Similitud del " . round($percent, 1) . "% con publicación previa ID {$post->id}",
                    'matched_post_id' => $post->id,
                ];
            }
        }

        return [
            'is_duplicate'    => false,
            'reason'          => null,
            'matched_post_id' => null,
        ];
    }

    /**
     * Construye un resultado de fallback seguro sin HTML crudo.
     */
    protected function buildFallbackResult(
        string $subject,
        string $cleanBody,
        string $sender,
        string $messageId,
        string $contentHash,
        string $reason,
        string $failureType
    ): array {
        // En fallos de saneador, generar únicamente marcador neutro sin copiar datos potencialmente sensibles
        if ($failureType === 'sanitizer_contract_failure') {
            return [
                'status'            => 'fallback_draft',
                'action'            => 'create_draft',
                'content_type'      => 'insufficient_ambiguous',
                'importance'        => 1,
                'is_rectification'  => false,
                'is_under_embargo'  => true, // Retenido por seguridad
                'content_hash'      => $contentHash,
                'draft'             => [
                    'title'             => 'Comunicado retenido por fallo de saneamiento',
                    'excerpt'           => 'Contenido retenido de forma preventiva por fallo de saneamiento de seguridad.',
                    'content'           => '<p>[CONTENIDO RETENIDO POR SEGURIDAD EDITORIAL: Fallo en el saneamiento del comunicado. Requiere revisión técnica manual.]</p>',
                    'status'            => 'draft',
                    'is_published'      => false,
                    'origin'            => 'email',
                    'editorial_warning' => "[AVISO EDITORIAL - FALLBACK]: {$reason}. Requiere revisión manual antes de publicar.",
                ],
                'failure_reason'    => $reason,
                'failure_type'      => $failureType,
            ];
        }

        $cleanText = strip_tags($cleanBody);

        return [
            'status'            => 'fallback_draft',
            'action'            => 'create_draft',
            'content_type'      => 'insufficient_ambiguous',
            'importance'        => 1,
            'is_rectification'  => false,
            'is_under_embargo'  => false,
            'content_hash'      => $contentHash,
            'draft'             => [
                'title'             => $subject ?: 'Comunicado pendiente de revisión',
                'excerpt'           => Str::limit($cleanText, 160),
                'content'           => $cleanBody,
                'status'            => 'draft',
                'is_published'      => false,
                'origin'            => 'email',
                'editorial_warning' => "[AVISO EDITORIAL - FALLBACK]: {$reason}. Requiere revisión manual antes de publicar.",
            ],
            'failure_reason'    => $reason,
            'failure_type'      => $failureType,
        ];
    }

    /**
     * Registra un evento de auditoría para acierto de caché / duplicado omitido.
     */
    protected function recordCacheAudit(string $messageId, string $contentHash, string $stage): void
    {
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('ai_call_audits')) {
                AiCallAudit::create([
                    'message_id'        => $messageId,
                    'content_hash'      => $contentHash,
                    'provider'          => 'cache',
                    'model'             => 'duplicate_filter',
                    'stage'             => $stage,
                    'prompt_tokens'     => 0,
                    'completion_tokens' => 0,
                    'total_tokens'      => 0,
                    'usage_source'      => 'fallback',
                    'estimated_cost_eur'=> 0.000000,
                    'duration_ms'       => 0,
                    'status'            => 'cached',
                ]);
            }
        } catch (\Throwable $e) {
            Log::error("EditorialAiPipeline: Error al registrar auditoría de caché.", [
                'message_id' => $messageId,
                'stage'      => $stage,
                'code'       => $e->getCode(),
            ]);
        }
    }
}
