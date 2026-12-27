<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ExternalNewsIngestion;
use App\Models\MarketingMailAccount;
use App\Models\Post;
use App\Models\PressMaterialLink;
use App\Models\RadioMaterialItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Webklex\PHPIMAP\ClientManager;

/**
 * Inventario histórico e incremental de música y materiales de prensa sobre ambos buzones
 * (Recibidos, Archivados, y por separado Spam/Papelera), sin IA y sin publicar histórico.
 */
class HistoricalMusicInventoryService
{
    public const STATE_PATH = 'app/private/music_inventory_scan_state.json';
    public const STATE_INCREMENTAL_PATH = 'app/private/music_inventory_incremental_state.json';
    public const MAX_PARSE_BODY_BYTES = 26214400; // 25 MiB

    public const TECHNICAL_LOCAL_PREFIXES = [
        'noreply@', 'no-reply@', 'donotreply@', 'mailer-daemon@', 'postmaster@',
        'bounce@', 'bounces@', 'notifications@', 'newsletter@', 'news@',
        'updates@', 'support@', 'automated@',
    ];

    public const TECHNICAL_DOMAINS = [
        'mailchimpapp.com', 'sendgrid.net', 'sp1-brevo.net', 'brevo.com',
        'kit-mail3.com', 'kit-mail.com', 'send.droptrack.com', 'amazonses.com',
        'mandrillapp.com', 'mcsv.net',
    ];

    public function __construct(
        protected EmailMediaInventoryExtractor $mediaExtractor,
        protected ExternalNewsMessageEvaluator $evaluator
    ) {}

    public function scanAccountsBatch(int $limitPerFolder = 40, bool $includeSpamTrash = true): array
    {
        $summary = [
            'scanned'           => 0,
            'created'           => 0,
            'updated'           => 0,
            'skipped_existing'  => 0,
            'spam_trash'        => 0,
            'failed_messages'   => 0,
            'locked'            => false,
            'deferred_backoff'  => false,
            'already_completed' => false,
            'completed'         => false,
            'folders'           => [],
        ];

        $lock = Cache::lock('radio:scan-music-inventory', 600);
        if (! $lock->get()) {
            $summary['locked'] = true;

            return $summary;
        }

        try {
            $state = $this->loadState(self::STATE_PATH);
            if (! empty($state['history_completed_at'])) {
                $summary['already_completed'] = true;
                $summary['completed'] = true;

                return $summary;
            }

            if (! empty($state['backoff_until'])) {
                try {
                    if (Carbon::parse((string) $state['backoff_until'])->isFuture()) {
                        $summary['deferred_backoff'] = true;
                        $summary['backoff_until'] = $state['backoff_until'];

                        return $summary;
                    }
                } catch (\Throwable) {}
            }

            $deadline = microtime(true) + 420; // < lock TTL (600s)
            $mailboxes = ['press.sevenrockradio@gmail.com', 'sevenrockradio@gmail.com'];
            $accounts = MarketingMailAccount::query()->whereIn('email', $mailboxes)->get()->keyBy('email');
            $hadImapError = false;
            $missingConfigOrFolder = false;
            $pendingFolders = 0;

            foreach ($mailboxes as $mailbox) {
                if (microtime(true) >= $deadline) {
                    $pendingFolders++;
                    break;
                }

                $acc = $accounts->get($mailbox);
                if (! $acc || empty($acc->imap_password)) {
                    $missingConfigOrFolder = true;
                    continue;
                }

                $client = null;
                try {
                    $cm = new ClientManager();
                    $client = $cm->make([
                        'host'          => $acc->imap_host ?: 'imap.gmail.com',
                        'port'          => (int) ($acc->imap_port ?: 993),
                        'encryption'    => $acc->imap_encryption ?: 'ssl',
                        'validate_cert' => true,
                        'username'      => $acc->imap_username ?: $acc->email,
                        'password'      => $acc->imap_password,
                        'protocol'      => 'imap',
                    ]);
                    $client->connect();

                    $targetFolders = $this->resolveTargetFolders($client, $includeSpamTrash);
                    if ($targetFolders === []) {
                        $missingConfigOrFolder = true;
                    }

                    foreach ($targetFolders as $folderMeta) {
                        if (microtime(true) >= $deadline) {
                            $pendingFolders++;
                            break;
                        }

                        $folderName = $folderMeta['name'];
                        $folderScope = $folderMeta['scope'];
                        $stateKey = "{$mailbox}|{$folderName}";
                        $folderState = $state['folders'][$stateKey] ?? ['last_uid' => 0, 'min_uid_seen' => 0, 'completed' => false, 'scanned' => 0, 'failed_uids' => []];
                        if (! empty($folderState['completed']) && empty($folderState['failed_uids'])) {
                            continue;
                        }

                        $folder = $client->getFolder($folderName);
                        if (! $folder) {
                            $missingConfigOrFolder = true;
                            continue;
                        }

                        $exam = [];
                        try { $exam = $folder->examine(); } catch (\Throwable) {}
                        $uidValidity = isset($exam['uidvalidity']) ? (string) $exam['uidvalidity'] : null;
                        $prevValidity = $folderState['uidvalidity'] ?? null;
                        if ($uidValidity !== null && $prevValidity !== null && (string) $prevValidity !== $uidValidity) {
                            $folderState['min_uid_seen'] = 0;
                            $folderState['page'] = 1;
                            $folderState['completed'] = false;
                            $folderState['failed_uids'] = [];
                            $folderState['uidvalidity_changed_at'] = now()->toIso8601String();
                        }

                        $failedQueue = is_array($folderState['failed_uids'] ?? null) ? $folderState['failed_uids'] : [];
                        $deadLetters = is_array($folderState['dead_letter_uids'] ?? null) ? $folderState['dead_letter_uids'] : [];

                        // 1. Reintentar UIDs fallidos previos antes de avanzar
                        if ($failedQueue !== []) {
                            $nextFailed = [];
                            foreach ($failedQueue as $fItem) {
                                $fUid = (int) ($fItem['uid'] ?? 0);
                                $attempts = (int) ($fItem['attempts'] ?? 1);
                                if ($fUid <= 0) {
                                    continue;
                                }
                                try {
                                    $retryMsgs = $folder->query()->leaveUnread()->setFetchBody(false)->whereUid($fUid)->get();
                                    foreach ($retryMsgs as $rMsg) {
                                        $this->processSingleImapMessage($mailbox, $folderName, $folderScope, $rMsg, $summary, $oversizedList, $state, self::STATE_PATH, $uidValidity);
                                    }
                                } catch (\Throwable $reEx) {
                                    if ($attempts + 1 >= 3) {
                                        $deadLetters[] = ['uid' => $fUid, 'attempts' => $attempts + 1, 'error' => mb_substr($reEx->getMessage(), 0, 200)];
                                    } else {
                                        $nextFailed[] = ['uid' => $fUid, 'attempts' => $attempts + 1, 'error' => mb_substr($reEx->getMessage(), 0, 200)];
                                    }
                                    $summary['failed_messages']++;
                                }
                            }
                            $failedQueue = $nextFailed;
                        }

                        $oversizedList = array_values($folderState['oversized_uids'] ?? []);
                        $batchCount = 0;
                        $minUidSeen = (int) ($folderState['min_uid_seen'] ?? 0);
                        $maxUidSeen = (int) ($folderState['last_uid'] ?? 0);
                        $page = max(1, (int) ($folderState['page'] ?? 1));

                        if (empty($folderState['completed'])) {
                            $query = $folder->query()->leaveUnread()->setFetchBody(false);
                            if ($minUidSeen > 1) {
                                $query->where('CUSTOM UID 1:' . ($minUidSeen - 1))->setFetchOrder('desc')->limit($limitPerFolder, 1);
                            } elseif ($minUidSeen === 1) {
                                $query = null;
                            } else {
                                $query->all()->setFetchOrder('desc')->limit($limitPerFolder, $page);
                            }

                            $messages = $query ? $query->get() : collect();
                            $batchMinUid = $minUidSeen;

                            foreach ($messages as $msg) {
                                $batchCount++;
                                $uid = $this->extractUid($msg);
                                if ($uid > $maxUidSeen) {
                                    $maxUidSeen = $uid;
                                }

                                try {
                                    $this->processSingleImapMessage($mailbox, $folderName, $folderScope, $msg, $summary, $oversizedList, $state, self::STATE_PATH, $uidValidity);
                                    if ($uid > 0 && ($batchMinUid === 0 || $uid < $batchMinUid)) {
                                        $batchMinUid = $uid;
                                    }
                                } catch (\Throwable $msgEx) {
                                    $summary['failed_messages']++;
                                    if ($uid > 0) {
                                        $failedQueue[] = ['uid' => $uid, 'attempts' => 1, 'error' => mb_substr($msgEx->getMessage(), 0, 200)];
                                    }
                                    Log::warning("HistoricalMusicInventoryService: fallo en mensaje UID {$uid} ({$mailbox}|{$folderName}): " . $msgEx->getMessage());
                                }
                            }

                            $minUidSeen = $batchMinUid;
                        }

                        $reachedEnd = ($minUidSeen === 1) || ($batchCount < $limitPerFolder);
                        $completed = $reachedEnd && $failedQueue === [];
                        if (! $completed) {
                            $pendingFolders++;
                        }

                        $state['folders'][$stateKey] = [
                            'uidvalidity'      => $uidValidity ?? $prevValidity,
                            'last_uid'         => $maxUidSeen,
                            'min_uid_seen'     => $minUidSeen,
                            'page'             => $page + 1,
                            'completed'        => $completed,
                            'scanned'          => (int) ($folderState['scanned'] ?? 0) + $batchCount,
                            'failed_uids'      => array_values($failedQueue),
                            'dead_letter_uids' => array_slice($deadLetters, -50),
                            'oversized_uids'   => array_slice($oversizedList, -50),
                            'updated_at'       => now()->toIso8601String(),
                        ];
                        unset($state['backoff_until'], $state['last_error']);
                        $this->saveState($state, self::STATE_PATH);
                        $summary['folders'][] = ['mailbox' => $mailbox, 'folder' => $folderName, 'scope' => $folderScope, 'batch' => $batchCount, 'min_uid' => $minUidSeen, 'completed' => $completed];
                    }
                } catch (\Throwable $e) {
                    $hadImapError = true;
                    $state['backoff_until'] = now()->addMinutes(5)->toIso8601String();
                    $state['last_error'] = mb_substr($e->getMessage(), 0, 240);
                    $this->saveState($state, self::STATE_PATH);
                    Log::warning("HistoricalMusicInventoryService: fallo en {$mailbox} (pausa 5m): " . $e->getMessage());
                } finally {
                    try { $client?->disconnect(); } catch (\Throwable) {}
                }
            }

            if (! $hadImapError && ! $missingConfigOrFolder && $pendingFolders === 0 && ! empty($state['folders'])) {
                $allCompleted = collect($state['folders'])->every(fn ($f) => ! empty($f['completed']) && empty($f['failed_uids']));
                if ($allCompleted) {
                    $state['history_completed_at'] = now()->toIso8601String();
                    $this->saveState($state, self::STATE_PATH);
                    $summary['completed'] = true;
                }
            }
        } finally {
            try { $lock->release(); } catch (\Throwable) {}
        }

        return $summary;
    }

    /**
     * Flujo incremental separado para mensajes nuevos en INBOX de ambos buzones,
     * sin reabrir el barrido histórico ni disparar solicitudes masivas.
     */
    public function scanNewMessagesIncremental(int $limitPerAccount = 25): array
    {
        $summary = [
            'scanned'           => 0,
            'created'           => 0,
            'updated'           => 0,
            'skipped_existing'  => 0,
            'failed_messages'   => 0,
            'dead_letters'      => 0,
            'locked'            => false,
            'deferred_backoff'  => false,
            'complete'          => true,
        ];
        $lock = Cache::lock('radio:scan-new-music-materials', 300);
        if (! $lock->get()) {
            $summary['locked'] = true;
            $summary['complete'] = false;

            return $summary;
        }

        try {
            $state = $this->loadState(self::STATE_INCREMENTAL_PATH);
            if (! empty($state['backoff_until'])) {
                try {
                    if (Carbon::parse((string) $state['backoff_until'])->isFuture()) {
                        $summary['deferred_backoff'] = true;
                        $summary['complete'] = false;

                        return $summary;
                    }
                } catch (\Throwable) {}
            }

            $mailboxes = ['press.sevenrockradio@gmail.com', 'sevenrockradio@gmail.com'];
            $accounts = MarketingMailAccount::query()->whereIn('email', $mailboxes)->get()->keyBy('email');

            foreach ($mailboxes as $mailbox) {
                $acc = $accounts->get($mailbox);
                if (! $acc || empty($acc->imap_password)) {
                    continue;
                }

                $client = null;
                try {
                    $cm = new ClientManager();
                    $client = $cm->make([
                        'host'          => $acc->imap_host ?: 'imap.gmail.com',
                        'port'          => (int) ($acc->imap_port ?: 993),
                        'encryption'    => $acc->imap_encryption ?: 'ssl',
                        'validate_cert' => true,
                        'username'      => $acc->imap_username ?: $acc->email,
                        'password'      => $acc->imap_password,
                        'protocol'      => 'imap',
                    ]);
                    $client->connect();
                    $folder = $client->getFolder('INBOX');
                    if (! $folder) {
                        continue;
                    }

                    $this->processIncrementalFolder($mailbox, $folder, $state, $limitPerAccount, $summary);
                } catch (\Throwable $e) {
                    $summary['complete'] = false;
                    $state['backoff_until'] = now()->addMinutes(5)->toIso8601String();
                    $state['last_error'] = mb_substr($e->getMessage(), 0, 240);
                    $this->saveState($state, self::STATE_INCREMENTAL_PATH);
                    Log::warning("HistoricalMusicInventoryService(incremental): fallo en {$mailbox}: " . $e->getMessage());
                } finally {
                    try { $client?->disconnect(); } catch (\Throwable) {}
                }
            }
        } finally {
            try { $lock->release(); } catch (\Throwable) {}
        }

        return $summary;
    }

    public function processIncrementalFolder(string $mailbox, mixed $folder, array &$state, int $limitPerAccount, array &$summary): void
    {
        $exam = [];
        try { $exam = $folder->examine(); } catch (\Throwable) {}
        $uidValidity = isset($exam['uidvalidity']) ? (string) $exam['uidvalidity'] : null;
        $mState = $state['mailboxes'][$mailbox] ?? ['last_uid' => 0, 'uidvalidity' => $uidValidity, 'failed_uids' => [], 'dead_letter_uids' => []];
        $validityChanged = $uidValidity !== null && ! empty($mState['uidvalidity']) && (string) $mState['uidvalidity'] !== $uidValidity;

        $failedQueue = is_array($mState['failed_uids'] ?? null) ? $mState['failed_uids'] : [];
        $deadLetters = is_array($mState['dead_letter_uids'] ?? null) ? $mState['dead_letter_uids'] : [];

        if ($validityChanged) {
            $sinceCheckpoint = ! empty($mState['updated_at']) ? Carbon::parse((string) $mState['updated_at'])->subMinutes(10) : now()->subDay();
            $mState['last_uid'] = 0;
            $failedQueue = [];
            $mState['uidvalidity_changed_at'] = now()->toIso8601String();
        } else {
            $sinceCheckpoint = null;
        }

        $lastUid = (int) ($mState['last_uid'] ?? 0);
        $maxUid = $lastUid;
        $oversizedList = array_values($mState['oversized_uids'] ?? []);

        // 1. Reintentar UIDs fallidos previos antes de avanzar
        if ($failedQueue !== []) {
            $nextFailed = [];
            foreach ($failedQueue as $fItem) {
                $fUid = (int) ($fItem['uid'] ?? 0);
                $attempts = (int) ($fItem['attempts'] ?? 1);
                if ($fUid <= 0) {
                    continue;
                }
                try {
                    $retryMsgs = $folder->query()->leaveUnread()->setFetchBody(false)->whereUid($fUid)->get();
                    foreach ($retryMsgs as $rMsg) {
                        $this->processSingleImapMessage($mailbox, 'INBOX', RadioMaterialItem::SCOPE_INBOX_ARCHIVE, $rMsg, $summary, $oversizedList, $state, self::STATE_INCREMENTAL_PATH, $uidValidity);
                    }
                } catch (\Throwable $reEx) {
                    $summary['failed_messages']++;
                    $summary['complete'] = false;
                    if ($attempts + 1 >= 3) {
                        $deadLetters[] = ['uid' => $fUid, 'attempts' => $attempts + 1, 'error' => mb_substr($reEx->getMessage(), 0, 200), 'at' => now()->toIso8601String()];
                        $summary['dead_letters']++;
                    } else {
                        $nextFailed[] = ['uid' => $fUid, 'attempts' => $attempts + 1, 'error' => mb_substr($reEx->getMessage(), 0, 200)];
                    }
                }
                $mState['failed_uids'] = array_values($nextFailed);
                $mState['dead_letter_uids'] = array_slice($deadLetters, -50);
                $state['mailboxes'][$mailbox] = $mState;
                $this->saveState($state, self::STATE_INCREMENTAL_PATH);
            }
            $failedQueue = $nextFailed;
        }

        // 2. Mensajes nuevos desde last_uid (o por fecha si UIDVALIDITY cambió)
        $query = $folder->query()->leaveUnread()->setFetchBody(false);
        if ($validityChanged && $sinceCheckpoint !== null) {
            $query->since($sinceCheckpoint)->setFetchOrder('asc');
        } elseif ($lastUid > 0) {
            $query->where('CUSTOM UID ' . ($lastUid + 1) . ':*')->setFetchOrder('asc')->limit($limitPerAccount, 1);
        } else {
            $query->all()->setFetchOrder('desc')->limit($limitPerAccount, 1);
        }

        foreach ($query->get() as $msg) {
            $uid = $this->extractUid($msg);
            if ($lastUid > 0 && $uid > 0 && $uid <= $lastUid) {
                continue;
            }

            try {
                $this->processSingleImapMessage($mailbox, 'INBOX', RadioMaterialItem::SCOPE_INBOX_ARCHIVE, $msg, $summary, $oversizedList, $state, self::STATE_INCREMENTAL_PATH, $uidValidity);
            } catch (\Throwable $msgEx) {
                $summary['failed_messages']++;
                $summary['complete'] = false;
                if ($uid > 0) {
                    $failedQueue[] = ['uid' => $uid, 'attempts' => 1, 'error' => mb_substr($msgEx->getMessage(), 0, 200)];
                }
                Log::warning("HistoricalMusicInventoryService(incremental): fallo UID {$uid} ({$mailbox}): " . $msgEx->getMessage());
            }

            if ($uid > $maxUid) {
                $maxUid = $uid;
            }
            $mState = [
                'uidvalidity'            => $uidValidity ?? ($mState['uidvalidity'] ?? null),
                'last_uid'               => $maxUid,
                'failed_uids'            => array_values($failedQueue),
                'dead_letter_uids'       => array_slice($deadLetters, -50),
                'oversized_uids'         => array_slice($oversizedList, -50),
                'uidvalidity_changed_at' => $mState['uidvalidity_changed_at'] ?? null,
                'updated_at'             => now()->toIso8601String(),
            ];
            $state['mailboxes'][$mailbox] = $mState;
            $this->saveState($state, self::STATE_INCREMENTAL_PATH);
        }

        if ($failedQueue !== [] || $deadLetters !== []) {
            $summary['complete'] = false;
        }
        $mState['uidvalidity'] = $uidValidity ?? ($mState['uidvalidity'] ?? null);
        $mState['last_uid'] = $maxUid;
        $mState['failed_uids'] = array_values($failedQueue);
        $mState['dead_letter_uids'] = array_slice($deadLetters, -50);
        $mState['oversized_uids'] = array_slice($oversizedList, -50);
        $mState['updated_at'] = now()->toIso8601String();
        $state['mailboxes'][$mailbox] = $mState;
        unset($state['backoff_until'], $state['last_error']);
        $this->saveState($state, self::STATE_INCREMENTAL_PATH);
    }

    protected function processSingleImapMessage(
        string $mailbox,
        string $folderName,
        string $folderScope,
        mixed $msg,
        array &$summary,
        ?array &$oversizedList = null,
        ?array &$stateRef = null,
        ?string $stateRelPath = null,
        mixed $uidValidity = null
    ): void {
        $uid = $this->extractUid($msg);
        $flags = method_exists($msg, 'getFlags') ? array_map('strval', $msg->getFlags()->toArray()) : [];
        $wasSeen = in_array('\\Seen', $flags, true) || in_array('Seen', $flags, true);

        if ($this->tryAttachExistingByHeader($mailbox, $folderName, $folderScope, $msg, $uid, $wasSeen)) {
            if (! $wasSeen && is_callable([$msg, 'unsetFlag'])) {
                try { $msg->unsetFlag('Seen'); } catch (\Throwable) {}
            }
            $summary['scanned']++;
            $summary['skipped_existing']++;
            $summary['updated']++;

            return;
        }

        $sizeInfo = $this->inspectMessageSize($msg);
        $sizeStatus = $sizeInfo['status'];
        $msgBytes = $sizeInfo['bytes'];

        $skipReason = null;
        if ($sizeStatus === 'error') {
            $skipReason = 'size_lookup_failed';
        } elseif ($sizeStatus === 'unknown') {
            $skipReason = 'unknown_or_zero_size_skipped_body';
        } elseif ($msgBytes > self::MAX_PARSE_BODY_BYTES) {
            $skipReason = 'oversized_message_skipped_body';
        }

        if ($skipReason !== null) {
            $summary['oversized_skipped'] = ($summary['oversized_skipped'] ?? 0) + 1;
            if (is_array($oversizedList)) {
                $oversizedList[] = [
                    'uid' => $uid,
                    'bytes' => $msgBytes,
                    'reason' => $skipReason,
                    'error' => $sizeInfo['error'],
                    'at' => now()->toIso8601String(),
                ];
            }
            Log::warning("HistoricalMusicInventoryService: omitido parseBody UID {$uid} ({$mailbox}|{$folderName}), motivo={$skipReason}, bytes=" . ($msgBytes ?? 'null'));

            $payload = $this->extractHeaderOnlyPayloadFromImap($mailbox, $folderName, $folderScope, $msg, $uid, $wasSeen, $skipReason, $msgBytes);
            $res = $this->ingestMessagePayload($payload);

            if (! $wasSeen && is_callable([$msg, 'unsetFlag'])) {
                try { $msg->unsetFlag('Seen'); } catch (\Throwable) {}
            }

            $summary['scanned']++;
            if ($folderScope === RadioMaterialItem::SCOPE_SPAM_TRASH) {
                $summary['spam_trash']++;
            }
            $res['created'] ? $summary['created']++ : $summary['updated']++;

            return;
        }

        if ($stateRef !== null && $stateRelPath !== null) {
            $stateRef['inflight_message'] = [
                'mailbox' => $mailbox,
                'folder' => $folderName,
                'uidvalidity' => $uidValidity !== null ? (string) $uidValidity : null,
                'uid' => $uid,
                'phase' => 'parseBody',
                'size_bytes' => $msgBytes,
                'started_at' => now()->toIso8601String(),
            ];
            $this->saveState($stateRef, $stateRelPath);
        }

        try {
            if (method_exists($msg, 'parseBody')) {
                $msg->parseBody();
            }
        } finally {
            if ($stateRef !== null && $stateRelPath !== null) {
                unset($stateRef['inflight_message']);
                $this->saveState($stateRef, $stateRelPath);
            }
        }

        $payload = $this->extractPayloadFromImap($mailbox, $folderName, $folderScope, $msg, $uid, $wasSeen);
        $res = $this->ingestMessagePayload($payload);

        if (! $wasSeen && is_callable([$msg, 'unsetFlag'])) {
            try { $msg->unsetFlag('Seen'); } catch (\Throwable) {}
        }

        $summary['scanned']++;
        if ($folderScope === RadioMaterialItem::SCOPE_SPAM_TRASH) {
            $summary['spam_trash']++;
        }
        $res['created'] ? $summary['created']++ : $summary['updated']++;
    }

    protected function inspectMessageSize(mixed $msg): array
    {
        try {
            $rawSize = $this->readImapAttr($msg, 'size', 'getSize');
            if ($rawSize instanceof \Webklex\PHPIMAP\Attribute || (is_object($rawSize) && method_exists($rawSize, 'first'))) {
                $rawSize = $rawSize->first();
            } elseif (is_array($rawSize)) {
                $rawSize = $rawSize[0] ?? null;
            }
            if ($rawSize === null || $rawSize === '' || ! is_numeric($rawSize)) {
                return ['status' => 'unknown', 'bytes' => null, 'error' => null];
            }
            $bytes = (int) $rawSize;
            if ($bytes <= 0) {
                return ['status' => 'unknown', 'bytes' => $bytes, 'error' => null];
            }

            return ['status' => 'known', 'bytes' => $bytes, 'error' => null];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'bytes' => null, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    protected function readImapAttr(mixed $msg, string $attr, string $getter): mixed
    {
        if (method_exists($msg, 'get')) {
            return $msg->get($attr);
        }
        if (is_callable([$msg, $getter])) {
            return $msg->{$getter}();
        }

        return null;
    }

    protected function extractUid(mixed $msg): int
    {
        if (method_exists($msg, 'getUid')) {
            return (int) $msg->getUid();
        }
        if (is_callable([$msg, 'getUid'])) {
            try {
                $val = $msg->getUid();
                if (is_object($val) && method_exists($val, 'first')) {
                    return (int) $val->first();
                }
                if (is_scalar($val)) {
                    return (int) $val;
                }
            } catch (\Throwable) {}
        }
        if (method_exists($msg, 'get')) {
            $val = $msg->get('uid');
            return (int) (is_object($val) && method_exists($val, 'first') ? $val->first() : $val);
        }

        return 0;
    }

    protected function extractCleanMessageId(mixed $msg): string
    {
        $msgIdAttr = $this->readImapAttr($msg, 'message_id', 'getMessageId');
        $rawMsgId = is_object($msgIdAttr) && method_exists($msgIdAttr, 'first') ? (string) $msgIdAttr->first() : (string) $msgIdAttr;

        return trim($rawMsgId, "<> \t\r\n");
    }

    protected function tryAttachExistingByHeader(string $mailbox, string $folderName, string $folderScope, mixed $msg, int $uid, bool $wasSeen): bool
    {
        $cleanMsgId = $this->extractCleanMessageId($msg);
        if ($cleanMsgId === '') {
            return false;
        }

        $dedupeKey = 'msgid:' . sha1(strtolower($cleanMsgId));
        $existing = RadioMaterialItem::query()->where('dedupe_key', $dedupeKey)->first();
        if (! $existing) {
            return false;
        }

        $existing->mailboxes = array_values(array_unique(array_filter(array_merge($existing->mailboxes ?? [], [$mailbox]))));
        $refs = $existing->source_references ?? [];
        $refs[] = [
            'mailbox'      => $mailbox,
            'folder'       => $folderName,
            'folder_scope' => $folderScope,
            'message_id'   => $cleanMsgId,
            'uid'          => $uid,
            'was_seen'     => $wasSeen,
        ];
        $existing->source_references = collect($refs)
            ->unique(fn ($r) => ($r['mailbox'] ?? '') . '|' . ($r['folder'] ?? '') . '|' . ($r['message_id'] ?? ''))
            ->values()
            ->all();
        if ($existing->folder_scope === RadioMaterialItem::SCOPE_SPAM_TRASH && $folderScope === RadioMaterialItem::SCOPE_INBOX_ARCHIVE) {
            $existing->folder_scope = RadioMaterialItem::SCOPE_INBOX_ARCHIVE;
        }
        $existing->save();

        return true;
    }

    public function ingestMessagePayload(array $payload): array
    {
        if (empty($payload['incomplete_header_only']) && (! empty($payload['in_reply_to']) || ! empty($payload['references']) || preg_match('/^(?:re|rv)\s*:/i', trim((string) ($payload['subject'] ?? ''))))) {
            $replyRes = app(RadioMaterialOutreachService::class)->processIncomingReplyForMissingRequest($payload);
            if (! empty($replyRes['matched'])) {
                $matchedItem = RadioMaterialItem::find($replyRes['item_id']);
                if ($matchedItem) {
                    return ['item' => $matchedItem, 'created' => false, 'reply_processed' => $replyRes];
                }
            }
        }

        $mailbox = strtolower(trim((string) ($payload['mailbox'] ?? '')));
        $folder = (string) ($payload['folder'] ?? 'INBOX');
        $folderScope = (string) ($payload['folder_scope'] ?? RadioMaterialItem::SCOPE_INBOX_ARCHIVE);
        $rawMsgId = trim((string) ($payload['raw_message_id'] ?? $payload['message_id'] ?? ''));
        $cleanMsgId = trim($rawMsgId, "<> \t\r\n");
        $subject = trim((string) ($payload['subject'] ?? ''));
        $rawBody = (string) ($payload['body'] ?? '');
        $senderEmail = strtolower(trim((string) ($payload['sender_email'] ?? '')));
        $replyToEmail = strtolower(trim((string) ($payload['reply_to_email'] ?? '')));
        $attachments = is_array($payload['attachments'] ?? null) ? $payload['attachments'] : [];
        $tz = (string) config('app.timezone', 'UTC');
        $receivedAt = ! empty($payload['received_at']) ? Carbon::parse((string) $payload['received_at'], $tz)->setTimezone($tz) : null;

        $contactInfo = $this->resolveUsableContact($senderEmail, $replyToEmail);
        $inventory = $this->mediaExtractor->extract($rawBody, $attachments);
        $publicLinks = array_values(array_unique(array_merge(
            array_column($inventory['public_audio_links'] ?? [], 'url'),
            array_column($inventory['public_video_links'] ?? [], 'url')
        )));
        $pressLinks = $this->extractPressLinks($rawBody);

        $ingestion = null;
        if ($mailbox !== '' && $cleanMsgId !== '') {
            $ingestion = ExternalNewsIngestion::query()
                ->where('mailbox', $mailbox)
                ->where(fn ($q) => $q->where('message_id', $cleanMsgId)->orWhere('raw_message_id', $cleanMsgId)->orWhere('raw_message_id', "<{$cleanMsgId}>"))
                ->first();
        }
        $post = $ingestion?->post_id ? Post::with('sanitizedMeta')->find($ingestion->post_id) : null;

        $artistName = $post?->sanitizedMeta?->artist_name ?: $this->guessArtistFromSubject($subject);
        $releaseTitle = $this->guessReleaseFromSubject($subject);
        $mp3Check = $this->inspectAudioStatus($attachments, $post, $ingestion, $rawBody);

        $materialStatus = RadioMaterialItem::STATUS_INSUFFICIENT;
        if ($mp3Check['mp3_available']) {
            $materialStatus = RadioMaterialItem::STATUS_MP3_AVAILABLE;
        } elseif (! empty($payload['incomplete_header_only']) || ! empty($mp3Check['unverifiable']) || $pressLinks !== [] || ($inventory['has_reserved_materials'] ?? false)) {
            $materialStatus = RadioMaterialItem::STATUS_FOLDER_PENDING;
        } elseif ($publicLinks !== []) {
            $materialStatus = RadioMaterialItem::STATUS_LISTENING_LINK;
        } elseif (preg_match('#(?:wetransfer\.com|we\.tl)#i', $rawBody)) {
            $materialStatus = RadioMaterialItem::STATUS_EXPIRED_LINK;
        }

        $dedupeKey = $cleanMsgId !== '' ? 'msgid:' . sha1(strtolower($cleanMsgId)) : 'subj:' . sha1(strtolower($artistName . '|' . $releaseTitle . '|' . $senderEmail));
        $existing = RadioMaterialItem::query()->where('dedupe_key', $dedupeKey)->first();
        $sourceRef = ['mailbox' => $mailbox, 'folder' => $folder, 'folder_scope' => $folderScope, 'message_id' => $cleanMsgId ?: null, 'uid' => $payload['uid'] ?? null, 'was_seen' => $payload['was_seen'] ?? null];
        if (! empty($payload['incomplete_header_only'])) {
            $sourceRef['incomplete_header_only'] = true;
            $sourceRef['skip_reason'] = $payload['skip_reason'] ?? null;
            $sourceRef['message_size_bytes'] = $payload['message_size_bytes'] ?? null;
        }

        if ($existing) {
            $existing->mailboxes = array_values(array_unique(array_filter(array_merge($existing->mailboxes ?? [], [$mailbox]))));
            $refs = $existing->source_references ?? [];
            $refs[] = $sourceRef;
            $existing->source_references = collect($refs)->unique(fn ($r) => ($r['mailbox'] ?? '') . '|' . ($r['folder'] ?? '') . '|' . ($r['message_id'] ?? ''))->values()->all();
            if ($existing->folder_scope === RadioMaterialItem::SCOPE_SPAM_TRASH && $folderScope === RadioMaterialItem::SCOPE_INBOX_ARCHIVE) {
                $existing->folder_scope = RadioMaterialItem::SCOPE_INBOX_ARCHIVE;
            }
            if ($existing->material_status !== RadioMaterialItem::STATUS_MP3_AVAILABLE && ($materialStatus === RadioMaterialItem::STATUS_MP3_AVAILABLE || ! empty($mp3Check['unverifiable']))) {
                $existing->material_status = $materialStatus;
                $existing->file_format = $mp3Check['file_format'];
                $existing->file_duration_seconds = $mp3Check['duration_seconds'];
                $existing->file_size_bytes = $mp3Check['file_size_bytes'];
                $existing->file_storage_disk = $mp3Check['disk'];
                $existing->file_storage_path = $mp3Check['path'];
            }
            if (! $existing->post_id && $post) { $existing->post_id = $post->id; }
            if (! $existing->ingestion_id && $ingestion) { $existing->ingestion_id = $ingestion->id; }
            $existing->save();

            return ['item' => $existing, 'created' => false];
        }

        $item = RadioMaterialItem::create([
            'dedupe_key'             => $dedupeKey,
            'artist_name'            => $artistName,
            'release_title'          => $releaseTitle,
            'subject'                => Str::limit($subject, 480, ''),
            'sender_email'           => $senderEmail ?: null,
            'reply_to_email'         => $replyToEmail ?: null,
            'verified_contact_email' => $contactInfo['contact'],
            'is_technical_sender'    => $contactInfo['is_technical'],
            'received_at'            => $receivedAt,
            'primary_mailbox'        => $mailbox ?: null,
            'primary_message_id'     => $cleanMsgId ?: null,
            'mailboxes'              => $mailbox ? [$mailbox] : [],
            'source_references'      => [$sourceRef],
            'folder_scope'           => $folderScope,
            'material_status'        => $materialStatus,
            'file_format'            => $mp3Check['file_format'],
            'file_duration_seconds'  => $mp3Check['duration_seconds'],
            'file_size_bytes'        => $mp3Check['file_size_bytes'],
            'file_storage_disk'      => $mp3Check['disk'],
            'file_storage_path'      => $mp3Check['path'],
            'broadcast_permission'   => $mp3Check['mp3_available'] ? 'pending' : 'unknown',
            'public_links'           => $publicLinks,
            'press_links'            => $pressLinks,
            'attached_images_count'  => (int) ($inventory['attached_photos_count'] ?? 0),
            'linked_images_count'    => (int) ($inventory['linked_photos_count'] ?? 0),
            'post_id'                => $post?->id,
            'ingestion_id'           => $ingestion?->id,
        ]);

        return ['item' => $item, 'created' => true];
    }

    public function validateMp3Bytes(string $bytes, ?string $filename = null): array
    {
        $len = strlen($bytes);
        if ($len < 12) {
            return ['valid' => false, 'format' => 'invalid', 'duration_seconds' => null, 'reason' => 'Archivo demasiado pequeño o vacío para contener audio MP3 real.'];
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WAVE') {
            return ['valid' => false, 'format' => 'wav_rejected', 'duration_seconds' => null, 'reason' => 'Formato WAV rechazado (incluso renombrado como MP3); solo se admite MP3 real.'];
        }
        if ($len < 128) {
            return ['valid' => false, 'format' => 'invalid', 'duration_seconds' => null, 'reason' => 'Archivo demasiado pequeño o vacío para contener audio MP3 real.'];
        }
        if (ord($bytes[0]) === 0xFF && (ord($bytes[1]) & 0xF6) === 0xF0) {
            return ['valid' => false, 'format' => 'aac_rejected', 'duration_seconds' => null, 'reason' => 'Sincronía AAC/ADTS rechazada; no es audio MP3.'];
        }
        if (str_starts_with($bytes, 'fLaC') || str_starts_with($bytes, 'OggS') || substr($bytes, 4, 4) === 'ftyp') {
            return ['valid' => false, 'format' => 'non_mp3_rejected', 'duration_seconds' => null, 'reason' => 'Contenedor de audio distinto de MP3 rechazado.'];
        }

        $tmp = tempnam(sys_get_temp_dir(), '7rr_mp3_');
        if ($tmp === false) {
            return ['valid' => false, 'format' => 'analysis_error', 'duration_seconds' => null, 'reason' => 'No se pudo preparar archivo temporal de análisis.'];
        }

        try {
            file_put_contents($tmp, $bytes);
            $getID3 = new \JamesHeinrich\GetID3\GetID3();
            $info = $getID3->analyze($tmp);
        } catch (\Throwable $e) {
            @unlink($tmp);

            return ['valid' => false, 'format' => 'non_mp3_rejected', 'duration_seconds' => null, 'reason' => 'No fue posible decodificar audio MP3 válido: ' . $e->getMessage()];
        }
        @unlink($tmp);

        $fileFormat = (string) ($info['fileformat'] ?? '');
        $dataFormat = (string) ($info['audio']['dataformat'] ?? '');
        $playtime = (float) ($info['playtime_seconds'] ?? 0.0);
        $bitrate = (int) ($info['audio']['bitrate'] ?? 0);
        $avOffset = (int) ($info['avdataoffset'] ?? 0);
        $avEnd = (int) ($info['avdataend'] ?? 0);

        if ($fileFormat !== 'mp3' || $dataFormat !== 'mp3' || ! empty($info['error']) || $playtime <= 0.0 || $bitrate <= 0 || ($avEnd - $avOffset) < 128) {
            return ['valid' => false, 'format' => 'non_mp3_rejected', 'duration_seconds' => null, 'reason' => 'Sin tramas de audio MP3 decodificables ni duración válida.'];
        }

        if (! $this->verifyMpegFramesIntact($bytes, $avOffset, $avEnd)) {
            return ['valid' => false, 'format' => 'truncated_mp3', 'duration_seconds' => null, 'reason' => 'Archivo MP3 truncado o con trama final incompleta.'];
        }

        return [
            'valid'            => true,
            'format'           => 'mp3',
            'duration_seconds' => max(1, (int) round($playtime)),
            'reason'           => null,
        ];
    }

    protected function verifyMpegFramesIntact(string $bytes, int $startOffset, int $endOffset): bool
    {
        $endOffset = min($endOffset, strlen($bytes));
        $pos = max(0, $startOffset);
        $validFrames = 0;

        $bitrateTable = [
            '3_1' => [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0],
            '2_1' => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160, 0],
        ];
        $sampleRateTable = [
            3 => [44100, 48000, 32000, 0],
            2 => [22050, 24000, 16000, 0],
            0 => [11025, 12000, 8000, 0],
        ];

        while ($pos + 4 <= $endOffset) {
            $b0 = ord($bytes[$pos]);
            $b1 = ord($bytes[$pos + 1]);
            if ($b0 !== 0xFF || ($b1 & 0xE0) !== 0xE0) {
                $pos++;
                continue;
            }
            $b2 = ord($bytes[$pos + 2]);
            $versionBits = ($b1 >> 3) & 0x03;
            $layerBits = ($b1 >> 1) & 0x03;
            $bitrateIdx = ($b2 >> 4) & 0x0F;
            $srIdx = ($b2 >> 2) & 0x03;
            $padding = ($b2 >> 1) & 0x01;

            if ($versionBits === 1 || $layerBits !== 1 || $bitrateIdx === 0 || $bitrateIdx === 15 || $srIdx === 3) {
                $pos++;
                continue;
            }

            $sr = $sampleRateTable[$versionBits][$srIdx] ?? 0;
            $brKey = $versionBits === 3 ? '3_1' : '2_1';
            $kbps = $bitrateTable[$brKey][$bitrateIdx] ?? 0;
            if ($sr <= 0 || $kbps <= 0) {
                $pos++;
                continue;
            }

            $coef = $versionBits === 3 ? 144000 : 72000;
            $frameLen = (int) floor(($coef * $kbps) / $sr) + $padding;
            if ($frameLen < 4) {
                $pos++;
                continue;
            }
            if ($pos + $frameLen > $endOffset) {
                return false;
            }
            $validFrames++;
            $pos += $frameLen;
        }

        return $validFrames >= 1;
    }

    public function resolveUsableContact(?string $senderEmail, ?string $replyToEmail): array
    {
        $replyTo = strtolower(trim((string) $replyToEmail));
        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL) && ! $this->isTechnicalAddress($replyTo)) {
            return ['contact' => $replyTo, 'is_technical' => false];
        }
        $sender = strtolower(trim((string) $senderEmail));
        if ($sender !== '' && filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            $isTech = $this->isTechnicalAddress($sender);

            return ['contact' => $isTech ? null : $sender, 'is_technical' => $isTech];
        }

        return ['contact' => null, 'is_technical' => true];
    }

    public function isTechnicalAddress(string $email): bool
    {
        $lower = strtolower(trim($email));
        foreach (self::TECHNICAL_LOCAL_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return true;
            }
        }
        $domain = Str::after($lower, '@');
        foreach (self::TECHNICAL_DOMAINS as $techDomain) {
            if ($domain === $techDomain || str_ends_with($domain, '.' . $techDomain)) {
                return true;
            }
        }

        return false;
    }

    protected function inspectAudioStatus(array $attachments, ?Post $post, ?ExternalNewsIngestion $ingestion, string $rawBody = ''): array
    {
        $unverifiableReason = null;

        if ($ingestion) {
            $mp3 = PressMaterialLink::query()
                ->where('linkable_type', ExternalNewsIngestion::class)
                ->where('linkable_id', $ingestion->id)
                ->where('status', PressMaterialLink::STATUS_DOWNLOADED_VERIFIED)
                ->where('detected_mime', 'audio/mpeg')
                ->first();
            if ($mp3) {
                $v = $this->verifyStoredMp3Link($mp3);
                if ($v['status'] === 'valid') {
                    return ['mp3_available' => true, 'unverifiable' => false, 'file_format' => 'mp3', 'duration_seconds' => $v['duration_seconds'], 'file_size_bytes' => $mp3->file_size_bytes, 'disk' => $mp3->storage_disk, 'path' => $mp3->storage_path];
                }
                if ($v['status'] === 'unverifiable_transient') {
                    $unverifiableReason = $v['reason'];
                }
            }
        }

        // Atribución desde Post solo cuando la ingesta actual coincide inequívocamente con el Post y su enlace/origen
        if ($post && $ingestion && (int) $ingestion->post_id === (int) $post->id) {
            $linkedCount = ExternalNewsIngestion::query()->where('post_id', $post->id)->count();
            $postLinks = PressMaterialLink::query()
                ->where('linkable_type', Post::class)
                ->where('linkable_id', $post->id)
                ->where('status', PressMaterialLink::STATUS_DOWNLOADED_VERIFIED)
                ->where('detected_mime', 'audio/mpeg')
                ->get();

            foreach ($postLinks as $mp3) {
                $urlMatchesBody = $mp3->source_url && $rawBody !== '' && str_contains($rawBody, $mp3->source_url);
                if ($linkedCount <= 1 || $urlMatchesBody) {
                    $v = $this->verifyStoredMp3Link($mp3);
                    if ($v['status'] === 'valid') {
                        return ['mp3_available' => true, 'unverifiable' => false, 'file_format' => 'mp3', 'duration_seconds' => $v['duration_seconds'], 'file_size_bytes' => $mp3->file_size_bytes, 'disk' => $mp3->storage_disk, 'path' => $mp3->storage_path];
                    }
                    if ($v['status'] === 'unverifiable_transient') {
                        $unverifiableReason = $v['reason'];
                    }
                }
            }
        }

        foreach ($attachments as $att) {
            $name = is_array($att) ? (string) ($att['name'] ?? '') : (method_exists($att, 'getName') ? (string) $att->getName() : '');
            $mime = is_array($att) ? (string) ($att['mime'] ?? '') : (method_exists($att, 'getMimeType') ? (string) $att->getMimeType() : '');
            $bytes = is_array($att) ? (string) ($att['content'] ?? '') : (method_exists($att, 'getContent') ? (string) $att->getContent() : '');
            if (str_contains(strtolower($mime), 'audio') || preg_match('/\.(mp3|wav|aac|flac|ogg|m4a)$/i', $name)) {
                $check = $this->validateMp3Bytes($bytes, $name);
                if ($check['valid']) {
                    return ['mp3_available' => true, 'unverifiable' => false, 'file_format' => 'mp3', 'duration_seconds' => $check['duration_seconds'], 'file_size_bytes' => strlen($bytes), 'disk' => null, 'path' => null];
                }

                return ['mp3_available' => false, 'unverifiable' => false, 'file_format' => $check['format'], 'duration_seconds' => null, 'file_size_bytes' => strlen($bytes), 'disk' => null, 'path' => null];
            }
        }

        if ($unverifiableReason !== null) {
            return ['mp3_available' => false, 'unverifiable' => true, 'reason' => $unverifiableReason, 'file_format' => 'unverifiable_pending', 'duration_seconds' => null, 'file_size_bytes' => null, 'disk' => null, 'path' => null];
        }

        return ['mp3_available' => false, 'unverifiable' => false, 'file_format' => null, 'duration_seconds' => null, 'file_size_bytes' => null, 'disk' => null, 'path' => null];
    }

    /**
     * @return array{status: 'valid'|'invalid'|'unverifiable_transient', duration_seconds: ?int, reason: ?string}
     */
    public function verifyStoredMp3Link(PressMaterialLink $mp3): array
    {
        if (empty($mp3->storage_disk) || empty($mp3->storage_path)) {
            return ['status' => 'invalid', 'duration_seconds' => null, 'reason' => 'Ruta de almacenamiento ausente.'];
        }
        try {
            if (! Storage::disk($mp3->storage_disk)->exists($mp3->storage_path)) {
                return ['status' => 'invalid', 'duration_seconds' => null, 'reason' => 'Archivo MP3 ausente en almacenamiento.'];
            }
            $bytes = Storage::disk($mp3->storage_disk)->get($mp3->storage_path);
            if (! is_string($bytes) || $bytes === '') {
                return ['status' => 'invalid', 'duration_seconds' => null, 'reason' => 'Archivo MP3 vacío o ilegible.'];
            }

            $check = $this->validateMp3Bytes($bytes);
            if (! $check['valid']) {
                return ['status' => 'invalid', 'duration_seconds' => null, 'reason' => $check['reason']];
            }

            return ['status' => 'valid', 'duration_seconds' => $check['duration_seconds'], 'reason' => null];
        } catch (\Throwable $e) {
            return ['status' => 'unverifiable_transient', 'duration_seconds' => null, 'reason' => 'Fallo temporal de lectura: ' . $e->getMessage()];
        }
    }

    protected function extractPressLinks(string $rawBody): array
    {
        preg_match_all('#https?://[^\s"\'<>]+#i', $rawBody, $matches);
        $links = [];
        foreach ($matches[0] ?? [] as $url) {
            $url = rtrim($url, '.,;)');
            if (preg_match('#(?:drive\.google\.com|dropbox\.com|mega\.nz|wetransfer\.com|we\.tl|box\.com|onedrive\.live\.com|1drv\.ms|pcloud\.com|mediafire\.com)#i', $url)) {
                $links[] = $url;
            }
        }

        return array_values(array_unique($links));
    }

    protected function guessArtistFromSubject(string $subject): string
    {
        $clean = trim((string) preg_replace('/^(?:re|fwd?|rv)\s*:\s*/i', '', $subject));
        if (preg_match('/^([^|\-:—]{2,80})\s*[|\-:—]/u', $clean, $m)) {
            return trim($m[1]);
        }

        return Str::limit($clean ?: 'Sin artista identificado', 120, '');
    }

    protected function guessReleaseFromSubject(string $subject): string
    {
        $clean = trim((string) preg_replace('/^(?:re|fwd?|rv)\s*:\s*/i', '', $subject));
        if (preg_match('/[|\-:—]\s*(.+)$/u', $clean, $m)) {
            return Str::limit(trim($m[1]), 160, '');
        }

        return Str::limit($clean ?: 'Sin título identificado', 160, '');
    }

    protected function resolveTargetFolders(mixed $client, bool $includeSpamTrash): array
    {
        $resolved = [];
        $allFolders = $client->getFolders(false);
        $byLower = [];
        foreach ($allFolders as $f) {
            $fullName = (string) ($f->full_name ?? $f->name ?? '');
            $byLower[strtolower($fullName)] = $fullName;
            foreach ($f->children ?? [] as $child) {
                $cf = (string) ($child->full_name ?? $child->name ?? '');
                $byLower[strtolower($cf)] = $cf;
            }
        }

        $resolved[] = ['name' => $byLower['inbox'] ?? 'INBOX', 'scope' => RadioMaterialItem::SCOPE_INBOX_ARCHIVE];
        foreach (['[gmail]/all mail', '[gmail]/todos'] as $archiveCand) {
            if (isset($byLower[$archiveCand])) {
                $resolved[] = ['name' => $byLower[$archiveCand], 'scope' => RadioMaterialItem::SCOPE_INBOX_ARCHIVE];
                break;
            }
        }

        if ($includeSpamTrash) {
            foreach (['[gmail]/spam', 'spam', 'junk'] as $spamCand) {
                if (isset($byLower[$spamCand])) {
                    $resolved[] = ['name' => $byLower[$spamCand], 'scope' => RadioMaterialItem::SCOPE_SPAM_TRASH];
                    break;
                }
            }
            foreach (['[gmail]/trash', '[gmail]/papelera', 'trash'] as $trashCand) {
                if (isset($byLower[$trashCand])) {
                    $resolved[] = ['name' => $byLower[$trashCand], 'scope' => RadioMaterialItem::SCOPE_SPAM_TRASH];
                    break;
                }
            }
        }

        return $resolved;
    }

    protected function extractHeaderOnlyPayloadFromImap(
        string $mailbox,
        string $folderName,
        string $folderScope,
        mixed $msg,
        int $uid,
        bool $wasSeen,
        string $skipReason,
        ?int $msgBytes
    ): array {
        $fromAttr = $this->readImapAttr($msg, 'from', 'getFrom');
        $from = is_object($fromAttr) && method_exists($fromAttr, 'first') ? $fromAttr->first() : ($fromAttr[0] ?? null);
        $replyToAttr = $this->readImapAttr($msg, 'reply_to', 'getReplyTo');
        $replyTo = is_object($replyToAttr) && method_exists($replyToAttr, 'first') ? $replyToAttr->first() : ($replyToAttr[0] ?? null);
        $rawMsgId = $this->extractCleanMessageId($msg);
        $dateAttr = $this->readImapAttr($msg, 'date', 'getDate');
        $dateVal = is_object($dateAttr) && method_exists($dateAttr, 'first') ? $dateAttr->first() : ($dateAttr[0] ?? null);
        $subjAttr = $this->readImapAttr($msg, 'subject', 'getSubject');
        $subjVal = is_object($subjAttr) && method_exists($subjAttr, 'first') ? (string) $subjAttr->first() : (string) ($subjAttr[0] ?? '');

        return [
            'mailbox' => $mailbox,
            'folder' => $folderName,
            'folder_scope' => $folderScope,
            'uid' => $uid,
            'was_seen' => $wasSeen,
            'raw_message_id' => $rawMsgId,
            'subject' => $subjVal,
            'sender_email' => $from?->mail ? (string) $from->mail : '',
            'reply_to_email' => $replyTo?->mail ? (string) $replyTo->mail : '',
            'received_at' => $dateVal ? (string) $dateVal : null,
            'body' => '',
            'attachments' => [],
            'incomplete_header_only' => true,
            'skip_reason' => $skipReason,
            'message_size_bytes' => $msgBytes,
        ];
    }

    protected function extractPayloadFromImap(string $mailbox, string $folderName, string $folderScope, mixed $msg, int $uid, bool $wasSeen): array
    {
        $htmlBody = method_exists($msg, 'getHTMLBody') ? (string) $msg->getHTMLBody() : '';
        $textBody = method_exists($msg, 'getTextBody') ? (string) $msg->getTextBody() : '';
        $fromAttr = $this->readImapAttr($msg, 'from', 'getFrom');
        $from = is_object($fromAttr) && method_exists($fromAttr, 'first') ? $fromAttr->first() : ($fromAttr[0] ?? null);
        $replyToAttr = $this->readImapAttr($msg, 'reply_to', 'getReplyTo');
        $replyTo = is_object($replyToAttr) && method_exists($replyToAttr, 'first') ? $replyToAttr->first() : ($replyToAttr[0] ?? null);
        $rawMsgId = $this->extractCleanMessageId($msg);
        $dateAttr = $this->readImapAttr($msg, 'date', 'getDate');
        $dateVal = is_object($dateAttr) && method_exists($dateAttr, 'first') ? $dateAttr->first() : ($dateAttr[0] ?? null);
        $subjAttr = $this->readImapAttr($msg, 'subject', 'getSubject');
        $subjVal = is_object($subjAttr) && method_exists($subjAttr, 'first') ? (string) $subjAttr->first() : (string) ($subjAttr[0] ?? '');

        return [
            'mailbox'        => $mailbox,
            'folder'         => $folderName,
            'folder_scope'   => $folderScope,
            'uid'            => $uid,
            'was_seen'       => $wasSeen,
            'raw_message_id' => $rawMsgId,
            'subject'        => $subjVal,
            'sender_email'   => $from?->mail ? (string) $from->mail : '',
            'reply_to_email' => $replyTo?->mail ? (string) $replyTo->mail : '',
            'received_at'    => $dateVal ? (string) $dateVal : null,
            'in_reply_to'    => ($irt = $this->readImapAttr($msg, 'in_reply_to', 'getInReplyTo')) ? (string) $irt : null,
            'references'     => ($refs = $this->readImapAttr($msg, 'references', 'getReferences')) ? (string) $refs : null,
            'body'           => trim($htmlBody) !== '' ? $htmlBody : $textBody,
            'attachments'    => method_exists($msg, 'getAttachments') ? array_map(fn ($a) => is_array($a) ? $a : ['name' => method_exists($a, 'getName') ? (string) $a->getName() : '', 'mime' => method_exists($a, 'getMimeType') ? (string) $a->getMimeType() : '', 'content' => method_exists($a, 'getContent') ? (string) $a->getContent() : ''], $msg->getAttachments()->all()) : [],
        ];
    }

    protected function loadState(string $relPath = self::STATE_PATH): array
    {
        $path = storage_path($relPath);
        if (! is_file($path)) { return ['folders' => []]; }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : ['folders' => []];
    }

    protected function saveState(array $state, string $relPath = self::STATE_PATH): void
    {
        $path = storage_path($relPath);
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}

