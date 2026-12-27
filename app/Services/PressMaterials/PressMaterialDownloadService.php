<?php

declare(strict_types=1);

namespace App\Services\PressMaterials;

use App\Models\PressMaterialLink;
use App\Services\EditorialImageService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;

class PressMaterialDownloadService
{
    private const MAX_FOLDER_HTML_PROBE_BYTES = 524288; // 512 KB
    private const STREAM_CHUNK_BYTES = 65536;          // 64 KB

    /** Detection catalogue; audio acceptance is restricted separately to MP3.
     * @var array<string, array<int, string>>
     */
    private const KNOWN_MIME_MAP = [
        'mp3' => ['audio/mpeg', 'audio/mp3'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        'flac' => ['audio/flac', 'audio/x-flac'],
        'ogg' => ['audio/ogg', 'application/ogg'],
        'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
        'aac' => ['audio/aac', 'audio/x-aac'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
        'rar' => ['application/x-rar-compressed', 'application/vnd.rar', 'application/x-rar'],
        '7z' => ['application/x-7z-compressed'],
        'txt' => ['text/plain'],
    ];

    public function __construct(
        protected EditorialImageService $editorialImageService,
        protected PressMaterialDnsResolver $dnsResolver,
    ) {}

    /**
     * Comprueba que el almacenamiento privado R2 esté configurado y verificado sin exposición pública.
     * Nunca realiza fallback silencioso a almacenamiento público o local.
     *
     * @return array{ready: bool, disk: string, prefix: string, reason: ?string}
     */
    public function checkPrivateStorageReadiness(): array
    {
        $diskName = (string) config('services.press_materials.storage_disk', 'r2_private');
        $prefix = trim((string) config('services.press_materials.storage_prefix', 'prensa/materiales'), '/');
        if ($prefix === '') {
            $prefix = 'prensa/materiales';
        }

        if ($diskName !== 'r2_private') {
            return [
                'ready' => false,
                'disk' => $diskName,
                'prefix' => $prefix,
                'reason' => 'El disco de material de prensa debe apuntar exclusivamente a r2_private (sin fallback público ni local).',
            ];
        }

        if (! (bool) config('services.press_materials.private_bucket_verified', false)) {
            return [
                'ready' => false,
                'disk' => 'r2_private',
                'prefix' => $prefix,
                'reason' => 'Pendiente confirmar en Cloudflare que el bucket privado R2 no tiene r2.dev ni dominios personalizados públicos (PRESS_MATERIALS_PRIVATE_BUCKET_VERIFIED=false).',
            ];
        }

        $privateDisk = (array) config('filesystems.disks.r2_private', []);
        $publicBucket = trim((string) config('filesystems.disks.r2.bucket', ''));
        $privateBucket = trim((string) ($privateDisk['bucket'] ?? ''));

        if ($privateBucket === ''
            || empty($privateDisk['key'])
            || empty($privateDisk['secret'])
            || empty($privateDisk['endpoint'])) {
            return [
                'ready' => false,
                'disk' => 'r2_private',
                'prefix' => $prefix,
                'reason' => 'Falta configurar el bucket privado R2 (R2_PRIVATE_BUCKET, endpoint o credenciales).',
            ];
        }

        if (! empty($privateDisk['url'])) {
            return [
                'ready' => false,
                'disk' => 'r2_private',
                'prefix' => $prefix,
                'reason' => 'El disco r2_private no puede definir URL pública.',
            ];
        }

        if ($publicBucket !== '' && $privateBucket === $publicBucket) {
            return [
                'ready' => false,
                'disk' => 'r2_private',
                'prefix' => $prefix,
                'reason' => 'El bucket privado R2 debe ser distinto del bucket público de medios.',
            ];
        }

        return [
            'ready' => true,
            'disk' => 'r2_private',
            'prefix' => $prefix,
            'reason' => null,
        ];
    }

    /**
     * Procesa un lote acotado de enlaces elegibles (sin bloque histórico masivo ni IA).
     *
     * @return array<string, mixed>
     */
    public function processBatch(?int $limit = null, bool $force = false, bool $dryRun = false): array
    {
        if (! $force && ! config('services.press_materials.enabled', false)) {
            return [
                'status' => 'disabled',
                'processed' => 0,
                'downloaded' => 0,
                'retry_scheduled' => 0,
                'attention_required' => 0,
                'dry_run' => $dryRun,
            ];
        }

        if (! $dryRun) {
            $storageCheck = $this->checkPrivateStorageReadiness();
            if (! $storageCheck['ready']) {
                return [
                    'status' => 'storage_not_ready',
                    'reason' => $storageCheck['reason'],
                    'processed' => 0,
                    'downloaded' => 0,
                    'retry_scheduled' => 0,
                    'attention_required' => 0,
                    'dry_run' => false,
                ];
            }
        }

        $batchLimit = max(1, min(25, (int) ($limit ?? config('services.press_materials.batch_limit', 10))));

        $candidates = PressMaterialLink::query()
            ->where('provider_capability', PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD)
            ->where('requires_manual_selection', false)
            ->whereIn('status', [PressMaterialLink::STATUS_PENDING, PressMaterialLink::STATUS_TEMPORARY_FAILURE])
            ->whereColumn('attempts', '<', 'max_attempts')
            ->where(static function ($q): void {
                $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now());
            })
            ->orderBy('id')
            ->limit($batchLimit)
            ->get();

        $summary = [
            'status' => 'ok',
            'processed' => 0,
            'downloaded' => 0,
            'retry_scheduled' => 0,
            'attention_required' => 0,
            'dry_run' => $dryRun,
            'results' => [],
        ];

        foreach ($candidates as $link) {
            $res = $this->processLink($link, force: $force, dryRun: $dryRun);
            $summary['processed']++;
            $summary['results'][] = [
                'id' => $link->id,
                'provider' => $link->provider,
                'status' => $res['status'],
                'reason' => $res['reason'],
            ];

            if ($res['status'] === PressMaterialLink::STATUS_DOWNLOADED_VERIFIED) {
                $summary['downloaded']++;
            } elseif ($res['status'] === PressMaterialLink::STATUS_TEMPORARY_FAILURE) {
                $summary['retry_scheduled']++;
            } elseif ($link->fresh()?->isAttentionRequired()) {
                $summary['attention_required']++;
            }
        }

        return $summary;
    }

    /**
     * Evalúa y descarga de forma privada y segura un enlace elegible hacia R2 privado.
     * Nunca ejecuta archivos, nunca extrae comprimidos, nunca asigna permiso de emisión ni publica fichas.
     *
     * @return array{status: string, reason: string}
     */
    public function processLink(PressMaterialLink $link, bool $force = false, bool $dryRun = false): array
    {
        if (! $force && ! config('services.press_materials.enabled', false)) {
            return ['status' => (string) $link->status, 'reason' => 'Descarga automática de material de prensa desactivada.'];
        }

        if ($link->provider_capability !== PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD) {
            $link->status = PressMaterialLink::STATUS_INTEGRATION_PENDING;
            $link->last_result_reason = $this->sanitizeSafeReason($link->last_result_reason ?: 'Servicio reconocido sin descarga automática declarada.');
            if (! $dryRun) {
                $link->save();
            }

            return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
        }

        if ($link->requires_manual_selection || $link->resource_kind === PressMaterialLink::RESOURCE_FOLDER) {
            $link->status = PressMaterialLink::STATUS_PENDING;
            $link->requires_manual_selection = true;
            $link->last_result_reason = $this->sanitizeSafeReason($link->last_result_reason ?: 'Carpeta con múltiples archivos o lanzamientos; pendiente de selección manual.');
            if (! $dryRun) {
                $link->save();
            }

            return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
        }

        if ($link->expires_at !== null && $link->expires_at->isPast()) {
            $link->status = PressMaterialLink::STATUS_EXPIRED;
            $link->last_result_reason = 'El plazo de descarga indicado para este enlace ha caducado.';
            if (! $dryRun) {
                $link->save();
            }

            return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
        }

        $rawUrl = trim((string) $link->encrypted_url);
        if ($rawUrl === '') {
            $link->status = PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE;
            $link->last_result_reason = 'No hay URL válida registrada para procesar.';
            if (! $dryRun) {
                $link->save();
            }

            return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
        }

        $downloadUrl = $this->resolveDirectDownloadUrl($rawUrl, (string) $link->provider);
        if ($downloadUrl === null) {
            $link->status = PressMaterialLink::STATUS_PENDING;
            $link->requires_manual_selection = true;
            $link->last_result_reason = 'No se pudo derivar un archivo individual seguro; requiere revisión manual.';
            if (! $dryRun) {
                $link->save();
            }

            return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
        }

        if ($dryRun) {
            return ['status' => 'dry_run', 'reason' => 'Simulación sin descarga HTTP para ' . $link->redacted_url];
        }

        $storageCheck = $this->checkPrivateStorageReadiness();
        if (! $storageCheck['ready']) {
            $reason = $this->sanitizeSafeReason((string) $storageCheck['reason']);
            $link->last_result_reason = $reason;
            $link->save();

            return ['status' => (string) $link->status, 'reason' => $reason];
        }

        $maxBytes = max(512, (int) config('services.press_materials.max_file_size_bytes', 62914520));

        try {
            $tempPath = $this->createPrivateTempFilePath();
        } catch (PressMaterialTempStorageException $e) {
            Log::warning('PressMaterialDownloadService: directorio o archivo temporal privado no disponible.', [
                'link_id' => $link->id,
                'provider' => $link->provider,
                'exception' => $e::class,
            ]);

            $link->attempts = (int) $link->attempts + 1;
            $link->last_attempt_at = now();
            $link->status = PressMaterialLink::STATUS_TEMPORARY_FAILURE;
            $link->next_retry_at = $link->attempts < $link->max_attempts
                ? now()->addSeconds(EditorialImageService::computeBackoffSeconds($link->attempts))
                : null;
            $link->last_result_reason = 'No se pudo preparar el archivo temporal privado escribible; se programó reintento automático.';
            $link->save();

            return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
        }

        try {
            $fetch = $this->streamWithSafePinnedRedirects($downloadUrl, $tempPath, $maxBytes, (int) $link->id, (string) $link->provider);

            $link->attempts = (int) $link->attempts + 1;
            $link->last_attempt_at = now();
            $link->last_http_status = $fetch['http_status'];

            if (! $fetch['ok']) {
                return $this->applyFetchFailure($link, $fetch);
            }

            $actualBytes = (int) ($fetch['bytes'] ?? 0);
            if ($actualBytes === 0 || ! is_file($tempPath)) {
                $link->status = PressMaterialLink::STATUS_TEMPORARY_FAILURE;
                $link->next_retry_at = $link->attempts < $link->max_attempts
                    ? now()->addSeconds(EditorialImageService::computeBackoffSeconds($link->attempts))
                    : null;
                $link->last_result_reason = 'El servidor devolvió una respuesta vacía (0 bytes).';
                $link->save();

                return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
            }

            if ($actualBytes > $maxBytes) {
                $link->status = PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE;
                $link->next_retry_at = null;
                $link->last_result_reason = $this->formatOversizeReason($actualBytes, $maxBytes);
                $link->save();

                return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
            }

            $headSample = $this->readHeadSample($tempPath, self::MAX_FOLDER_HTML_PROBE_BYTES);
            if ($this->looksLikeHtmlOrXml($headSample, (string) ($fetch['content_type'] ?? ''))) {
                return $this->handleHtmlResponse($link, $headSample);
            }

            $contentCheck = $this->validateTempBinaryFile(
                $tempPath,
                $headSample,
                (string) ($fetch['content_type'] ?? ''),
                (string) ($fetch['filename'] ?? ''),
                (string) ($fetch['final_url'] ?? $downloadUrl)
            );

            if (! $contentCheck['valid']) {
                $link->status = PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE;
                $link->next_retry_at = null;
                $link->last_result_reason = $this->sanitizeSafeReason((string) $contentCheck['reason']);
                $link->save();

                return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
            }

            $sha256 = (string) hash_file('sha256', $tempPath);
            $ext = (string) $contentCheck['extension'];
            $mime = (string) $contentCheck['mime'];
            $safeOwner = Str::slug(class_basename((string) $link->linkable_type)) ?: 'delivery';
            $dateSegment = now('Europe/Madrid')->format('Y/m');
            $storagePath = sprintf(
                '%s/%s/%s-%d/link-%d-%s.%s',
                $storageCheck['prefix'],
                $dateSegment,
                $safeOwner,
                (int) $link->linkable_id,
                (int) $link->id,
                substr($sha256, 0, 16),
                $ext
            );

            $diskName = $storageCheck['disk'];
            $disk = Storage::disk($diskName);
            $writeOk = false;
            $readStream = fopen($tempPath, 'rb');

            try {
                if (! is_resource($readStream)) {
                    throw new \RuntimeException('private_temp_open_failed');
                }

                $putOk = $disk->put($storagePath, $readStream, [
                    'visibility' => 'private',
                    'ContentType' => $mime,
                ]);
                if ($putOk !== true) {
                    throw new \RuntimeException('private_storage_put_false');
                }

                if (! $disk->exists($storagePath) || (int) $disk->size($storagePath) !== $actualBytes) {
                    throw new \RuntimeException('private_storage_verify_failed');
                }

                $writeOk = true;
            } catch (\Throwable $e) {
                try {
                    if ($disk->exists($storagePath)) {
                        $disk->delete($storagePath);
                    }
                } catch (\Throwable) {
                }

                Log::warning('PressMaterialDownloadService: fallo duradero al escribir o verificar en R2 privado.', [
                    'link_id' => $link->id,
                    'provider' => $link->provider,
                    'disk' => $diskName,
                    'exception' => $e::class,
                ]);

                $link->status = PressMaterialLink::STATUS_TEMPORARY_FAILURE;
                $link->storage_disk = null;
                $link->storage_path = null;
                $link->original_filename = null;
                $link->detected_mime = null;
                $link->file_size_bytes = null;
                $link->file_sha256 = null;
                $link->downloaded_at = null;
                $link->next_retry_at = $link->attempts < $link->max_attempts
                    ? now()->addSeconds(EditorialImageService::computeBackoffSeconds($link->attempts))
                    : null;
                $link->last_result_reason = 'Error temporal al guardar o verificar el archivo en R2 privado; se programó reintento automático.';
                $link->save();

                return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
            } finally {
                if (is_resource($readStream)) {
                    fclose($readStream);
                }
            }

            if ($writeOk) {
                $link->status = PressMaterialLink::STATUS_DOWNLOADED_VERIFIED;
                $link->storage_disk = $diskName;
                $link->storage_path = $storagePath;
                $link->original_filename = $contentCheck['filename'];
                $link->detected_mime = $mime;
                $link->file_size_bytes = $actualBytes;
                $link->file_sha256 = $sha256;
                $link->downloaded_at = now();
                $link->next_retry_at = null;
                $link->last_result_reason = sprintf(
                    'Archivo guardado y comprobado en R2 privado (%s, %s).',
                    $mime,
                    number_format($actualBytes / 1024, 1) . ' KB'
                );
                $link->save();
            }

            return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
        } finally {
            if (is_string($tempPath) && $tempPath !== '' && file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Valida esquema, ausencia de credenciales embebidas e IPs públicas una sola vez por salto,
     * devolviendo la IP pública concreta que se fijará con CURLOPT_RESOLVE.
     *
     * @return array{valid: bool, resolved_ip: ?string, host: string, port: int, error: ?string}
     */
    public function validateSafePublicTarget(string $url): array
    {
        $parsed = parse_url(trim($url));
        if (! is_array($parsed)) {
            return ['valid' => false, 'resolved_ip' => null, 'host' => '', 'port' => 443, 'error' => 'URL malformada'];
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return ['valid' => false, 'resolved_ip' => null, 'host' => '', 'port' => 443, 'error' => "esquema no permitido ({$scheme})"];
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return ['valid' => false, 'resolved_ip' => null, 'host' => '', 'port' => 443, 'error' => 'credenciales embebidas no permitidas'];
        }

        $host = strtolower(trim((string) ($parsed['host'] ?? ''), '[] '));
        $port = (int) ($parsed['port'] ?? ($scheme === 'https' ? 443 : 80));

        if ($host === '') {
            return ['valid' => false, 'resolved_ip' => null, 'host' => '', 'port' => $port, 'error' => 'host vacío'];
        }

        if ($host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.arpa')) {
            return ['valid' => false, 'resolved_ip' => null, 'host' => $host, 'port' => $port, 'error' => 'host interno rechazado'];
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (! $this->editorialImageService->isPublicIpAddress($host)) {
                return ['valid' => false, 'resolved_ip' => null, 'host' => $host, 'port' => $port, 'error' => 'IP privada o reservada rechazada'];
            }

            return ['valid' => true, 'resolved_ip' => $host, 'host' => $host, 'port' => $port, 'error' => null];
        }

        $ips = $this->dnsResolver->resolve($host);
        if ($ips === []) {
            return ['valid' => false, 'resolved_ip' => null, 'host' => $host, 'port' => $port, 'error' => 'no se pudo resolver DNS público del proveedor'];
        }

        foreach ($ips as $ip) {
            if (! $this->editorialImageService->isPublicIpAddress($ip)) {
                return ['valid' => false, 'resolved_ip' => null, 'host' => $host, 'port' => $port, 'error' => 'resolución DNS hacia red privada bloqueada'];
            }
        }

        return [
            'valid' => true,
            'resolved_ip' => $ips[0],
            'host' => $host,
            'port' => $port,
            'error' => null,
        ];
    }

    /**
     * Construye las opciones de transporte para cURL con IP pública fijada y verificación TLS.
     * Nunca habilita `stream => true` para evitar que Guzzle seleccione StreamHandler.
     *
     * @return array<string, mixed>
     */
    public function buildPinnedRequestOptions(
        string $host,
        int $port,
        string $pinnedIp,
        int $maxBytes,
        int $timeout,
        callable $onOversize,
    ): array {
        $curlPinIp = str_contains($pinnedIp, ':') ? "[{$pinnedIp}]" : $pinnedIp;

        return [
            'allow_redirects' => false,
            'verify' => true,
            'proxy' => '',
            'timeout' => $timeout,
            'connect_timeout' => 10,
            'on_headers' => static function (ResponseInterface $psrResponse) use ($maxBytes, $onOversize): void {
                $contentLengthHeader = $psrResponse->getHeaderLine('Content-Length');
                if ($contentLengthHeader !== '' && ctype_digit($contentLengthHeader) && (int) $contentLengthHeader > $maxBytes) {
                    $onOversize();

                    throw new PressMaterialOversizeException((int) $contentLengthHeader, $maxBytes);
                }
            },
            'curl' => [
                CURLOPT_RESOLVE => ["{$host}:{$port}:{$curlPinIp}"],
            ],
        ];
    }

    /**
     * Construye una petición HTTP respaldada explícitamente por PressMaterialCurlHandler (CurlHandler).
     */
    public function buildPinnedCurlRequest(
        PressMaterialCurlHandler $handler,
        string $host,
        int $port,
        string $pinnedIp,
        int $maxBytes,
        int $timeout,
        callable $onOversize,
    ): PendingRequest {
        return Http::setHandler($handler)
            ->withHeaders([
                'User-Agent' => EditorialImageService::USER_AGENT,
                'Accept' => '*/*',
            ])
            ->withOptions($this->buildPinnedRequestOptions(
                $host,
                $port,
                $pinnedIp,
                $maxBytes,
                $timeout,
                $onOversize,
            ));
    }

    /**
     * Transfiere de forma progresiva hacia un archivo temporal privado, fijando la IP pública en
     * cada salto HTTP con CURLOPT_RESOLVE sobre cURL real y abortando inmediatamente si supera maxBytes.
     *
     * @return array{
     *     ok: bool,
     *     failure_kind: ?string,
     *     http_status: ?int,
     *     retry_after_seconds: ?int,
     *     reason: string,
     *     bytes: int,
     *     content_type: ?string,
     *     filename: ?string,
     *     final_url: string
     * }
     */
    private function streamWithSafePinnedRedirects(
        string $initialUrl,
        string $tempPath,
        int $maxBytes,
        int $linkId,
        string $provider
    ): array {
        if (! extension_loaded('curl') || ! defined('CURLOPT_RESOLVE')) {
            return [
                'ok' => false,
                'failure_kind' => 'temporary',
                'http_status' => null,
                'retry_after_seconds' => null,
                'reason' => 'El entorno HTTP no soporta fijación de IP pública (CURLOPT_RESOLVE); conexión bloqueada por seguridad.',
                'bytes' => 0,
                'content_type' => null,
                'filename' => null,
                'final_url' => $initialUrl,
            ];
        }

        $maxRedirects = max(1, (int) config('services.press_materials.max_redirects', 5));
        $timeout = max(5, (int) config('services.press_materials.timeout_seconds', 30));

        $currentUrl = $initialUrl;
        $hops = 0;

        while ($hops <= $maxRedirects) {
            $ssrfCheck = $this->validateSafePublicTarget($currentUrl);
            if (! $ssrfCheck['valid'] || empty($ssrfCheck['resolved_ip'])) {
                Log::warning('PressMaterialDownloadService: destino bloqueado por política SSRF/DNS.', [
                    'link_id' => $linkId,
                    'provider' => $provider,
                    'hop' => $hops,
                    'reason' => $ssrfCheck['error'],
                ]);

                return [
                    'ok' => false,
                    'failure_kind' => 'rejected',
                    'http_status' => null,
                    'retry_after_seconds' => null,
                    'reason' => 'Destino o redirección bloqueados por seguridad de red interna (' . ($ssrfCheck['error'] ?? 'destino inválido') . ').',
                    'bytes' => 0,
                    'content_type' => null,
                    'filename' => null,
                    'final_url' => $currentUrl,
                ];
            }

            $pinnedIp = (string) $ssrfCheck['resolved_ip'];
            $host = (string) $ssrfCheck['host'];
            $port = (int) $ssrfCheck['port'];
            $abortedOversize = false;
            $onOversize = static function () use (&$abortedOversize): void {
                $abortedOversize = true;
            };

            $curlHandler = new PressMaterialCurlHandler($tempPath, $maxBytes, $onOversize);

            try {
                $response = $this->buildPinnedCurlRequest(
                    $curlHandler,
                    $host,
                    $port,
                    $pinnedIp,
                    $maxBytes,
                    $timeout,
                    $onOversize,
                )->get($currentUrl);
            } catch (\Throwable $e) {
                $curlHandler->closeStream();

                if ($abortedOversize || $curlHandler->hasExceededLimit() || $e instanceof PressMaterialOversizeException) {
                    return [
                        'ok' => false,
                        'failure_kind' => 'rejected',
                        'http_status' => null,
                        'retry_after_seconds' => null,
                        'reason' => 'Archivo rechazado por tamaño excesivo al superar el límite permitido durante la descarga progresiva.',
                        'bytes' => 0,
                        'content_type' => null,
                        'filename' => null,
                        'final_url' => $currentUrl,
                    ];
                }

                Log::warning('PressMaterialDownloadService: error temporal de transporte HTTP.', [
                    'link_id' => $linkId,
                    'provider' => $provider,
                    'hop' => $hops,
                    'exception' => $e::class,
                ]);

                return [
                    'ok' => false,
                    'failure_kind' => 'temporary',
                    'http_status' => null,
                    'retry_after_seconds' => null,
                    'reason' => 'Fallo temporal de conexión o tiempo de espera agotado al contactar el proveedor.',
                    'bytes' => 0,
                    'content_type' => null,
                    'filename' => null,
                    'final_url' => $currentUrl,
                ];
            } finally {
                $curlHandler->closeStream();
            }

            $status = $response->status();

            if ($status >= 300 && $status < 400) {
                $location = trim((string) $response->header('Location'));
                if ($location === '') {
                    return [
                        'ok' => false,
                        'failure_kind' => 'temporary',
                        'http_status' => $status,
                        'retry_after_seconds' => null,
                        'reason' => "Redirección HTTP {$status} sin cabecera Location.",
                        'bytes' => 0,
                        'content_type' => null,
                        'filename' => null,
                        'final_url' => $currentUrl,
                    ];
                }

                $currentUrl = $this->resolveRelativeRedirect($currentUrl, $location);
                $hops++;
                continue;
            }

            if (in_array($status, [401, 403], true)) {
                return [
                    'ok' => false,
                    'failure_kind' => 'auth',
                    'http_status' => $status,
                    'retry_after_seconds' => null,
                    'reason' => "El proveedor exige autorización, permiso o contraseña (HTTP {$status}).",
                    'bytes' => 0,
                    'content_type' => null,
                    'filename' => null,
                    'final_url' => $currentUrl,
                ];
            }

            if (in_array($status, [404, 410, 451], true)) {
                return [
                    'ok' => false,
                    'failure_kind' => 'expired',
                    'http_status' => $status,
                    'retry_after_seconds' => null,
                    'reason' => "Enlace no disponible o caducado en el proveedor (HTTP {$status}).",
                    'bytes' => 0,
                    'content_type' => null,
                    'filename' => null,
                    'final_url' => $currentUrl,
                ];
            }

            if ($status === 429 || $status >= 500 || $status === 408) {
                return [
                    'ok' => false,
                    'failure_kind' => 'temporary',
                    'http_status' => $status,
                    'retry_after_seconds' => EditorialImageService::parseRetryAfterSeconds($response->header('Retry-After')),
                    'reason' => "Error temporal del proveedor (HTTP {$status}); se programó reintento automático.",
                    'bytes' => 0,
                    'content_type' => null,
                    'filename' => null,
                    'final_url' => $currentUrl,
                ];
            }

            if (! $response->successful()) {
                return [
                    'ok' => false,
                    'failure_kind' => 'rejected',
                    'http_status' => $status,
                    'retry_after_seconds' => null,
                    'reason' => "Respuesta HTTP {$status} no descargable.",
                    'bytes' => 0,
                    'content_type' => null,
                    'filename' => null,
                    'final_url' => $currentUrl,
                ];
            }

            $contentLengthHeader = $response->header('Content-Length');
            if ($contentLengthHeader !== null && ctype_digit((string) $contentLengthHeader) && (int) $contentLengthHeader > $maxBytes) {
                try {
                    $response->toPsrResponse()->getBody()->close();
                } catch (\Throwable) {
                }

                return [
                    'ok' => false,
                    'failure_kind' => 'rejected',
                    'http_status' => $status,
                    'retry_after_seconds' => null,
                    'reason' => $this->formatOversizeReason((int) $contentLengthHeader, $maxBytes),
                    'bytes' => 0,
                    'content_type' => null,
                    'filename' => null,
                    'final_url' => $currentUrl,
                ];
            }

            $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
            $disposition = (string) $response->header('Content-Disposition');
            $filename = $this->extractFilenameFromHeaders($disposition, $currentUrl);

            if ($curlHandler->didInvokeCurl()) {
                $writtenBytes = $curlHandler->bytesWritten();
                if ($curlHandler->hasExceededLimit() || $writtenBytes > $maxBytes) {
                    return [
                        'ok' => false,
                        'failure_kind' => 'rejected',
                        'http_status' => $status,
                        'retry_after_seconds' => null,
                        'reason' => $this->formatOversizeReason($writtenBytes, $maxBytes),
                        'bytes' => 0,
                        'content_type' => null,
                        'filename' => null,
                        'final_url' => $currentUrl,
                    ];
                }
            } else {
                $psrBody = $response->toPsrResponse()->getBody();
                $writtenBytes = 0;
                $tempHandle = @fopen($tempPath, 'w+b');
                if (! is_resource($tempHandle)) {
                    try {
                        $psrBody->close();
                    } catch (\Throwable) {
                    }

                    return [
                        'ok' => false,
                        'failure_kind' => 'temporary',
                        'http_status' => $status,
                        'retry_after_seconds' => null,
                        'reason' => 'No se pudo inicializar el archivo temporal privado para la descarga.',
                        'bytes' => 0,
                        'content_type' => null,
                        'filename' => null,
                        'final_url' => $currentUrl,
                    ];
                }

                try {
                    if ($psrBody->isSeekable()) {
                        $psrBody->rewind();
                    }

                    while (! $psrBody->eof()) {
                        $chunk = $psrBody->read(self::STREAM_CHUNK_BYTES);
                        if ($chunk === '') {
                            if ($psrBody->eof()) {
                                break;
                            }
                            continue;
                        }

                        $writtenBytes += strlen($chunk);
                        if ($writtenBytes > $maxBytes) {
                            return [
                                'ok' => false,
                                'failure_kind' => 'rejected',
                                'http_status' => $status,
                                'retry_after_seconds' => null,
                                'reason' => $this->formatOversizeReason($writtenBytes, $maxBytes),
                                'bytes' => 0,
                                'content_type' => null,
                                'filename' => null,
                                'final_url' => $currentUrl,
                            ];
                        }

                        $writtenNow = fwrite($tempHandle, $chunk);
                        if ($writtenNow === false) {
                            throw new \RuntimeException('temp_write_failed');
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('PressMaterialDownloadService: interrupción leyendo flujo HTTP.', [
                        'link_id' => $linkId,
                        'provider' => $provider,
                        'hop' => $hops,
                        'exception' => $e::class,
                    ]);

                    return [
                        'ok' => false,
                        'failure_kind' => 'temporary',
                        'http_status' => $status,
                        'retry_after_seconds' => null,
                        'reason' => 'Fallo temporal leyendo el flujo de descarga del proveedor.',
                        'bytes' => 0,
                        'content_type' => null,
                        'filename' => null,
                        'final_url' => $currentUrl,
                    ];
                } finally {
                    fclose($tempHandle);
                }
            }

            return [
                'ok' => true,
                'failure_kind' => null,
                'http_status' => $status,
                'retry_after_seconds' => null,
                'reason' => 'OK',
                'bytes' => $writtenBytes,
                'content_type' => $contentType,
                'filename' => $filename,
                'final_url' => $currentUrl,
            ];
        }

        return [
            'ok' => false,
            'failure_kind' => 'rejected',
            'http_status' => null,
            'retry_after_seconds' => null,
            'reason' => "Se superó el límite de {$maxRedirects} redirecciones sin alcanzar archivo válido.",
            'bytes' => 0,
            'content_type' => null,
            'filename' => null,
            'final_url' => $currentUrl,
        ];
    }

    private function resolvePrivateTempDir(): string
    {
        $configured = config('services.press_materials.temp_dir');
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), "\\/");
        }

        return storage_path('app/private/tmp');
    }

    private function createPrivateTempFilePath(): string
    {
        $tmpDir = $this->resolvePrivateTempDir();

        if (! is_dir($tmpDir)) {
            if (file_exists($tmpDir) || is_link($tmpDir)) {
                throw new PressMaterialTempStorageException('La ruta temporal privada no es un directorio.');
            }

            if (! @mkdir($tmpDir, 0700, true) && ! is_dir($tmpDir)) {
                throw new PressMaterialTempStorageException('No se pudo crear el directorio temporal privado.');
            }
        }

        if (! is_dir($tmpDir) || ! is_writable($tmpDir)) {
            throw new PressMaterialTempStorageException('El directorio temporal privado no es escribible.');
        }

        $realTmpDir = realpath($tmpDir);
        if ($realTmpDir === false) {
            throw new PressMaterialTempStorageException('No se pudo resolver la ruta real del directorio temporal privado.');
        }

        $baseDirPrefix = rtrim($realTmpDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $candidate = $baseDirPrefix . 'pml_' . bin2hex(random_bytes(16)) . '.tmp';
            $handle = @fopen($candidate, 'xb');
            if (is_resource($handle)) {
                fclose($handle);
                @chmod($candidate, 0600);

                $realCandidate = realpath($candidate);
                if ($realCandidate === false || ! str_starts_with($realCandidate, $baseDirPrefix)) {
                    @unlink($candidate);
                    throw new PressMaterialTempStorageException('El archivo temporal quedó fuera del directorio privado.');
                }

                return $realCandidate;
            }
        }

        throw new PressMaterialTempStorageException('No se pudo crear archivo temporal exclusivo dentro del directorio privado.');
    }

    private function readHeadSample(string $tempPath, int $bytes): string
    {
        $handle = fopen($tempPath, 'rb');
        if (! is_resource($handle)) {
            return '';
        }

        try {
            $data = fread($handle, $bytes);

            return is_string($data) ? $data : '';
        } finally {
            fclose($handle);
        }
    }

    private function resolveDirectDownloadUrl(string $rawUrl, string $provider): ?string
    {
        $parsed = parse_url($rawUrl);
        if (! is_array($parsed)) {
            return null;
        }

        if ($provider === 'dropbox') {
            $path = (string) ($parsed['path'] ?? '');
            if ((str_contains(strtolower($path), '/scl/fo/') && ! PressMaterialProviderRegistry::isDropboxSharedFolderFileUrl($rawUrl))
                || str_starts_with(strtolower($path), '/sh/')) {
                return null;
            }

            parse_str((string) ($parsed['query'] ?? ''), $q);
            $q['dl'] = '1';
            $parsed['query'] = http_build_query($q);

            return $this->rebuildUrl($parsed);
        }

        if ($provider === 'google_drive') {
            $host = strtolower((string) ($parsed['host'] ?? ''));
            $path = (string) ($parsed['path'] ?? '');

            if (str_contains(strtolower($path), '/folders/')) {
                return null;
            }

            if ($host === 'drive.usercontent.google.com') {
                return $rawUrl;
            }

            if (preg_match('#/file/d/([a-zA-Z0-9_-]+)#', $path, $m)) {
                return 'https://drive.google.com/uc?export=download&id=' . $m[1];
            }

            parse_str((string) ($parsed['query'] ?? ''), $q);
            if (! empty($q['id']) && preg_match('/^[a-zA-Z0-9_-]+$/', (string) $q['id'])) {
                return 'https://drive.google.com/uc?export=download&id=' . $q['id'];
            }

            return null;
        }

        return $rawUrl;
    }

    /**
     * @param  array<string, mixed>  $fetch
     * @return array{status: string, reason: string}
     */
    private function applyFetchFailure(PressMaterialLink $link, array $fetch): array
    {
        $kind = (string) ($fetch['failure_kind'] ?? 'rejected');
        $reason = $this->sanitizeSafeReason((string) ($fetch['reason'] ?? 'Error descargando material.'));

        if ($kind === 'auth') {
            $link->status = PressMaterialLink::STATUS_AUTH_OR_PASSWORD_REQUIRED;
            $link->next_retry_at = null;
        } elseif ($kind === 'expired') {
            $link->status = PressMaterialLink::STATUS_EXPIRED;
            $link->next_retry_at = null;
        } elseif ($kind === 'temporary') {
            $link->status = PressMaterialLink::STATUS_TEMPORARY_FAILURE;
            if ($link->attempts < $link->max_attempts) {
                $seconds = EditorialImageService::computeBackoffSeconds($link->attempts, $fetch['retry_after_seconds'] ?? null);
                $link->next_retry_at = now()->addSeconds($seconds);
            } else {
                $link->next_retry_at = null;
                $reason .= ' Límite de reintentos automáticos alcanzado; requiere revisión manual (sin rechazo editorial).';
            }
        } else {
            $link->status = PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE;
            $link->next_retry_at = null;
        }

        $link->last_result_reason = $this->sanitizeSafeReason($reason);
        $link->save();

        return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
    }

    private function looksLikeHtmlOrXml(string $headSample, string $contentType): bool
    {
        if (str_contains($contentType, 'text/html') || str_contains($contentType, 'application/xhtml')) {
            return true;
        }

        $sample = ltrim(substr($headSample, 0, 1024));

        return (bool) preg_match('/^(?:<!doctype\s+html|<html\b|<head\b|<body\b|<script\b|<svg\b)/i', $sample);
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function handleHtmlResponse(PressMaterialLink $link, string $snippet): array
    {
        $plainLower = mb_strtolower(strip_tags($snippet));

        $releaseItems = $this->detectMultiReleaseFolderItems($snippet);
        if (count($releaseItems) >= 2) {
            $link->status = PressMaterialLink::STATUS_PENDING;
            $link->resource_kind = PressMaterialLink::RESOURCE_FOLDER;
            $link->requires_manual_selection = true;
            $link->folder_inventory = $releaseItems;
            $link->next_retry_at = null;
            $link->last_result_reason = sprintf(
                'Carpeta con %d publicaciones detectada; pendiente de selección manual sin elegir disco automáticamente.',
                count($releaseItems)
            );
            $link->save();

            return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
        }

        if (preg_match('/\b(password|contrase[nñ]a|passcode|enter\s+code|sign\s+in|log\s+in|iniciar\s+sesi[oó]n|request\s+access|solicitar\s+acceso|you\s+need\s+access|access\s+denied|restricted\s+link)\b/iu', $plainLower)) {
            $link->status = PressMaterialLink::STATUS_AUTH_OR_PASSWORD_REQUIRED;
            $link->next_retry_at = null;
            $link->last_result_reason = 'El proveedor devolvió una página de acceso restringido, permiso o contraseña.';
            $link->save();

            return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
        }

        if (preg_match('/\b(expired|caducad|expirad|transfer\s+deleted|link\s+disabled|file\s+not\s+found|no\s+longer\s+available|ya\s+no\s+est[aá]\s+disponible|deleted)\b/iu', $plainLower)) {
            $link->status = PressMaterialLink::STATUS_EXPIRED;
            $link->next_retry_at = null;
            $link->last_result_reason = 'El proveedor indicó en su página que el enlace ha caducado o fue eliminado.';
            $link->save();

            return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
        }

        $link->status = PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE;
        $link->next_retry_at = null;
        $link->last_result_reason = 'El enlace devolvió una página HTML en lugar de un archivo multimedia o documento válido.';
        $link->save();

        return ['status' => $link->status, 'reason' => (string) $link->last_result_reason];
    }

    /**
     * @return array<int, string>
     */
    private function detectMultiReleaseFolderItems(string $html): array
    {
        $items = [];

        if (preg_match('/data-press-items=(["\'])(.*?)\1/is', $html, $attrMatch)) {
            $decoded = json_decode(html_entity_decode($attrMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
            if (is_array($decoded)) {
                foreach ($decoded as $entry) {
                    $name = trim((string) $entry);
                    if ($name !== '') {
                        $items[] = mb_substr($name, 0, 140);
                    }
                }
            }
        }

        if ($items === [] && preg_match_all('/data-release-item[^>]*>([^<]+)</iu', $html, $nodeMatches)) {
            foreach ($nodeMatches[1] as $raw) {
                $name = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($name !== '') {
                    $items[] = mb_substr($name, 0, 140);
                }
            }
        }

        return array_values(array_unique($items));
    }

    /**
     * Valida firmas binarias reales + finfo directamente sobre el archivo temporal sin cargarlo en RAM.
     *
     * @return array{valid: bool, extension?: string, mime?: string, filename?: string, reason?: string}
     */
    private function validateTempBinaryFile(
        string $tempPath,
        string $headSample,
        string $headerContentType,
        string $headerFilename,
        string $finalUrl
    ): array {
        $head = substr($headSample, 0, 64);
        $headTrimmed = ltrim($head);
        if (str_starts_with($head, 'MZ')
            || str_starts_with($head, "\x7FELF")
            || str_starts_with($headTrimmed, '<?php')
            || str_starts_with($headTrimmed, '#!')
            || preg_match('/^<svg\b/i', $headTrimmed)) {
            return [
                'valid' => false,
                'reason' => 'Archivo rechazado por seguridad: contiene cabecera ejecutable, script o SVG activo.',
            ];
        }

        $declaredExt = strtolower(pathinfo($headerFilename !== '' ? $headerFilename : (string) parse_url($finalUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
        if (in_array($declaredExt, ['exe', 'msi', 'bat', 'cmd', 'sh', 'php', 'phtml', 'js', 'vbs', 'ps1', 'dll', 'com', 'scr', 'svg', 'html', 'htm'], true)) {
            return [
                'valid' => false,
                'reason' => "Extensión de archivo no permitida (.{$declaredExt}).",
            ];
        }

        if (in_array($declaredExt, ['wav', 'wave', 'flac', 'ogg', 'oga', 'opus', 'm4a', 'aac', 'wma', 'aif', 'aiff', 'aifc', 'mp2', 'amr', 'alac', 'weba'], true)) {
            return ['valid' => false, 'reason' => 'Solo se acepta audio en formato MP3. Envía el audio en formato MP3.'];
        }

        $detected = $this->detectRealSignature($headSample);

        if ($detected === null && class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $finfoMime = strtolower((string) $finfo->file($tempPath));
            $detected = $this->mapFinfoMime($finfoMime, $declaredExt);
        }

        if ($detected === null) {
            return [
                'valid' => false,
                'reason' => 'Formato de archivo no compatible o contenido binario no verificado (' . ($headerContentType ?: 'sin MIME válido') . ').',
            ];
        }

        if (str_starts_with($detected['mime'], 'audio/') && $detected['extension'] !== 'mp3') {
            return ['valid' => false, 'reason' => 'Solo se acepta audio en formato MP3. Envía el audio en formato MP3.'];
        }

        if ($declaredExt !== '' && isset(self::KNOWN_MIME_MAP[$declaredExt])) {
            $expectedFamily = $this->familyForExt($declaredExt);
            $actualFamily = $this->familyForExt($detected['extension']);
            if ($expectedFamily !== $actualFamily) {
                return [
                    'valid' => false,
                    'reason' => "El contenido real ({$detected['mime']}) no corresponde con la extensión declarada (.{$declaredExt}).",
                ];
            }
        }

        return [
            'valid' => true,
            'extension' => $detected['extension'],
            'mime' => $detected['mime'],
            'filename' => $this->sanitizeStoredFilename($headerFilename, $finalUrl, $detected['extension']),
        ];
    }

    /**
     * @return array{extension: string, mime: string}|null
     */
    private function detectRealSignature(string $head): ?array
    {
        $len = strlen($head);

        // AAC/ADTS shares the 0xFF sync prefix with MPEG audio; it is not MP3.
        if ($len >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xF6) === 0xF0) {
            return ['extension' => 'aac', 'mime' => 'audio/aac'];
        }

        if (str_starts_with($head, 'ID3')
            || ($len >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0)) {
            return ['extension' => 'mp3', 'mime' => 'audio/mpeg'];
        }

        if ($len >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WAVE') {
            return ['extension' => 'wav', 'mime' => 'audio/wav'];
        }

        if ($len >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {
            return ['extension' => 'webp', 'mime' => 'image/webp'];
        }

        if (str_starts_with($head, 'fLaC')) {
            return ['extension' => 'flac', 'mime' => 'audio/flac'];
        }

        if (str_starts_with($head, 'OggS')) {
            return ['extension' => 'ogg', 'mime' => 'audio/ogg'];
        }

        if ($len >= 12 && substr($head, 4, 4) === 'ftyp') {
            return ['extension' => 'm4a', 'mime' => 'audio/mp4'];
        }

        if ($len >= 3 && substr($head, 0, 3) === "\xFF\xD8\xFF") {
            return ['extension' => 'jpg', 'mime' => 'image/jpeg'];
        }

        if ($len >= 8 && substr($head, 0, 8) === "\x89PNG\r\n\x1A\n") {
            return ['extension' => 'png', 'mime' => 'image/png'];
        }

        if (str_starts_with($head, '%PDF-')) {
            return ['extension' => 'pdf', 'mime' => 'application/pdf'];
        }

        if ($len >= 4 && (substr($head, 0, 4) === "PK\x03\x04" || substr($head, 0, 4) === "PK\x05\x06")) {
            return ['extension' => 'zip', 'mime' => 'application/zip'];
        }

        if ($len >= 7 && substr($head, 0, 6) === "Rar!\x1A\x07") {
            return ['extension' => 'rar', 'mime' => 'application/x-rar-compressed'];
        }

        if ($len >= 6 && substr($head, 0, 6) === "\x37\x7A\xBC\xAF\x27\x1C") {
            return ['extension' => '7z', 'mime' => 'application/x-7z-compressed'];
        }

        return null;
    }

    /**
     * @return array{extension: string, mime: string}|null
     */
    private function mapFinfoMime(string $mime, string $declaredExt): ?array
    {
        if ($mime === 'text/plain' && in_array($declaredExt, ['txt', ''], true)) {
            return ['extension' => 'txt', 'mime' => 'text/plain'];
        }

        foreach (self::KNOWN_MIME_MAP as $ext => $mimes) {
            if (in_array($mime, $mimes, true)) {
                return ['extension' => $ext === 'jpeg' ? 'jpg' : $ext, 'mime' => $mime];
            }
        }

        return null;
    }

    private function familyForExt(string $ext): string
    {
        return match ($ext) {
            'mp3', 'wav', 'flac', 'ogg', 'm4a', 'aac' => 'audio',
            'jpg', 'jpeg', 'png', 'webp' => 'image',
            'zip', 'rar', '7z' => 'archive',
            'pdf', 'txt' => 'doc',
            default => $ext,
        };
    }

    private function formatOversizeReason(int $actualBytes, int $maxBytes): string
    {
        return sprintf(
            'Archivo rechazado por tamaño excesivo (%s > límite %s).',
            number_format($actualBytes / 1048576, 2) . ' MB',
            number_format($maxBytes / 1048576, 2) . ' MB'
        );
    }

    private function sanitizeSafeReason(string $reason): string
    {
        $clean = (string) preg_replace('~https?://[^\s<>"\']+~iu', '[URL protegida]', $reason);
        $clean = (string) preg_replace('/\b(?:rlkey|st|token|key|secret|passcode|password|pwd|auth|authkey|access_token|signature|sig|download_code)=[^&\s]+/iu', '[PARÁMETRO PROTEGIDO]', $clean);
        $clean = (string) preg_replace('/#[a-z0-9_\-!]{6,}/iu', '#***', $clean);

        return trim($clean);
    }

    private function sanitizeStoredFilename(string $headerFilename, string $finalUrl, string $ext): string
    {
        $candidate = trim($headerFilename);
        if ($candidate === '') {
            $candidate = basename((string) (parse_url($finalUrl, PHP_URL_PATH) ?? ''));
        }

        $base = pathinfo($candidate, PATHINFO_FILENAME);
        $slugBase = Str::slug($base);
        if ($slugBase === '') {
            $slugBase = 'material-prensa';
        }

        return mb_substr($slugBase, 0, 120) . '.' . $ext;
    }

    private function extractFilenameFromHeaders(string $disposition, string $url): string
    {
        if ($disposition !== '') {
            if (preg_match('/filename\*=UTF-8\'\'([^;\r\n]+)/i', $disposition, $m)) {
                return urldecode(trim($m[1], "\"' "));
            }
            if (preg_match('/filename=["\']?([^"\';\r\n]+)["\']?/i', $disposition, $m)) {
                return trim($m[1], "\"' ");
            }
        }

        return trim(basename((string) (parse_url($url, PHP_URL_PATH) ?? '')));
    }

    private function resolveRelativeRedirect(string $baseUrl, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $parsed = parse_url($baseUrl);
        if (! is_array($parsed)) {
            return $location;
        }

        $scheme = $parsed['scheme'] ?? 'https';
        $host = $parsed['host'] ?? '';
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';

        if (str_starts_with($location, '//')) {
            return "{$scheme}:{$location}";
        }

        $path = str_starts_with($location, '/') ? $location : '/' . ltrim($location, '/');

        return "{$scheme}://{$host}{$port}{$path}";
    }

    /**
     * @param  array<string, mixed>  $parts
     */
    private function rebuildUrl(array $parts): string
    {
        $url = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $url .= ':' . $parts['port'];
        }
        $url .= $parts['path'] ?? '';
        if (! empty($parts['query'])) {
            $url .= '?' . $parts['query'];
        }
        if (! empty($parts['fragment'])) {
            $url .= '#' . $parts['fragment'];
        }

        return $url;
    }
}
