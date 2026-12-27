<?php

declare(strict_types=1);

namespace App\Services\PressMaterials;

use App\Models\PressMaterialLink;

class PressMaterialProviderRegistry
{
    /**
     * Plataformas sociales, streaming o de seguimiento que NO constituyen material privado de prensa.
     *
     * @var array<int, string>
     */
    private const IGNORED_PUBLIC_OR_TRACKING_HOSTS = [
        'open.spotify.com', 'spotify.com', 'play.spotify.com', 'spotify.link', 'spoti.fi',
        'youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be', 'youtube-nocookie.com',
        'facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.com', 'fb.me',
        'instagram.com', 'www.instagram.com', 'm.instagram.com', 'instagr.am',
        'twitter.com', 'www.twitter.com', 'x.com', 'www.x.com', 't.co',
        'tiktok.com', 'www.tiktok.com', 'vm.tiktok.com',
        'music.apple.com', 'itunes.apple.com', 'podcasts.apple.com',
        'deezer.com', 'www.deezer.com', 'tidal.com', 'listen.tidal.com',
        'amazon.com', 'music.amazon.com', 'bandcamp.com',
        'vimeo.com', 'player.vimeo.com', 'dailymotion.com',
        'list-manage.com', 'mailchi.mp', 'campaign-archive.com', 'sendgrid.net', 'mandrillapp.com',
        'sevenrockradio.com', 'www.sevenrockradio.com',
        'fonts.googleapis.com', 'fonts.gstatic.com', 'schema.org', 'www.w3.org',
    ];

    /**
     * Extensiones reconocidas en enlaces directos. Los audios no MP3 se inventarían para rechazarlos con un motivo claro.
     *
     * @var array<int, string>
     */
    public const DIRECT_DOWNLOAD_EXTENSIONS = [
        'mp3', 'wav', 'flac', 'ogg', 'm4a', 'aac',
        'zip', 'rar', '7z',
        'pdf', 'jpg', 'jpeg', 'png', 'webp',
    ];

    /**
     * Matriz declarativa oficial de reconocimiento y capacidad real de descarga.
     *
     * @return array<int, array{
     *     provider: string,
     *     label: string,
     *     category: string,
     *     hosts: array<int, string>,
     *     capability: string,
     *     auto_download_supported: bool,
     *     scope_note: string,
     *     manual_reason: ?string
     * }>
     */
    public static function matrix(): array
    {
        return [
            [
                'provider' => 'dropbox',
                'label' => 'Dropbox',
                'category' => 'Nube pública / compartición directa',
                'hosts' => ['dropbox.com', 'www.dropbox.com', 'dl.dropboxusercontent.com', 'dropboxusercontent.com'],
                'capability' => PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD,
                'auto_download_supported' => true,
                'scope_note' => 'Descarga automática de archivos individuales públicos (?dl=1); audio solo MP3. Carpetas (/scl/fo/, /sh/) quedan para selección manual.',
                'manual_reason' => null,
            ],
            [
                'provider' => 'google_drive',
                'label' => 'Google Drive',
                'category' => 'Nube pública / compartición directa',
                'hosts' => ['drive.google.com', 'drive.usercontent.google.com', 'docs.google.com'],
                'capability' => PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD,
                'auto_download_supported' => true,
                'scope_note' => 'Descarga automática de archivos individuales públicos (/file/d/{id}, /open?id=...); audio solo MP3. Carpetas (/drive/folders/) quedan para selección manual.',
                'manual_reason' => null,
            ],
            [
                'provider' => 'direct_file',
                'label' => 'Enlace directo permitido',
                'category' => 'Servidor propio de prensa / sello',
                'hosts' => ['* (cualquier host público seguro con extensión permitida)'],
                'capability' => PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD,
                'auto_download_supported' => true,
                'scope_note' => 'Descarga automática de audio únicamente MP3, además de ZIP, RAR, 7Z, PDF, JPG, PNG y WEBP, con validación estricta de tipo y tamaño. Otros formatos de audio se reconocen y rechazan.',
                'manual_reason' => null,
            ],
            [
                'provider' => 'onedrive',
                'label' => 'OneDrive',
                'category' => 'Nube Microsoft (requiere resolución de visor/sesión)',
                'hosts' => ['onedrive.live.com', '1drv.ms'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; no se automatiza sin API Graph o descarga manual autenticada.',
                'manual_reason' => 'OneDrive reconocido: requiere resolución de visor o autorización manual (descarga automática no integrada).',
            ],
            [
                'provider' => 'sharepoint',
                'label' => 'SharePoint',
                'category' => 'Nube corporativa Microsoft 365',
                'hosts' => ['*.sharepoint.com'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; los enlaces corporativos suelen exigir tenant/sesión o código de verificación.',
                'manual_reason' => 'SharePoint reconocido: requiere autorización o acceso manual en la organización de origen.',
            ],
            [
                'provider' => 'box',
                'label' => 'Box',
                'category' => 'Nube corporativa / press kit',
                'hosts' => ['box.com', 'app.box.com', '*.box.com', 'box.net'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; la descarga programática estable requiere credenciales OAuth/Shared-Link de Box.',
                'manual_reason' => 'Box reconocido: requiere acceso web manual o integración con credenciales OAuth de Box.',
            ],
            [
                'provider' => 'wetransfer',
                'label' => 'WeTransfer',
                'category' => 'Transferencia efímera',
                'hosts' => ['wetransfer.com', '*.wetransfer.com', 'we.tl'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido con posible caducidad; sin API pública estable sin navegador o tokens efímeros.',
                'manual_reason' => 'WeTransfer reconocido: descarga automática no implementada (requiere apertura manual antes de su caducidad).',
            ],
            [
                'provider' => 'smash',
                'label' => 'Smash (FromSmash)',
                'category' => 'Transferencia efímera',
                'hosts' => ['fromsmash.com', '*.fromsmash.com', 'transfer.fromsmash.com'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; descarga gestionada vía flujo JS/API privada con posible contraseña o caducidad.',
                'manual_reason' => 'Smash reconocido: descarga automática pendiente de integración documentada; revisar manualmente.',
            ],
            [
                'provider' => 'transfernow',
                'label' => 'TransferNow',
                'category' => 'Transferencia efímera',
                'hosts' => ['transfernow.net', '*.transfernow.net'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; requiere interacción en el portal web o posible contraseña.',
                'manual_reason' => 'TransferNow reconocido: requiere descarga manual en el portal antes de expirar.',
            ],
            [
                'provider' => 'swisstransfer',
                'label' => 'SwissTransfer',
                'category' => 'Transferencia efímera',
                'hosts' => ['swisstransfer.com', '*.swisstransfer.com'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; requiere resolución de paquete en portal web.',
                'manual_reason' => 'SwissTransfer reconocido: descarga automática no integrada; requiere intervención manual.',
            ],
            [
                'provider' => 'filemail',
                'label' => 'Filemail',
                'category' => 'Transferencia efímera',
                'hosts' => ['filemail.com', '*.filemail.com'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; la descarga usa flujo firmado en el visor web de Filemail.',
                'manual_reason' => 'Filemail reconocido: requiere descarga manual desde el navegador.',
            ],
            [
                'provider' => 'mega',
                'label' => 'MEGA',
                'category' => 'Nube cifrada extremo a extremo',
                'hosts' => ['mega.nz', 'mega.co.nz'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; el contenido está cifrado con clave en el fragmento # y requiere cliente MEGA.',
                'manual_reason' => 'MEGA reconocido: el descifrado de archivo/carpeta requiere clave de fragmento y cliente autorizado o descarga manual.',
            ],
            [
                'provider' => 'mediafire',
                'label' => 'MediaFire',
                'category' => 'Alojamiento web con puerta HTML',
                'hosts' => ['mediafire.com', '*.mediafire.com'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; interpone página HTML/anti-bot dinámica antes de la URL temporal.',
                'manual_reason' => 'MediaFire reconocido: requiere descarga manual en navegador (no sirve enlace directo estático).',
            ],
            [
                'provider' => 'haulix',
                'label' => 'Haulix',
                'category' => 'Plataforma cerrada de prensa / EPK',
                'hosts' => ['haulix.com', '*.haulix.com'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; requiere autenticación individual, watermark y aceptación de embargo.',
                'manual_reason' => 'Haulix reconocido: requiere inicio de sesión o token nominal de prensa.',
            ],
            [
                'provider' => 'disco',
                'label' => 'DISCO',
                'category' => 'Plataforma cerrada de prensa / catálogo',
                'hosts' => ['disco.ac', '*.disco.ac'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; las playlists de DISCO suelen exigir permiso/descarga habilitada en sesión.',
                'manual_reason' => 'DISCO reconocido: requiere revisión y descarga manual autenticada si la agencia habilitó ZIP/audio.',
            ],
            [
                'provider' => 'fatdrop',
                'label' => 'Fatdrop',
                'category' => 'Plataforma cerrada de prensa / promo',
                'hosts' => ['fatdrop.co.uk', '*.fatdrop.co.uk'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; portal de promo sujeto a encuesta/feedback y credenciales.',
                'manual_reason' => 'Fatdrop reconocido: portal de promo que requiere cuenta y respuesta editorial manual.',
            ],
            [
                'provider' => 'promojukebox',
                'label' => 'Promo Jukebox',
                'category' => 'Plataforma cerrada de prensa / promo',
                'hosts' => ['promojukebox.com', '*.promojukebox.com'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; requiere código de acceso o cuenta editorial.',
                'manual_reason' => 'Promo Jukebox reconocido: requiere autorización o acceso manual en el portal.',
            ],
            [
                'provider' => 'plaympe',
                'label' => 'PlayMPE',
                'category' => 'Plataforma cerrada de prensa / radio',
                'hosts' => ['plaympe.com', '*.plaympe.com', 'daily.plaympe.com'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; distribución radiofónica cerrada con credenciales de emisora.',
                'manual_reason' => 'PlayMPE reconocido: requiere acceso autenticado en la cuenta de la emisora.',
            ],
            [
                'provider' => 'ipool',
                'label' => 'iPool',
                'category' => 'Plataforma cerrada de prensa / promo',
                'hosts' => ['ipool.info', '*.ipool.info'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; plataforma de promo cerrada que requiere login/voto.',
                'manual_reason' => 'iPool reconocido: requiere intervención y descarga manual autenticada.',
            ],
            [
                'provider' => 'label_engine',
                'label' => 'Label Engine',
                'category' => 'Plataforma cerrada de prensa / promo',
                'hosts' => ['label-engine.com', '*.label-engine.com'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; portal de promos protegido por sesión y feedback.',
                'manual_reason' => 'Label Engine reconocido: requiere sesión y descarga manual.',
            ],
            [
                'provider' => 'presskit_to',
                'label' => 'Presskit.to / Promo.ly / EPK',
                'category' => 'Plataforma cerrada de prensa / EPK',
                'hosts' => ['presskit.to', '*.presskit.to', 'promo.ly', '*.promo.ly', 'submithub.com', 'groover.co'],
                'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                'auto_download_supported' => false,
                'scope_note' => 'Reconocido; portal interactivo de prensa/EPK sin descarga directa documental.',
                'manual_reason' => 'Plataforma de prensa reconocida: requiere consulta o descarga manual desde el portal.',
            ],
            [
                'provider' => 'unknown_service',
                'label' => 'Servicio potencial no integrado',
                'category' => 'Revisión editorial / técnica pendiente',
                'hosts' => ['(dominios externos con indicios de descarga, EPK o carpeta)'],
                'capability' => PressMaterialLink::CAPABILITY_REVIEW_UNKNOWN,
                'auto_download_supported' => false,
                'scope_note' => 'Nunca se descarta silenciosamente; queda inventariado con estado pendiente de integración para revisión.',
                'manual_reason' => 'Servicio potencial detectado en el envío sin integración automática comprobada.',
            ],
        ];
    }

    /**
     * Identifica el proveedor, capacidad declarada y tipo de recurso de una URL extraída.
     * Devuelve null si corresponde a una plataforma social/streaming pública o enlace utilitario (baja/tracking).
     *
     * @return array{
     *     provider: string,
     *     label: string,
     *     capability: string,
     *     resource_kind: string,
     *     note: string,
     *     auto_download_supported: bool
     * }|null
     */
    /** A selected file inside a shared folder; folder roots remain manual. */
    public static function isDropboxSharedFolderFileUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)
            || ! in_array(strtolower((string) ($parts['host'] ?? '')), ['dropbox.com', 'www.dropbox.com'], true)
            || ! preg_match('#^/scl/fo/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+/([^/]+)$#D', (string) ($parts['path'] ?? ''), $matches)) {
            return false;
        }

        $filename = rawurldecode($matches[1]);
        if (str_contains($filename, '/') || str_contains($filename, chr(92))
            || preg_match('/[\x00-\x1f\x7f]/', $filename)) {
            return false;
        }

        return in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), self::DIRECT_DOWNLOAD_EXTENSIONS, true);
    }

    public function identify(string $url, string $contextText = ''): ?array
    {
        $parsed = parse_url(trim($url));
        if (! is_array($parsed)) {
            return null;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parsed['host'] ?? '')));
        $path = strtolower((string) ($parsed['path'] ?? ''));
        $query = strtolower((string) ($parsed['query'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        if ($this->isIgnoredUtilityOrSocialUrl($host, $path, $query, $contextText)) {
            return null;
        }

        // 1. Dropbox
        if ($this->hostMatches($host, ['dropbox.com', 'dropboxusercontent.com'])) {
            $isFolder = (str_contains($path, '/scl/fo/') && ! self::isDropboxSharedFolderFileUrl($url))
                || str_starts_with($path, '/sh/')
                || str_starts_with($path, '/l/')
                || preg_match('#^/home\b#i', $path) === 1;

            return [
                'provider' => 'dropbox',
                'label' => 'Dropbox',
                'capability' => PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD,
                'resource_kind' => $isFolder ? PressMaterialLink::RESOURCE_FOLDER : PressMaterialLink::RESOURCE_FILE,
                'note' => $isFolder
                    ? 'Carpeta compartida de Dropbox detectada; requiere selección manual del lanzamiento o archivo.'
                    : 'Archivo individual de Dropbox elegible para descarga privada comprobada.',
                'auto_download_supported' => ! $isFolder,
            ];
        }

        // 2. Google Drive / Docs
        if ($this->hostMatches($host, ['drive.google.com', 'drive.usercontent.google.com', 'docs.google.com'])) {
            $isFolder = str_contains($path, '/drive/folders/')
                || (bool) preg_match('#^/drive/u/\d+/folders/#i', $path)
                || str_contains($path, '/folders/');

            $isSingleFile = ! $isFolder && (
                str_contains($path, '/file/d/')
                || $host === 'drive.usercontent.google.com'
                || ($path === '/uc' || str_starts_with($path, '/open'))
                || str_contains($query, 'id=')
            );

            if (! $isFolder && ! $isSingleFile && ($path === '' || $path === '/')) {
                return null;
            }

            return [
                'provider' => 'google_drive',
                'label' => 'Google Drive',
                'capability' => $isSingleFile
                    ? PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD
                    : ($isFolder ? PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD : PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH),
                'resource_kind' => $isFolder
                    ? PressMaterialLink::RESOURCE_FOLDER
                    : ($isSingleFile ? PressMaterialLink::RESOURCE_FILE : PressMaterialLink::RESOURCE_PRESS_PORTAL),
                'note' => $isFolder
                    ? 'Carpeta compartida de Google Drive detectada; pendiente de selección manual.'
                    : ($isSingleFile
                        ? 'Archivo individual de Google Drive elegible para descarga privada comprobada.'
                        : 'Enlace de Google Drive/Docs no identificado como archivo individual descargable; requiere revisión.'),
                'auto_download_supported' => $isSingleFile,
            ];
        }

        // 3. Servicios reconocidos con intervención/autorización manual o integración pendiente
        $manualProviders = [
            ['provider' => 'onedrive', 'hosts' => ['onedrive.live.com', '1drv.ms'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'sharepoint', 'hosts' => ['sharepoint.com'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'box', 'hosts' => ['box.com', 'box.net'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'wetransfer', 'hosts' => ['wetransfer.com', 'we.tl'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'smash', 'hosts' => ['fromsmash.com'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'transfernow', 'hosts' => ['transfernow.net'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'swisstransfer', 'hosts' => ['swisstransfer.com'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'filemail', 'hosts' => ['filemail.com'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'mega', 'hosts' => ['mega.nz', 'mega.co.nz'], 'kind' => str_contains($path, '/folder/') ? PressMaterialLink::RESOURCE_FOLDER : PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'mediafire', 'hosts' => ['mediafire.com'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'haulix', 'hosts' => ['haulix.com'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'disco', 'hosts' => ['disco.ac'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'fatdrop', 'hosts' => ['fatdrop.co.uk'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'promojukebox', 'hosts' => ['promojukebox.com'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'plaympe', 'hosts' => ['plaympe.com'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'ipool', 'hosts' => ['ipool.info'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'label_engine', 'hosts' => ['label-engine.com'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
            ['provider' => 'presskit_to', 'hosts' => ['presskit.to', 'promo.ly', 'submithub.com', 'groover.co'], 'kind' => PressMaterialLink::RESOURCE_PRESS_PORTAL],
        ];

        $matrixByKey = collect(self::matrix())->keyBy('provider');

        foreach ($manualProviders as $def) {
            if ($this->hostMatches($host, $def['hosts'])) {
                $row = $matrixByKey->get($def['provider']);
                if ($path === '' || $path === '/') {
                    if ($query === '') {
                        return null;
                    }
                }

                return [
                    'provider' => $def['provider'],
                    'label' => (string) ($row['label'] ?? ucfirst($def['provider'])),
                    'capability' => PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH,
                    'resource_kind' => $def['kind'],
                    'note' => (string) ($row['manual_reason'] ?? 'Servicio reconocido pendiente de integración o autorización manual.'),
                    'auto_download_supported' => false,
                ];
            }
        }

        // 4. Descarga directa permitida (extensión explícita segura en ruta o query)
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext !== '' && in_array($ext, self::DIRECT_DOWNLOAD_EXTENSIONS, true)) {
            return [
                'provider' => 'direct_file',
                'label' => 'Enlace directo permitido',
                'capability' => PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD,
                'resource_kind' => PressMaterialLink::RESOURCE_FILE,
                'note' => "Archivo directo (.{$ext}) elegible para descarga privada y verificación de contenido.",
                'auto_download_supported' => true,
            ];
        }

        // 5. Enlace potencial de servicio desconocido (nunca descartar silenciosamente)
        if ($this->looksLikePotentialPressLink($url, $host, $path, $query, $contextText)) {
            return [
                'provider' => 'unknown_service',
                'label' => 'Servicio potencial no integrado',
                'capability' => PressMaterialLink::CAPABILITY_REVIEW_UNKNOWN,
                'resource_kind' => PressMaterialLink::RESOURCE_UNKNOWN,
                'note' => "Enlace potencial detectado ({$host}) sin integración automática declarada; requiere revisión manual.",
                'auto_download_supported' => false,
            ];
        }

        return null;
    }

    private function hostMatches(string $host, array $domains): bool
    {
        foreach ($domains as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }

    private function isIgnoredUtilityOrSocialUrl(string $host, string $path, string $query, string $contextText): bool
    {
        // Descartar direcciones IP internas obvias igual? NO — si vienen disfrazadas de descarga o redirección las registra/bloquea en el descargador, excepto utilitarios sociales/tracking.
        if (str_contains($host, 'bandcamp.com')) {
            return true;
        }

        foreach (self::IGNORED_PUBLIC_OR_TRACKING_HOSTS as $ignored) {
            if ($host === $ignored || str_ends_with($host, '.' . $ignored)) {
                return true;
            }
        }

        $combinedMeta = $path . '?' . $query;
        if (preg_match('/(unsubscribe|optout|opt-out|manage-preferences|privacy-policy|cookie-policy|terms-of-service|pixel|open\.php|\b1x1\b|wf\/open)/i', $combinedMeta)) {
            return true;
        }

        // Ignorar imágenes tiny/logos en firmas HTML si no hay contexto de descarga
        if (preg_match('/\.(svg|ico)$/i', $path)) {
            return true;
        }
        if (preg_match('/(logo|avatar|icon|spacer|banner-footer|email-signature)/i', $path . ' ' . $contextText)
            && preg_match('/\.(png|jpe?g|gif)$/i', $path)) {
            return true;
        }

        return false;
    }

    private function looksLikePotentialPressLink(string $url, string $host, string $path, string $query, string $contextText): bool
    {
        $haystack = strtolower($url . ' ' . $contextText);

        return (bool) preg_match(
            '/\b(press[\s\-_]?kit|presskit|epk|descarg\w*|download\w*|media[\s\-_]?kit|promo\b|assets\b|material\s+de\s+prensa|carpeta\b|folder\b|mp3s?\b|wav\b|flac\b|zip\b|transfer\b|cloud\b|drive\b|share\b|shared\b|airplay\b|artwork\b|portada\b|biograf[ií]a|fotos?\s+de\s+prensa|dl\b|getfiles?|filedrop|sendfile|vault|stream\s*&\s*download)\b/iu',
            $haystack
        ) || (bool) preg_match('/(sendspace|zippyshare|pcloud|gofile|krakenfiles|pixeldrain|anonfiles|icedrive|koofr|nextcloud|owncloud|sync\.com|hightail|sendgb|workupload|sendit|filebin|smash\.to|wetransfer|promo\.)/i', $host);
    }
}
