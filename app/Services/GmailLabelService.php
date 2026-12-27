<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ExternalNewsIngestion;
use App\Models\MarketingMailAccount;
use App\Models\Post;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Webklex\PHPIMAP\ClientManager;

/**
 * Etiquetado IMAP en Gmail bajo «Seven Rock Radio/Procesados/*» según el resultado
 * persistido por la web, conservando los mensajes en Recibidos (INBOX) y sus marcas de leído.
 */
class GmailLabelService
{
    public const ROOT_LABEL = 'Seven Rock Radio/Procesados';
    public const LABEL_PUBLISHED = 'Seven Rock Radio/Procesados/Publicadas';
    public const LABEL_PENDING = 'Seven Rock Radio/Procesados/Pendientes';
    public const LABEL_DUPLICATE = 'Seven Rock Radio/Procesados/Duplicadas';
    public const LABEL_REPLIES = 'Seven Rock Radio/Procesados/Respuestas';
    public const LABEL_UNPUBLISHABLE = 'Seven Rock Radio/Procesados/No publicables';

    public const ALL_LABELS = [
        self::LABEL_PUBLISHED,
        self::LABEL_PENDING,
        self::LABEL_DUPLICATE,
        self::LABEL_REPLIES,
        self::LABEL_UNPUBLISHABLE,
    ];

    public function resolveLabelForIngestion(ExternalNewsIngestion $ingestion): ?string
    {
        if ($ingestion->result_status === 'skipped_historical') {
            return null;
        }

        if ($ingestion->post_id) {
            $post = Post::query()->select(['id', 'status', 'is_published'])->find($ingestion->post_id);
            if ($post && ($post->is_published || $post->status === 'published')) {
                return self::LABEL_PUBLISHED;
            }
            if ($post && $post->status === 'rejected') {
                return self::LABEL_UNPUBLISHABLE;
            }
        }

        if (in_array($ingestion->result_status, ['published_post', 'promoted_brief_to_post'], true)) {
            return self::LABEL_PUBLISHED;
        }

        if ($ingestion->result_status === 'duplicate') {
            return self::LABEL_DUPLICATE;
        }

        if (in_array($ingestion->classification, ['submission_inquiry', 'conversation_reply'], true)) {
            return self::LABEL_REPLIES;
        }

        if (in_array($ingestion->classification, ['spam_technical', 'commercial'], true)
            || in_array($ingestion->result_status, ['discarded', 'rejected'], true)
        ) {
            return self::LABEL_UNPUBLISHABLE;
        }

        return self::LABEL_PENDING;
    }

    /**
     * Aplica la etiqueta correspondiente al mensaje exacto (cuenta + Message-ID),
     * conservándolo en INBOX y restaurando su estado original de leído/no leído.
     *
     * @return array{ok: bool, status: string, label: ?string, uid: ?int, uid_validity: ?int, error: ?string}
     */
    public function applyLabelForIngestion(ExternalNewsIngestion $ingestion, ?string $overrideLabel = null, bool $dryRun = false): array
    {
        $targetLabel = $overrideLabel ?: $this->resolveLabelForIngestion($ingestion);
        if ($targetLabel === null) {
            return [
                'ok'           => true,
                'status'       => 'skipped',
                'label'        => null,
                'uid'          => null,
                'uid_validity' => null,
                'error'        => null,
            ];
        }

        $mailbox = strtolower(trim((string) $ingestion->mailbox));
        $rawMsgId = trim((string) ($ingestion->raw_message_id ?: $ingestion->message_id));
        $cleanMsgId = trim($rawMsgId, "<> \t\r\n");

        if ($mailbox === '' || $cleanMsgId === '') {
            return $this->recordLabelState($ingestion, $targetLabel, 'failed', null, null, 'Falta buzón o Message-ID exacto.');
        }

        if ($dryRun) {
            return [
                'ok'           => true,
                'status'       => 'dry_run',
                'label'        => $targetLabel,
                'uid'          => null,
                'uid_validity' => null,
                'error'        => null,
            ];
        }

        $account = MarketingMailAccount::query()->where('email', $mailbox)->first();
        if (! $account) {
            return $this->recordLabelState($ingestion, $targetLabel, 'failed', null, null, "Cuenta IMAP no configurada para {$mailbox}.");
        }

        $client = null;
        try {
            $cm = new ClientManager();
            $client = $cm->make([
                'host'          => $account->imap_host ?: 'imap.gmail.com',
                'port'          => (int) ($account->imap_port ?: 993),
                'encryption'    => $account->imap_encryption ?: 'ssl',
                'validate_cert' => true,
                'username'      => $account->imap_username ?: $account->email,
                'password'      => $account->imap_password,
                'protocol'      => 'imap',
            ]);
            $client->connect();

            $this->ensureLabelsExist($client);

            $inbox = $client->getFolder('INBOX');
            $msg = null;
            foreach (["<{$cleanMsgId}>", $cleanMsgId] as $candidateId) {
                $found = $inbox->query()->leaveUnread()->whereHeader('Message-ID', $candidateId)->limit(1)->get();
                if ($found->count() > 0) {
                    $msg = $found->first();
                    break;
                }
            }

            if (! $msg) {
                return $this->recordLabelState($ingestion, $targetLabel, 'failed', null, null, "Mensaje {$cleanMsgId} no encontrado en INBOX de {$mailbox}.");
            }

            $flags = array_map('strval', $msg->getFlags()->toArray());
            $wasSeen = in_array('\\Seen', $flags, true) || in_array('Seen', $flags, true);
            $uid = method_exists($msg, 'getUid') ? (int) $msg->getUid() : null;
            $uidValidity = method_exists($inbox, 'getStatus') ? (int) (($inbox->getStatus()['uidvalidity'] ?? 0) ?: 0) : null;

            // En Gmail IMAP, COPY añade la etiqueta al mensaje conservándolo en INBOX y sin tocar el resto del hilo
            $msg->copy($targetLabel);

            // Preservar marca original de leído/no leído en INBOX
            if (! $wasSeen && method_exists($msg, 'unsetFlag')) {
                $msg->unsetFlag('Seen');
            }

            return $this->recordLabelState($ingestion, $targetLabel, 'applied', $uid, $uidValidity ?: null, null);
        } catch (\Throwable $e) {
            Log::warning("GmailLabelService: error etiquetando Ingesta #{$ingestion->id} ({$mailbox}): " . $e->getMessage());

            return $this->recordLabelState($ingestion, $targetLabel, 'failed', null, null, Str::limit($e->getMessage(), 240));
        } finally {
            try {
                $client?->disconnect();
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Reintenta únicamente el etiquetado pendiente o fallido sin repetir IA, publicación ni avisos.
     *
     * @return array{retried: int, applied: int, failed: int}
     */
    public function retryPendingLabels(int $limit = 30): array
    {
        $retried = 0;
        $applied = 0;
        $failed = 0;

        $candidates = ExternalNewsIngestion::query()
            ->where('result_status', '!=', 'skipped_historical')
            ->orderByDesc('id')
            ->limit($limit * 3)
            ->get();

        foreach ($candidates as $ing) {
            if ($retried >= $limit) {
                break;
            }
            $state = data_get($ing->details, 'gmail_labeling');
            $status = is_array($state) ? ($state['status'] ?? null) : null;
            $expectedLabel = $this->resolveLabelForIngestion($ing);
            if ($expectedLabel === null) {
                continue;
            }
            if ($status === 'applied' && ($state['label'] ?? null) === $expectedLabel) {
                continue;
            }

            $retried++;
            $res = $this->applyLabelForIngestion($ing, $expectedLabel);
            if ($res['ok'] && $res['status'] === 'applied') {
                $applied++;
            } else {
                $failed++;
            }
        }

        return [
            'retried' => $retried,
            'applied' => $applied,
            'failed'  => $failed,
        ];
    }

    protected function ensureLabelsExist(mixed $client): void
    {
        $existing = collect($client->getFolders(false))->map(fn ($f) => (string) $f->full_name)->all();
        foreach (array_merge([self::ROOT_LABEL], self::ALL_LABELS) as $label) {
            if (! in_array($label, $existing, true)) {
                try {
                    $client->createFolder($label, false);
                } catch (\Throwable) {
                    // Ya existe o Gmail lo creó implícitamente
                }
            }
        }
    }

    /**
     * @return array{ok: bool, status: string, label: string, uid: ?int, uid_validity: ?int, error: ?string}
     */
    protected function recordLabelState(
        ExternalNewsIngestion $ingestion,
        string $label,
        string $status,
        ?int $uid,
        ?int $uidValidity,
        ?string $error
    ): array {
        $details = is_array($ingestion->details) ? $ingestion->details : [];
        $details['gmail_labeling'] = [
            'label'        => $label,
            'status'       => $status,
            'uid'          => $uid,
            'uid_validity' => $uidValidity,
            'labeled_at'   => $status === 'applied' ? now()->toIso8601String() : null,
            'error'        => $error,
        ];
        $ingestion->details = $details;
        $ingestion->save();

        return [
            'ok'           => $status === 'applied',
            'status'       => $status,
            'label'        => $label,
            'uid'          => $uid,
            'uid_validity' => $uidValidity,
            'error'        => $error,
        ];
    }
}