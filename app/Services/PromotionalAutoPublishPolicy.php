<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\EmailSenderSource;
use App\Models\Post;
use App\Models\ThemeSetting;
use Illuminate\Support\Carbon;

/**
 * Política de evaluación para la publicación automática de noticias promocionales
 * procedentes de correos externos de fuentes autorizadas.
 *
 * Reutiliza las comprobaciones editoriales y técnicas existentes (fuente autorizada,
 * consistencia de hechos, embargo, seguridad de contenido/enlaces y procedencia/permiso
 * de imagen de portada). Retiene únicamente ante bloqueos concretos indicando motivo
 * y acción necesaria.
 */
class PromotionalAutoPublishPolicy
{
    public function __construct(
        protected EmailSafetyValidator $safetyValidator,
        protected EmailSenderSourceResolver $sourceResolver
    ) {}

    /**
     * Evalúa si una noticia promocional recién generada puede publicarse automáticamente
     * o debe quedar retenida en borrador con motivo y acción necesaria.
     *
     * @param array{
     *     sender_email: string,
     *     source?: ?EmailSenderSource,
     *     is_spoofing?: bool,
     *     is_embargo_active?: bool,
     *     embargo_until?: mixed,
     *     is_rectification?: bool,
     *     consistency?: array<string, mixed>,
     *     editorial_warning?: ?string,
     *     settings?: ?ThemeSetting,
     * } $context
     * @return array{
     *     can_auto_publish: bool,
     *     security_status: string,
     *     block_reason: ?string,
     *     required_action: ?string,
     *     violations: array<int, string>,
     *     advisories: array<int, string>,
     *     source_name: ?string,
     * }
     */
    public function evaluate(Post $post, array $context = []): array
    {
        $settings = $context['settings'] ?? ThemeSetting::current();
        $senderEmail = strtolower(trim((string) ($context['sender_email'] ?? $post->author_email ?? '')));
        $advisories = [];

        // 1. Interruptor global de publicación automática
        if (! (bool) ($settings->email_auto_publish ?? false)) {
            return $this->hold(
                'needs_review',
                'La publicación automática por correo está desactivada en la configuración del sitio.',
                'Revisar la pieza en la bandeja editorial y aprobarla manualmente o activar email_auto_publish.',
                null
            );
        }

        // 2. Autenticación / suplantación del remitente
        if (! empty($context['is_spoofing'])) {
            return $this->hold(
                'held_security',
                "Posible suplantación detectada en el remitente ({$senderEmail}).",
                'Verificar cabeceras SPF/DKIM/DMARC y confirmar la autenticidad del envío antes de publicar.',
                null
            );
        }

        // 3. Remitente perteneciente a una fuente autorizada con auto_publish_allowed
        $source = $context['source'] ?? null;
        if (! $source instanceof EmailSenderSource) {
            $resolved = $this->sourceResolver->resolve($senderEmail);
            $source = $resolved['source'] ?? null;
        }

        $sourceName = $source?->name;
        $allowFirstTimeBand = ! empty($context['allow_first_time_band']);

        if ($source instanceof EmailSenderSource && ! $source->isAuthorized()) {
            return $this->hold(
                $source->isBlocked() ? 'held_security' : 'needs_review',
                "La fuente «{$source->name}» ({$senderEmail}) se encuentra en estado «{$source->status}» y no puede autopublicarse.",
                'Revisar la ficha de la fuente en Fuentes de Correo y aprobar manualmente si procede.',
                $sourceName
            );
        }

        if (! $source instanceof EmailSenderSource) {
            if (! $allowFirstTimeBand) {
                return $this->hold(
                    'needs_review',
                    "El remitente ({$senderEmail}) no pertenece a una fuente promocional autorizada.",
                    'Revisar el contenido en la bandeja editorial y, si corresponde, autorizar la fuente en Fuentes de Correo.',
                    null
                );
            }

            $sourceName = trim((string) ($context['band_source_name'] ?? 'Banda nueva verificada por mensaje'));
        } elseif (! $source->auto_publish_allowed) {
            return $this->hold(
                'needs_review',
                "La fuente autorizada «{$source->name}» no tiene habilitada la publicación automática.",
                'Aprobar la publicación manualmente o activar auto_publish_allowed en la ficha de la fuente.',
                $sourceName
            );
        }

        // 4. Rectificaciones / correcciones / avisos editoriales
        if (! empty($context['is_rectification'])) {
            return $this->hold(
                'needs_review',
                'El correo fue clasificado como rectificación o corrección de una noticia previa.',
                'Contrastarlo en la bandeja editorial con la publicación original antes de publicar.',
                $sourceName
            );
        }

        // 5. Embargo activo
        $isEmbargoActive = (bool) ($context['is_embargo_active'] ?? false);
        $embargoUntil = $context['embargo_until'] ?? null;
        if ($isEmbargoActive) {
            $embargoFuture = true;
            $embargoLabel = 'fecha sin confirmar';
            if ($embargoUntil !== null) {
                try {
                    $dt = $embargoUntil instanceof Carbon ? $embargoUntil : Carbon::parse((string) $embargoUntil);
                    $embargoFuture = $dt->isFuture();
                    $embargoLabel = $dt->format('d/m/Y H:i');
                } catch (\Throwable) {
                    $embargoFuture = true;
                }
            }

            if ($embargoFuture) {
                return $this->hold(
                    'held_embargo',
                    "Material bajo embargo editorial hasta {$embargoLabel}.",
                    "Esperar al fin del embargo o programar la publicación a partir de {$embargoLabel}.",
                    $sourceName
                );
            }
        }

        // 6. Integridad de contenido y comprobación de hechos / anti-alucinación
        $title = trim((string) $post->title);
        $plainContent = trim(strip_tags(is_array($post->content)
            ? implode(' ', array_map(static fn ($b): string => is_array($b) ? (string) ($b['value'] ?? '') : (string) $b, $post->content))
            : (string) $post->content));

        if ($title === '' || mb_strlen($plainContent) < 60) {
            return $this->hold(
                'needs_review',
                'El título o el cuerpo editorial generado es insuficiente para publicación automática.',
                'Completar o revisar el texto en el editor antes de publicar.',
                $sourceName
            );
        }

        $consistency = $context['consistency'] ?? null;
        if (is_array($consistency) && array_key_exists('is_consistent', $consistency) && ! $consistency['is_consistent']) {
            $warning = trim((string) ($consistency['editorial_warning'] ?? 'Discrepancia detectada entre el correo original y la redacción.'));

            return $this->hold(
                'needs_review',
                "Comprobación de hechos fallida: {$warning}",
                'Verificar los datos (fechas, nombres o afirmaciones) contra el correo original en la bandeja editorial.',
                $sourceName
            );
        }

        // 6.1 Separar advertencias bloqueantes reales (incidencias / fallo de redacción)
        // de recomendaciones informativas de estilo que NO deben impedir publicar una noticia válida.
        $editorialWarning = trim((string) ($context['editorial_warning'] ?? ''));
        if ($editorialWarning !== '') {
            $isBlockingWarning = str_contains($editorialWarning, '[INCIDENCIA EDITORIAL]')
                || stripos($editorialWarning, 'no estuvo disponible') !== false
                || stripos($editorialWarning, 'alucinación') !== false
                || stripos($editorialWarning, 'inconsistencia') !== false;

            if ($isBlockingWarning) {
                return $this->hold(
                    'needs_review',
                    "Incidencia editorial bloqueante: {$editorialWarning}",
                    'Revisar la incidencia señalada en la bandeja editorial antes de publicar.',
                    $sourceName
                );
            }

            $advisories[] = $editorialWarning;
        }

        // 7. Validación estricta de imagen de portada (procedencia, permiso y disponibilidad en contexto automático)
        $coverValidation = $this->safetyValidator->validatePublishableCoverImage($post, ['context' => 'default']);
        if (! $coverValidation['is_safe']) {
            $violation = (string) ($coverValidation['violation'] ?? 'Imagen de portada no verificada o no autorizada.');

            return $this->hold(
                'needs_review',
                "Portada rechazada: {$violation}",
                'Asignar o aprobar una imagen de portada de origen autorizado en la bandeja editorial.',
                $sourceName,
                [$violation],
                $advisories
            );
        }

        // 8. Validación centralizada de seguridad de enlaces, texto y políticas (contexto automático)
        $safetyResult = $this->safetyValidator->validatePost($post, null, ['context' => 'default']);
        if (! $safetyResult['is_safe']) {
            $violations = array_values(array_filter(array_map('strval', $safetyResult['violations'] ?? [])));
            $reason = $violations !== []
                ? implode(' | ', $violations)
                : 'La publicación no superó la validación de seguridad editorial.';

            return $this->hold(
                'held_security',
                "Bloqueo de seguridad editorial: {$reason}",
                'Revisar enlaces, fuentes o advertencias de seguridad en la bandeja editorial y resolverlas explícitamente.',
                $sourceName,
                $violations,
                $advisories
            );
        }

        return [
            'can_auto_publish' => true,
            'security_status'  => 'passed',
            'block_reason'     => null,
            'required_action'  => null,
            'violations'       => [],
            'advisories'       => $advisories,
            'source_name'      => $sourceName,
        ];
    }

    /**
     * @param array<int, string> $violations
     * @param array<int, string> $advisories
     * @return array{
     *     can_auto_publish: bool,
     *     security_status: string,
     *     block_reason: string,
     *     required_action: string,
     *     violations: array<int, string>,
     *     advisories: array<int, string>,
     *     source_name: ?string,
     * }
     */
    private function hold(
        string $securityStatus,
        string $reason,
        string $action,
        ?string $sourceName,
        array $violations = [],
        array $advisories = []
    ): array {
        return [
            'can_auto_publish' => false,
            'security_status'  => $securityStatus,
            'block_reason'     => $reason,
            'required_action'  => $action,
            'violations'       => $violations !== [] ? $violations : [$reason],
            'advisories'       => $advisories,
            'source_name'      => $sourceName,
        ];
    }
}

