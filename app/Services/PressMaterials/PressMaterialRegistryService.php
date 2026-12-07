<?php

declare(strict_types=1);

namespace App\Services\PressMaterials;

use App\Models\PressMaterialLink;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class PressMaterialRegistryService
{
    public function __construct(
        protected PressMaterialLinkExtractor $extractor,
    ) {}

    /**
     * Registra e inventaría todos los enlaces extraídos para una entrega (NewRelease, Post o ExternalNewsIngestion),
     * deduplicándolos sin sobrescribir estados avanzados ni descargas previas.
     *
     * @param  array<int, array<string, mixed>>  $extractedLinks
     * @return array{registered: int, deduplicated: int, links: array<int, PressMaterialLink>}
     */
    public function registerForDelivery(
        Model $delivery,
        array $extractedLinks,
        ?string $mailbox = null,
        ?string $messageId = null,
        ?Carbon $receivedAt = null
    ): array {
        if (! Schema::hasTable('press_material_links') || $extractedLinks === []) {
            return ['registered' => 0, 'deduplicated' => 0, 'links' => []];
        }

        $normalizedMailbox = $mailbox !== null && trim($mailbox) !== '' ? strtolower(trim($mailbox)) : null;
        $now = $receivedAt ?? now();
        $registered = 0;
        $deduplicated = 0;
        $links = [];

        foreach ($extractedLinks as $item) {
            $urlHash = (string) ($item['url_hash'] ?? '');
            if ($urlHash === '') {
                continue;
            }

            /** @var PressMaterialLink|null $existing */
            $existing = PressMaterialLink::query()
                ->where('linkable_type', $delivery->getMorphClass())
                ->where('linkable_id', $delivery->getKey())
                ->where('url_hash', $urlHash)
                ->first();

            if ($existing !== null) {
                $mailboxes = is_array($existing->seen_mailboxes) ? $existing->seen_mailboxes : [];
                if ($normalizedMailbox !== null && ! in_array($normalizedMailbox, $mailboxes, true)) {
                    $mailboxes[] = $normalizedMailbox;
                }

                $existing->seen_mailboxes = array_values(array_unique(array_filter($mailboxes)));
                $existing->seen_count = max(1, (int) $existing->seen_count) + 1;
                $existing->last_seen_at = now();
                if ($existing->expires_at === null && ($item['expires_at'] ?? null) instanceof Carbon) {
                    $existing->expires_at = $item['expires_at'];
                }
                if ($existing->link_label === null && ! empty($item['label'])) {
                    $existing->link_label = (string) $item['label'];
                }
                $existing->save();

                $deduplicated++;
                $links[] = $existing;
                continue;
            }

            $expiresAt = ($item['expires_at'] ?? null) instanceof Carbon ? $item['expires_at'] : null;
            $isFolder = ($item['resource_kind'] ?? '') === PressMaterialLink::RESOURCE_FOLDER;
            $isAuto = (string) ($item['capability'] ?? '') === PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD;

            if ($expiresAt !== null && $expiresAt->isPast()) {
                $initialStatus = PressMaterialLink::STATUS_EXPIRED;
                $initialReason = 'El plazo declarado para este enlace en el correo ya ha expirado.';
            } elseif ($isFolder) {
                $initialStatus = PressMaterialLink::STATUS_PENDING;
                $initialReason = (string) ($item['note'] ?? 'Carpeta compartida detectada; pendiente de selección manual.');
            } elseif ($isAuto) {
                $initialStatus = PressMaterialLink::STATUS_PENDING;
                $initialReason = (string) ($item['note'] ?? 'Pendiente de descarga automática y comprobación.');
            } else {
                $initialStatus = PressMaterialLink::STATUS_INTEGRATION_PENDING;
                $initialReason = (string) ($item['note'] ?? 'Servicio pendiente de integración o autorización manual.');
            }

            $created = PressMaterialLink::query()->create([
                'linkable_type' => $delivery->getMorphClass(),
                'linkable_id' => $delivery->getKey(),
                'url_hash' => $urlHash,
                'encrypted_url' => (string) $item['url'],
                'redacted_url' => (string) $item['redacted_url'],
                'host' => (string) ($item['host'] ?? ''),
                'provider' => (string) $item['provider'],
                'provider_capability' => (string) $item['capability'],
                'resource_kind' => (string) ($item['resource_kind'] ?? PressMaterialLink::RESOURCE_FILE),
                'link_label' => $item['label'] ?? null,
                'has_sensitive_token' => (bool) ($item['has_sensitive_token'] ?? false),
                'status' => $initialStatus,
                'attempts' => 0,
                'max_attempts' => max(1, (int) config('services.press_materials.max_attempts', 4)),
                'expires_at' => $expiresAt,
                'last_result_reason' => $initialReason,
                'source_mailbox' => $normalizedMailbox,
                'source_message_id' => $messageId !== null && trim($messageId) !== '' ? mb_substr(trim($messageId), 0, 255) : null,
                'seen_mailboxes' => $normalizedMailbox !== null ? [$normalizedMailbox] : [],
                'seen_count' => 1,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'requires_manual_selection' => $isFolder,
                'metadata' => [
                    'provider_label' => $item['provider_label'] ?? $item['provider'],
                    'auto_download_supported' => (bool) ($item['auto_download_supported'] ?? false),
                ],
            ]);

            $registered++;
            $links[] = $created;
        }

        return [
            'registered' => $registered,
            'deduplicated' => $deduplicated,
            'links' => $links,
        ];
    }

    /**
     * Reasigna o fusiona los enlaces registrados de una ingesta intermedia hacia su Post definitivo.
     */
    public function reparentLinks(Model $fromDelivery, Model $toDelivery): int
    {
        if (! Schema::hasTable('press_material_links')) {
            return 0;
        }

        $moved = 0;
        $sourceLinks = PressMaterialLink::query()
            ->where('linkable_type', $fromDelivery->getMorphClass())
            ->where('linkable_id', $fromDelivery->getKey())
            ->get();

        foreach ($sourceLinks as $link) {
            $duplicateOnTarget = PressMaterialLink::query()
                ->where('linkable_type', $toDelivery->getMorphClass())
                ->where('linkable_id', $toDelivery->getKey())
                ->where('url_hash', $link->url_hash)
                ->first();

            if ($duplicateOnTarget !== null) {
                $mergedMailboxes = array_values(array_unique(array_merge(
                    is_array($duplicateOnTarget->seen_mailboxes) ? $duplicateOnTarget->seen_mailboxes : [],
                    is_array($link->seen_mailboxes) ? $link->seen_mailboxes : [],
                )));
                $duplicateOnTarget->seen_mailboxes = $mergedMailboxes;
                $duplicateOnTarget->seen_count = max(1, (int) $duplicateOnTarget->seen_count) + max(1, (int) $link->seen_count);
                $duplicateOnTarget->last_seen_at = now();
                $duplicateOnTarget->save();
                $link->delete();
                continue;
            }

            $link->linkable_type = $toDelivery->getMorphClass();
            $link->linkable_id = $toDelivery->getKey();
            $link->save();
            $moved++;
        }

        return $moved;
    }
}
