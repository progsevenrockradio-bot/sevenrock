<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\EmailSenderSource;
use App\Models\ExternalNewsIngestion;
use App\Models\NewRelease;
use App\Models\Post;
use App\Models\PressMaterialLink;
use App\Models\ReleaseIntakeSender;
use App\Models\ReleaseIntakeSetting;
use App\Models\ThemeSetting;
use App\Models\User;
use App\Services\AiParserManager;
use App\Services\EditorialAiPipeline;
use App\Services\EmailSafetyValidator;
use App\Services\ExternalNewsIntakeService;
use App\Services\PostImageResolver;
use App\Services\PressMaterials\BoundedPrivateFileStream;
use App\Services\PressMaterials\PressMaterialCurlHandler;
use App\Services\PressMaterials\PressMaterialDnsResolver;
use App\Services\PressMaterials\PressMaterialDownloadService;
use App\Services\PressMaterials\PressMaterialLinkExtractor;
use App\Services\PressMaterials\PressMaterialOversizeException;
use App\Services\PressMaterials\PressMaterialProviderRegistry;
use App\Services\PressMaterials\PressMaterialRegistryService;
use App\Services\PressMaterials\PressMaterialTelegramNotifier;
use App\Services\ReleaseIntake\ReleaseEmailIntakeService;
use Carbon\Carbon;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

final class PressMaterialLinksPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $compiledPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sevenrock-view-cache';
        if (! is_dir($compiledPath)) {
            mkdir($compiledPath, 0750, true);
        }

        config([
            'view.compiled' => $compiledPath,
            'app.timezone' => 'Europe/Madrid',
            'app.url' => 'https://sevenrockradio.test',
            'filesystems.disks.backblaze.custom_url_resolves' => false,
            'filesystems.disks.r2.bucket' => 'sevenrock-public-media',
            'filesystems.disks.r2_private.bucket' => 'sevenrock-private-press',
            'filesystems.disks.r2_private.key' => 'test-r2-key',
            'filesystems.disks.r2_private.secret' => 'test-r2-secret',
            'filesystems.disks.r2_private.endpoint' => 'https://11112222333344445555666677778888.r2.cloudflarestorage.com',
            'filesystems.disks.r2_private.url' => null,
            'services.press_materials.enabled' => true,
            'services.press_materials.private_bucket_verified' => true,
            'services.press_materials.storage_disk' => 'r2_private',
            'services.press_materials.storage_prefix' => 'prensa/materiales',
            'services.press_materials.max_file_size_bytes' => 62914520,
            'services.press_materials.max_attempts' => 3,
            'services.press_materials.max_redirects' => 4,
            'services.press_materials.telegram_alerts_enabled' => true,
            'services.external_programs.telegram_bot_token' => 'test-tg-token',
            'services.external_programs.telegram_chat_id' => '-100123456',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 7, 1, 0, 0, 'Europe/Madrid'));
        Cache::flush();
        Mail::fake();
        Storage::fake('r2_private');
        Storage::fake('local');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        try {
            parent::tearDown();
        } finally {
            Mockery::close();
        }
    }

    public function test_release_intake_registers_all_links_across_providers_before_truncation_and_masks_tokens(): void
    {
        Http::fake();
        ReleaseIntakeSetting::setValue('use_external_ai', '0');

        $sender = ReleaseIntakeSender::query()->create([
            'entity_name' => 'Century Test Records',
            'email' => 'promo@centurytest.org',
            'entity_type' => 'sello',
            'is_active' => true,
        ]);

        // Texto de más de 2200 caracteres (> límite 1500 de buildProposalSummary) con enlaces al final y en HTML
        $longNarrative = str_repeat('La banda sueca presenta detalles de producción, gira europea y grabaciones analógicas de estudio. ', 24);
        $bodyText = $longNarrative . "\n\n"
            . "Dropbox single: https://www.dropbox.com/s/abc123/single-track.mp3?rlkey=SUPERSECRET99&st=XYZTOKEN&dl=0\n"
            . "Google Drive single: https://drive.google.com/file/d/1DriveFileAbc99/view?usp=sharing\n"
            . "OneDrive: https://onedrive.live.com/?id=abc123&cid=xyz\n"
            . "SharePoint: https://label.sharepoint.com/:f:/s/press/EqAbc123\n"
            . "Box: https://app.box.com/s/pressbox999\n"
            . "WeTransfer: https://we.tl/t-wetest123\n"
            . "Smash: https://fromsmash.com/smashtest123\n"
            . "TransferNow: https://www.transfernow.net/dl/tnowtest123\n"
            . "SwissTransfer: https://www.swisstransfer.com/d/swisstest123\n"
            . "Filemail: https://www.filemail.com/d/filemail123\n"
            . "MEGA: https://mega.nz/file/MEGAID123#MEGASECRETKEY999\n"
            . "MediaFire: https://www.mediafire.com/file/mf123/presskit.zip/file\n"
            . "Haulix: https://promo.haulix.com/View.aspx?id=12345&token=HAULIXSECRET\n"
            . "DISCO: https://agency.disco.ac/e/p/998877\n"
            . "Fatdrop: https://promo.fatdrop.co.uk/e/112233/download?passcode=SECRET88\n"
            . 'Unknown Press Cloud: https://unknownvault.example.org/epk/download?key=PRIVKEY777';

        $bodyHtml = '<p><a href="https://cdn.example.test/assets/band-single.mp3">Descarga MP3 directo en servidor del sello</a></p>'
            . '<p><a href="https://open.spotify.com/album/public123">Spotify</a> <a href="https://www.youtube.com/watch?v=abcdefghijk">YouTube</a></p>';

        // Ninguna llamada a IA debe ocurrir en detección/registro
        $this->mock(AiParserManager::class, static function ($mock): void {
            $mock->shouldNotReceive('generateStructured');
        });

        $res = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage([
            'message_id' => '<multi-links-001@centurytest.org>',
            'sender_email' => $sender->email,
            'mailbox' => 'press.sevenrockradio@gmail.com',
            'subject' => 'Nordic Flame - Iron Sky - 2026-12-10',
            'body_text' => $bodyText,
            'body_html' => $bodyHtml,
            'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=centurytest.org; dmarc=pass\r\n",
            'received_at' => now(),
        ], $sender);

        $this->assertSame('registered', $res['outcome']);
        /** @var NewRelease $release */
        $release = $res['release']->fresh();
        $this->assertLessThanOrEqual(1505, mb_strlen((string) $release->proposal_summary));

        $links = $release->pressMaterialLinks()->orderBy('id')->get();
        $providers = $links->pluck('provider')->all();

        foreach ([
            'dropbox', 'google_drive', 'onedrive', 'sharepoint', 'box',
            'wetransfer', 'smash', 'transfernow', 'swisstransfer', 'filemail',
            'mega', 'mediafire', 'haulix', 'disco', 'fatdrop', 'direct_file', 'unknown_service',
        ] as $expectedProvider) {
            $this->assertContains($expectedProvider, $providers, "Falta proveedor {$expectedProvider}");
        }

        // Spotify / YouTube públicos no contaminan el inventario privado de descarga
        $this->assertFalse($links->contains(fn (PressMaterialLink $l): bool => str_contains($l->redacted_url, 'open.spotify.com')));
        $this->assertFalse($links->contains(fn (PressMaterialLink $l): bool => str_contains($l->redacted_url, 'youtube.com')));

        // Tokens y claves quedan enmascarados en redacted_url y ocultos de JSON
        $serialized = json_encode($links->toArray());
        $this->assertStringNotContainsString('SUPERSECRET99', (string) $serialized);
        $this->assertStringNotContainsString('XYZTOKEN', (string) $serialized);
        $this->assertStringNotContainsString('MEGASECRETKEY999', (string) $serialized);
        $this->assertStringNotContainsString('HAULIXSECRET', (string) $serialized);
        $this->assertStringNotContainsString('SECRET88', (string) $serialized);
        $this->assertStringNotContainsString('PRIVKEY777', (string) $serialized);
        $this->assertStringNotContainsString('encrypted_url', (string) $serialized);

        // Se distingue claramente capacidad automática vs intervención manual vs desconocido
        $dropboxLink = $links->firstWhere('provider', 'dropbox');
        $wetransferLink = $links->firstWhere('provider', 'wetransfer');
        $unknownLink = $links->firstWhere('provider', 'unknown_service');

        $this->assertSame(PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD, $dropboxLink->provider_capability);
        $this->assertSame(PressMaterialLink::STATUS_PENDING, $dropboxLink->status);

        $this->assertSame(PressMaterialLink::CAPABILITY_MANUAL_OR_AUTH, $wetransferLink->provider_capability);
        $this->assertSame(PressMaterialLink::STATUS_INTEGRATION_PENDING, $wetransferLink->status);

        $this->assertSame(PressMaterialLink::CAPABILITY_REVIEW_UNKNOWN, $unknownLink->provider_capability);
        $this->assertSame(PressMaterialLink::STATUS_INTEGRATION_PENDING, $unknownLink->status);
    }

    public function test_cross_mailbox_duplicates_deduplicate_press_links_for_releases_and_editorial_news(): void
    {
        Http::fake();
        ReleaseIntakeSetting::setValue('use_external_ai', '0');

        // 1. Lanzamientos entre dos buzones
        $sender = ReleaseIntakeSender::query()->create([
            'entity_name' => 'Heavy Agency',
            'email' => 'pr@heavyagency.test',
            'entity_type' => 'agencia',
            'is_active' => true,
        ]);

        $payload = [
            'message_id' => '<dupe-rel-01@heavyagency.test>',
            'sender_email' => $sender->email,
            'mailbox' => 'press.sevenrockradio@gmail.com',
            'subject' => 'Iron Hammer - Thunder - 8th December 2026',
            'body_text' => 'Nuevo lanzamiento Iron Hammer con MP3 en https://www.dropbox.com/s/file999/thunder.mp3?rlkey=TOKEN123&dl=0',
            'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=heavyagency.test; dmarc=pass\r\n",
            'received_at' => now(),
        ];

        $first = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage($payload, $sender);
        $this->assertSame('registered', $first['outcome']);

        // Segundo correo equivalente recibido en otro buzón con diferente Message-ID
        $payloadTwo = $payload;
        $payloadTwo['message_id'] = '<dupe-rel-02@heavyagency.test>';
        $payloadTwo['mailbox'] = 'sevenrockradio@gmail.com';
        $second = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage($payloadTwo, $sender);
        $this->assertSame('duplicate', $second['outcome']);

        $relLinks = $first['release']->fresh()->pressMaterialLinks()->get();
        $this->assertCount(1, $relLinks);
        $this->assertSame(2, $relLinks->first()->seen_count);
        $this->assertEqualsCanonicalizing(
            ['press.sevenrockradio@gmail.com', 'sevenrockradio@gmail.com'],
            $relLinks->first()->seen_mailboxes
        );

        // 2. Noticias externas entre dos buzones (press.sevenrockradio y sevenrockradio)
        $settings = $this->prepareNewsCircuitMocks('Obsidian Gate', 'Shadow Tour');
        EmailSenderSource::query()->create([
            'name' => 'Metal PR',
            'slug' => 'metal-pr',
            'organization_type' => 'agency',
            'authorized_emails' => ['news@metalpr.test'],
            'status' => 'authorized',
            'auto_publish_allowed' => true,
        ]);

        $newsService = app(ExternalNewsIntakeService::class);
        $newsBody = '<p>La banda Obsidian Gate anuncia oficialmente todas las fechas de su nueva gira europea Shadow Tour, con diez conciertos confirmados en salas de Alemania, Francia y España y nuevo disco en preparación.</p>'
            . '<p>El comunicado completo incluye fechas oficiales, formación confirmada y material de prensa en <a href="https://drive.google.com/file/d/NEWSFILE1/view?usp=sharing">Press Photos</a> junto a su enlace oficial en https://open.spotify.com/album/4uLU6hMCjMI75M1A2tKUQC.</p>';

        $msg1 = $newsService->processIncomingMessage([
            'mailbox' => 'press.sevenrockradio@gmail.com',
            'message_id' => '<news-dupe-1@metalpr.test>',
            'sender_email' => 'news@metalpr.test',
            'sender_name' => 'Metal PR',
            'subject' => 'Obsidian Gate anuncia Shadow Tour',
            'body' => $newsBody,
            'received_at' => now(),
        ], $settings);
        $this->assertNotEmpty($msg1['post_id'] ?? null);

        $msg2 = $newsService->processIncomingMessage([
            'mailbox' => 'sevenrockradio@gmail.com',
            'message_id' => '<news-dupe-2@metalpr.test>',
            'sender_email' => 'news@metalpr.test',
            'sender_name' => 'Metal PR',
            'subject' => 'Fwd: Obsidian Gate anuncia Shadow Tour',
            'body' => $newsBody,
            'received_at' => now()->addMinute(),
        ], $settings);
        $this->assertSame('duplicate', $msg2['status']);

        $post = Post::findOrFail($msg1['post_id']);
        $postLinks = $post->pressMaterialLinks()->get();
        $this->assertCount(1, $postLinks);
        $this->assertSame(2, $postLinks->first()->seen_count);
        $this->assertEqualsCanonicalizing(
            ['press.sevenrockradio@gmail.com', 'sevenrockradio@gmail.com'],
            $postLinks->first()->seen_mailboxes
        );
    }

    public function test_downloads_valid_files_privately_rejects_html_executables_oversize_and_handles_auth_expiry_redirects_and_retries(): void
    {
        $validMp3 = "ID3\x03\x00\x00\x00\x00\x00\x20" . str_repeat("\xFF\xFB\x90\x00", 600);
        $validPng = "\x89PNG\r\n\x1A\n" . str_repeat('PNGDATA', 300);
        $validZip = "PK\x03\x04" . str_repeat('ZIPDATA', 200);

        Http::fake([
            // 1. Dropbox válido tras salto público permitido
            'www.dropbox.com/s/okfile/single.mp3*' => Http::response('', 302, [
                'Location' => 'https://dl.dropboxusercontent.com/scl/fi/okfile/single.mp3?dl=1',
            ]),
            'dl.dropboxusercontent.com/*' => Http::response($validMp3, 200, [
                'Content-Type' => 'audio/mpeg',
                'Content-Disposition' => 'attachment; filename="single-promo.mp3"',
            ]),
            // 2. Google Drive archivo individual válido (PNG de prensa)
            'drive.google.com/uc?export=download&id=GDRIVEPNG1' => Http::response($validPng, 200, [
                'Content-Type' => 'image/png',
                'Content-Disposition' => 'inline; filename="band-press.png"',
            ]),
            // 3. Directo devuelve página HTML en lugar de MP3
            'cdn.example.test/fake-audio.mp3' => Http::response('<html><body><h1>Stream Player Preview</h1></body></html>', 200, [
                'Content-Type' => 'text/html; charset=utf-8',
            ]),
            // 4. Protegido con contraseña (403 y muro HTML)
            'cdn.example.test/locked-track.mp3' => Http::response('Password required to download this file', 403, [
                'Content-Type' => 'text/html',
            ]),
            'cdn.example.test/password-wall.mp3' => Http::response('<html><body>Please enter passcode / contraseña to unlock</body></html>', 200, [
                'Content-Type' => 'text/html',
            ]),
            // 5. Caducado (410 / mensaje expirado)
            'cdn.example.test/expired-file.mp3' => Http::response('<html><body>Link expired</body></html>', 410, [
                'Content-Type' => 'text/html',
            ]),
            // 6. Redirección maliciosa hacia red interna SSRF
            'cdn.example.test/ssrf-hop.mp3' => Http::response('', 302, [
                'Location' => 'http://127.0.0.1/etc/passwd',
            ]),
            'cdn.example.test/ssrf-meta.mp3' => Http::response('', 302, [
                'Location' => 'http://169.254.169.254/latest/meta-data/',
            ]),
            // 7. Tamaño excesivo por Content-Length
            'cdn.example.test/huge-wav.wav' => Http::response('RIFF....WAVE', 200, [
                'Content-Type' => 'audio/wav',
                'Content-Length' => '999999999',
            ]),
            // 8. Ejecutable disfrazado
            'cdn.example.test/script.pdf' => Http::response("<?php system(\$_GET['cmd']); ?>", 200, [
                'Content-Type' => 'application/pdf',
            ]),
            // 9. Carpeta múltiple detectada en respuesta HTML (nunca escoge disco arbitrariamente)
            'cdn.example.test/multi-pack.zip' => Http::response(
                '<html><body><div data-press-items=\'["Album One (2026)","Album Two EP"]\'>Select release</div></body></html>',
                200,
                ['Content-Type' => 'text/html']
            ),
            // 10. ZIP válido real (se guarda privado y jamás se descomprime)
            'cdn.example.test/press-photos.zip' => Http::response($validZip, 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => 'attachment; filename="photos.zip"',
            ]),
            // 11. Fallo temporal (503 -> luego 200 tras avanzar reloj)
            'cdn.example.test/flaky-single.mp3' => Http::sequence()
                ->push('Service Busy', 503, ['Retry-After' => '120'])
                ->push($validMp3, 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        $release = $this->createPendingRelease('Blind Security Test', 'Band Alpha');

        $urls = [
            'dropbox_ok' => 'https://www.dropbox.com/s/okfile/single.mp3?rlkey=TOK999&dl=0',
            'gdrive_ok' => 'https://drive.google.com/file/d/GDRIVEPNG1/view?usp=sharing',
            'dropbox_folder' => 'https://www.dropbox.com/scl/fo/multi123/folder-root?rlkey=TOK888',
            'html_instead' => 'https://cdn.example.test/fake-audio.mp3',
            'auth_403' => 'https://cdn.example.test/locked-track.mp3',
            'auth_html' => 'https://cdn.example.test/password-wall.mp3',
            'expired_410' => 'https://cdn.example.test/expired-file.mp3',
            'ssrf_loopback' => 'https://cdn.example.test/ssrf-hop.mp3',
            'ssrf_metadata' => 'https://cdn.example.test/ssrf-meta.mp3',
            'oversize' => 'https://cdn.example.test/huge-wav.wav',
            'php_disguised' => 'https://cdn.example.test/script.pdf',
            'multi_folder_html' => 'https://cdn.example.test/multi-pack.zip',
            'zip_no_extract' => 'https://cdn.example.test/press-photos.zip',
            'flaky' => 'https://cdn.example.test/flaky-single.mp3',
            'wetransfer_manual' => 'https://we.tl/t-manualonly123',
        ];

        $textBody = implode("\n", array_values($urls));
        $extracted = app(PressMaterialLinkExtractor::class)->extract($textBody);
        $registered = app(PressMaterialRegistryService::class)->registerForDelivery($release, $extracted, 'press.sevenrockradio@gmail.com');
        $byUrl = collect($registered['links'])->keyBy(static fn (PressMaterialLink $l): string => (string) $l->encrypted_url);

        $downloader = app(PressMaterialDownloadService::class);

        // Procesar lote completo (límite 20 para cubrir todos los elegibles)
        $batch = $downloader->processBatch(20);
        $this->assertSame('ok', $batch['status']);

        // 1 y 2. Descargas válidas privadas en r2_private bajo prensa/materiales/, nunca en local ni public/
        $lDropbox = $byUrl[$urls['dropbox_ok']]->fresh();
        $this->assertSame(PressMaterialLink::STATUS_DOWNLOADED_VERIFIED, $lDropbox->status);
        $this->assertSame('r2_private', $lDropbox->storage_disk);
        $this->assertStringStartsWith('prensa/materiales/', (string) $lDropbox->storage_path);
        $this->assertSame('audio/mpeg', $lDropbox->detected_mime);
        $this->assertTrue(Storage::disk('r2_private')->exists((string) $lDropbox->storage_path));
        $this->assertFalse(Storage::disk('local')->exists((string) $lDropbox->storage_path));
        $this->assertFalse(Storage::disk('public')->exists((string) $lDropbox->storage_path));

        $lGdrive = $byUrl[$urls['gdrive_ok']]->fresh();
        $this->assertSame(PressMaterialLink::STATUS_DOWNLOADED_VERIFIED, $lGdrive->status);
        $this->assertSame('image/png', $lGdrive->detected_mime);

        // El lanzamiento permanece pendiente y SIN permiso de emisión ni publicación automática
        $releaseFresh = $release->fresh();
        $this->assertFalse($releaseFresh->is_active);
        $this->assertSame(NewRelease::REVIEW_PENDING, $releaseFresh->review_status);
        $this->assertFalse($releaseFresh->isApprovedForBroadcast());
        $this->assertNull($releaseFresh->audio_path);

        // 3. Carpeta Dropbox sin elección arbitraria
        $lFolder = $byUrl[$urls['dropbox_folder']]->fresh();
        $this->assertSame(PressMaterialLink::STATUS_PENDING, $lFolder->status);
        $this->assertTrue($lFolder->requires_manual_selection);

        // 4. HTML rechazado
        $lHtml = $byUrl[$urls['html_instead']]->fresh();
        $this->assertSame(PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE, $lHtml->status);
        $this->assertNull($lHtml->storage_path);
        $this->assertStringContainsString('HTML', (string) $lHtml->last_result_reason);

        // 5. Permiso / contraseña
        $this->assertSame(PressMaterialLink::STATUS_AUTH_OR_PASSWORD_REQUIRED, $byUrl[$urls['auth_403']]->fresh()->status);
        $this->assertSame(PressMaterialLink::STATUS_AUTH_OR_PASSWORD_REQUIRED, $byUrl[$urls['auth_html']]->fresh()->status);

        // 6. Caducado
        $this->assertSame(PressMaterialLink::STATUS_EXPIRED, $byUrl[$urls['expired_410']]->fresh()->status);

        // 7. SSRF bloqueado
        $this->assertSame(PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE, $byUrl[$urls['ssrf_loopback']]->fresh()->status);
        $this->assertSame(PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE, $byUrl[$urls['ssrf_metadata']]->fresh()->status);
        Http::assertNotSent(static fn ($req): bool => str_contains($req->url(), '127.0.0.1') || str_contains($req->url(), '169.254.169.254'));

        // 8. Tamaño excesivo y script ejecutable rechazados
        $this->assertSame(PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE, $byUrl[$urls['oversize']]->fresh()->status);
        $this->assertSame(PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE, $byUrl[$urls['php_disguised']]->fresh()->status);

        // 9. Carpeta múltiple detectada desde HTML sin escoger disco
        $lMultiHtml = $byUrl[$urls['multi_folder_html']]->fresh();
        $this->assertSame(PressMaterialLink::STATUS_PENDING, $lMultiHtml->status);
        $this->assertTrue($lMultiHtml->requires_manual_selection);
        $this->assertSame(['Album One (2026)', 'Album Two EP'], $lMultiHtml->folder_inventory);

        // 10. ZIP guardado privado sin extraer
        $lZip = $byUrl[$urls['zip_no_extract']]->fresh();
        $this->assertSame(PressMaterialLink::STATUS_DOWNLOADED_VERIFIED, $lZip->status);
        $this->assertSame('application/zip', $lZip->detected_mime);

        // 11. Fallo temporal programa próximo reintento, no rechaza y se recupera luego
        $lFlaky = $byUrl[$urls['flaky']]->fresh();
        $this->assertSame(PressMaterialLink::STATUS_TEMPORARY_FAILURE, $lFlaky->status);
        $this->assertSame(1, $lFlaky->attempts);
        $this->assertNotNull($lFlaky->next_retry_at);

        // No elegible antes del backoff
        $secondEarly = $downloader->processBatch(20);
        $this->assertSame(0, $secondEarly['processed']);

        // Avanzar reloj pasado Retry-After y recuperar con éxito
        Carbon::setTestNow(now()->addMinutes(5));
        $thirdRun = $downloader->processBatch(20);
        $this->assertSame(1, $thirdRun['processed']);
        $this->assertSame(PressMaterialLink::STATUS_DOWNLOADED_VERIFIED, $lFlaky->fresh()->status);

        // 12. WeTransfer queda en integration_pending sin petición HTTP alguna
        $this->assertSame(PressMaterialLink::STATUS_INTEGRATION_PENDING, $byUrl[$urls['wetransfer_manual']]->fresh()->status);
        Http::assertNotSent(static fn ($req): bool => str_contains($req->url(), 'we.tl'));
    }

    public function test_admin_ui_protected_download_editorial_telegram_deduplication_and_disabled_command_guards(): void
    {
        $validMp3 = "ID3\x03\x00\x00\x00\x00\x00\x20" . str_repeat("\xFF\xFB\x90\x00", 300);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 911]], 200),
            'cdn.example.test/private-press-audio.mp3*' => Http::response($validMp3, 200, [
                'Content-Type' => 'audio/mpeg',
                'Content-Disposition' => 'attachment; filename="promo-song.mp3"',
            ]),
        ]);

        $release = $this->createPendingRelease('Admin Panel Release', 'Rock Band');
        $post = Post::create([
            'title' => 'Noticia Banda X con Material',
            'slug' => 'noticia-banda-x-material',
            'content' => 'Contenido editorial seguro.',
            'excerpt' => 'Resumen editorial.',
            'status' => 'draft',
            'is_published' => false,
            'source_subject' => 'Banda X - Comunicado',
        ]);

        $linksForRelease = app(PressMaterialLinkExtractor::class)->extract(
            "Audio: https://cdn.example.test/private-press-audio.mp3?token=HIDDEN999\nWeTransfer: https://we.tl/t-attention123"
        );
        app(PressMaterialRegistryService::class)->registerForDelivery($release, $linksForRelease, 'press.sevenrockradio@gmail.com');

        $linksForPost = app(PressMaterialLinkExtractor::class)->extract(
            'Press kit: https://mega.nz/file/NEWSFILE#MEGANEWSTOKEN'
        );
        app(PressMaterialRegistryService::class)->registerForDelivery($post, $linksForPost, 'sevenrockradio@gmail.com');

        // Cuando está desactivado en config, el comando no descarga por lotes ni envía correos a agencias
        config(['services.press_materials.enabled' => false]);
        Artisan::call('press-materials:process', ['--limit' => 10]);
        $this->assertStringContainsString('disabled', Artisan::output());

        // Con flag activo, descarga el archivo directo permitido
        config(['services.press_materials.enabled' => true]);
        Artisan::call('press-materials:process', ['--limit' => 10]);

        $downloadedLink = $release->pressMaterialLinks()->where('provider', 'direct_file')->firstOrFail();
        $this->assertSame(PressMaterialLink::STATUS_DOWNLOADED_VERIFIED, $downloadedLink->status);

        // Acceso protegido a descarga: invitado / no-admin bloqueados
        $this->get(route('admin.press-materials.download', $downloadedLink))->assertRedirect();
        $nonAdmin = User::factory()->create(['is_admin' => false]);
        $this->actingAs($nonAdmin)->get(route('admin.press-materials.download', $downloadedLink))->assertForbidden();

        // Admin descarga archivo privado comprobado sin exponer token ni URL privada en HTML
        $admin = User::factory()->create(['is_admin' => true]);
        $downloadRes = $this->actingAs($admin)->get(route('admin.press-materials.download', $downloadedLink));
        $downloadRes->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->actingAs($admin)
            ->get(route('admin.new-releases.edit', $release))
            ->assertOk()
            ->assertSee('Material de Prensa Privado', false)
            ->assertDontSee('HIDDEN999', false);

        $this->actingAs($admin)
            ->get(route('admin.press-materials.index'))
            ->assertOk()
            ->assertSee('Matriz Declarada de Servicios y Capacidades', false)
            ->assertDontSee('MEGANEWSTOKEN', false);

        $this->actingAs($admin)
            ->getJson(route('admin.editorial.quick-view', $post))
            ->assertOk()
            ->assertJsonPath('data.press_materials.0.provider', 'mega')
            ->assertJsonMissingPath('data.press_materials.0.encrypted_url');

        // Aviso Telegram editorial: único, incluye link admin, omite URLs privadas/tokens, nunca repite
        $notifier = app(PressMaterialTelegramNotifier::class);
        $firstTg = $notifier->sendPendingAttentionSummary();
        $this->assertTrue($firstTg['sent']);
        $this->assertSame(2, $firstTg['count']);

        Http::assertSent(static function ($request): bool {
            $text = (string) ($request['text'] ?? '');

            return str_contains($request->url(), 'sendMessage')
                && str_contains($text, '/admin/new-releases/')
                && str_contains($text, '/admin/editorial')
                && ! str_contains($text, 'we.tl')
                && ! str_contains($text, 'mega.nz')
                && ! str_contains($text, 'MEGANEWSTOKEN')
                && ! str_contains($text, 'HIDDEN999');
        });

        // Segunda llamada inmediata no duplica aviso
        $secondTg = $notifier->sendPendingAttentionSummary();
        $this->assertFalse($secondTg['sent']);
        $this->assertSame('no_pending_items', $secondTg['reason']);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();

        // Verificar que la programación en console.php existe sin romper las existentes
        $events = collect(app(Schedule::class)->events())->map(fn ($e): string => (string) $e->command);
        $this->assertTrue($events->contains(fn ($c): bool => str_contains($c, 'press-materials:process')));
        $this->assertTrue($events->contains(fn ($c): bool => str_contains($c, 'releases:poll-intake')));
        $this->assertTrue($events->contains(fn ($c): bool => str_contains($c, 'emails:process-external-news')));

        // Matriz declarativa documentada incluye todos los servicios solicitados
        $matrixProviders = collect(PressMaterialProviderRegistry::matrix())->pluck('provider')->all();
        foreach ([
            'dropbox', 'google_drive', 'direct_file', 'onedrive', 'sharepoint', 'box',
            'wetransfer', 'smash', 'transfernow', 'swisstransfer', 'filemail',
            'mega', 'mediafire', 'haulix', 'disco', 'fatdrop', 'unknown_service',
        ] as $providerKey) {
            $this->assertContains($providerKey, $matrixProviders);
        }
    }

    private function createPendingRelease(string $title, string $artist): NewRelease
    {
        return NewRelease::withoutEvents(static fn (): NewRelease => NewRelease::query()->create([
            'title' => $title,
            'slug' => \Illuminate\Support\Str::slug($title . '-' . $artist . '-' . uniqid()),
            'artist_name' => $artist,
            'release_type' => 'album',
            'is_active' => false,
            'review_status' => NewRelease::REVIEW_PENDING,
            'security_status' => 'needs_review',
            'origin' => 'email',
        ]));
    }

    private function prepareNewsCircuitMocks(string $artist, string $title): ThemeSetting
    {
        ThemeSetting::clearCache();
        $settings = ThemeSetting::current();
        $settings->email_processing_enabled = true;
        $settings->email_auto_publish = true;
        $settings->email_daily_posts_limit = 5;
        $settings->external_news_intake_started_at = now()->subHours(2);
        $settings->external_news_notifications_enabled = false;
        $settings->external_news_promo_invite_enabled = false;
        $settings->save();
        $settings = $settings->fresh();

        $pipelineMock = Mockery::mock(EditorialAiPipeline::class);
        $pipelineMock->shouldReceive('process')->andReturn([
            'status' => 'draft_ready',
            'content_type' => 'musical_news',
            'is_rectification' => false,
            'is_under_embargo' => false,
            'embargo_until' => null,
            'publish_permitted_at' => now(),
            'consistency' => ['is_consistent' => true, 'discrepancies' => []],
            'stage1_facts' => [
                'artist_name' => $artist,
                'release_title' => $title,
                'verified_evidence' => [
                    'spotify_url' => 'https://open.spotify.com/album/4uLU6hMCjMI75M1A2tKUQC',
                ],
            ],
            'draft' => [
                'title' => "{$artist}: {$title}",
                'excerpt' => "{$artist} confirma {$title}.",
                'content' => "<p>{$artist} anuncia detalles oficiales de {$title} con fechas confirmadas.</p>",
            ],
        ]);
        $this->app->instance(EditorialAiPipeline::class, $pipelineMock);

        $imageMock = Mockery::mock(PostImageResolver::class);
        $imageMock->shouldReceive('resolveForPost')->andReturn([
            'url' => '/storage/posts/news-band.jpg',
            'source' => 'attachment',
            'credit' => 'Press',
        ]);
        $this->app->instance(PostImageResolver::class, $imageMock);

        $safetyMock = Mockery::mock(EmailSafetyValidator::class)->makePartial();
        $safetyMock->shouldReceive('validatePublishableCoverImage')->andReturn([
            'is_safe' => true,
            'violation' => null,
            'normalized_path' => '/storage/posts/news-band.jpg',
        ]);
        $this->app->instance(EmailSafetyValidator::class, $safetyMock);

        return $settings;
    }

    public function test_failed_or_throwing_storage_put_never_marks_downloaded_and_recovers_cleanly_on_retry(): void
    {
        $validMp3 = "ID3\x03\x00\x00\x00\x00\x00\x20" . str_repeat("\xFF\xFB\x90\x00", 200);
        Http::fake([
            'cdn.example.test/*' => static fn () => Http::response($validMp3, 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        $release = $this->createPendingRelease('R2 Failure Test', 'Storage Band');
        $extracted = app(PressMaterialLinkExtractor::class)->extract(
            "Audio 1: https://cdn.example.test/fail-false.mp3?token=T_FALSE\nAudio 2: https://cdn.example.test/fail-throw.mp3?token=T_THROW"
        );
        $links = app(PressMaterialRegistryService::class)->registerForDelivery($release, $extracted, 'press.sevenrockradio@gmail.com')['links'];
        $linkFalse = $links[0];
        $linkThrow = $links[1];

        // 1. Storage::disk('r2_private')->put() devuelve false
        $failingDisk = Mockery::mock(FilesystemAdapter::class);
        $failingDisk->shouldReceive('put')->once()->andReturn(false);
        $failingDisk->shouldReceive('exists')->andReturn(false);
        Storage::set('r2_private', $failingDisk);

        $downloader = app(PressMaterialDownloadService::class);
        $resFalse = $downloader->processLink($linkFalse);
        $this->assertSame(PressMaterialLink::STATUS_TEMPORARY_FAILURE, $resFalse['status']);

        $freshFalse = $linkFalse->fresh();
        $this->assertSame(PressMaterialLink::STATUS_TEMPORARY_FAILURE, $freshFalse->status);
        $this->assertNull($freshFalse->storage_disk);
        $this->assertNull($freshFalse->storage_path);
        $this->assertNull($freshFalse->downloaded_at);
        $this->assertNull($freshFalse->file_sha256);
        $this->assertNotNull($freshFalse->next_retry_at);

        // 2. Storage::disk('r2_private')->put() lanza excepción con URL/token en mensaje
        $throwDisk = Mockery::mock(FilesystemAdapter::class);
        $throwDisk->shouldReceive('put')->once()->andThrow(
            new \RuntimeException('Upload error to https://cdn.example.test/fail-throw.mp3?token=SECRET_S3_TOKEN')
        );
        $throwDisk->shouldReceive('exists')->andReturn(false);
        Storage::set('r2_private', $throwDisk);

        $resThrow = $downloader->processLink($linkThrow);
        $this->assertSame(PressMaterialLink::STATUS_TEMPORARY_FAILURE, $resThrow['status']);
        $freshThrow = $linkThrow->fresh();
        $this->assertNull($freshThrow->storage_path);
        $this->assertNull($freshThrow->downloaded_at);
        $this->assertStringNotContainsString('SECRET_S3_TOKEN', (string) $freshThrow->last_result_reason);
        $this->assertStringNotContainsString('https://', (string) $freshThrow->last_result_reason);

        // 3. Recuperación posterior al restaurarse R2 privado y avanzar el reloj
        Storage::fake('r2_private');
        Carbon::setTestNow(now()->addMinutes(10));

        $resRecover = app(PressMaterialDownloadService::class)->processLink($freshFalse);
        $this->assertSame(PressMaterialLink::STATUS_DOWNLOADED_VERIFIED, $resRecover['status'], 'Recover failed: ' . $resRecover['reason']);
        $recovered = $linkFalse->fresh();
        $this->assertSame('r2_private', $recovered->storage_disk);
        $this->assertStringStartsWith('prensa/materiales/', (string) $recovered->storage_path);
        $this->assertTrue(Storage::disk('r2_private')->exists((string) $recovered->storage_path));
    }

    public function test_streaming_transfer_aborts_when_exceeding_limit_without_content_length_or_lying_header_and_cleans_temp_files(): void
    {
        config(['services.press_materials.max_file_size_bytes' => 4096]);

        $oversizePayload = "ID3\x03\x00\x00\x00\x00\x00\x20" . str_repeat("\xFF\xFB\x90\x00", 3000); // > 12 KB
        $tmpDir = storage_path('app/private/tmp');
        if (is_dir($tmpDir)) {
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . 'pml_*') ?: [] as $leftover) {
                @unlink($leftover);
            }
        }

        Http::fake([
            // Sin cabecera Content-Length
            'cdn.example.test/chunked-no-length.mp3' => Http::response($oversizePayload, 200, [
                'Content-Type' => 'audio/mpeg',
            ]),
            // Cabecera Content-Length mentirosa menor que el tamaño real
            'cdn.example.test/lying-length.mp3' => Http::response($oversizePayload, 200, [
                'Content-Type' => 'audio/mpeg',
                'Content-Length' => '512',
            ]),
        ]);

        $release = $this->createPendingRelease('Stream Limit Test', 'Limit Band');
        $extracted = app(PressMaterialLinkExtractor::class)->extract(
            "No CL: https://cdn.example.test/chunked-no-length.mp3\nLying CL: https://cdn.example.test/lying-length.mp3"
        );
        $links = app(PressMaterialRegistryService::class)->registerForDelivery($release, $extracted, 'press.sevenrockradio@gmail.com')['links'];

        $downloader = app(PressMaterialDownloadService::class);
        foreach ($links as $link) {
            $res = $downloader->processLink($link);
            $this->assertSame(PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE, $res['status']);
            $this->assertNull($link->fresh()->storage_path);
            $this->assertStringContainsString('tamaño excesivo', (string) $link->fresh()->last_result_reason);
        }

        $this->assertSame([], Storage::disk('r2_private')->allFiles());
        $this->assertSame([], glob($tmpDir . DIRECTORY_SEPARATOR . 'pml_*') ?: []);
    }

    public function test_connection_pins_validated_public_ip_per_hop_and_blocks_dns_rebinding_or_private_redirect(): void
    {
        $validMp3 = "ID3\x03\x00\x00\x00\x00\x00\x20" . str_repeat("\xFF\xFB\x90\x00", 200);

        // 1. Verificar que la conexión fija CURLOPT_RESOLVE con la IP pública validada sin redirecciones automáticas
        $dnsMock = Mockery::mock(PressMaterialDnsResolver::class);
        $dnsMock->shouldReceive('resolve')->with('www.dropbox.com')->andReturn(['93.184.216.34']);
        $dnsMock->shouldReceive('resolve')->with('dl.dropboxusercontent.com')->andReturn(['198.51.100.22']);
        $dnsMock->shouldReceive('resolve')->with('rebind.attacker.test')->andReturn(['10.0.0.15']);
        $this->app->instance(PressMaterialDnsResolver::class, $dnsMock);

        Http::fake([
            'www.dropbox.com/*' => Http::response('', 302, [
                'Location' => 'https://dl.dropboxusercontent.com/scl/fi/pinned/single.mp3?dl=1',
            ]),
            'dl.dropboxusercontent.com/*' => Http::response($validMp3, 200, [
                'Content-Type' => 'audio/mpeg',
            ]),
        ]);

        $release = $this->createPendingRelease('Pinned DNS Test', 'Safe DNS');
        $extracted = app(PressMaterialLinkExtractor::class)->extract(
            "Pinned: https://www.dropbox.com/s/pinned/single.mp3?rlkey=PINSECRET&dl=0\nRebind: https://rebind.attacker.test/files/track.mp3"
        );
        $links = app(PressMaterialRegistryService::class)->registerForDelivery($release, $extracted, 'press.sevenrockradio@gmail.com')['links'];

        $downloader = app(PressMaterialDownloadService::class);
        $okRes = $downloader->processLink($links[0]);
        $this->assertSame(PressMaterialLink::STATUS_DOWNLOADED_VERIFIED, $okRes['status']);

        Http::assertSent(static function ($request): bool {
            $opts = method_exists($request, 'options') ? [] : [];
            // Verificar URL y ausencia de peticiones al host interno
            return str_contains($request->url(), 'www.dropbox.com')
                || str_contains($request->url(), 'dl.dropboxusercontent.com');
        });

        // Verificar directamente que validateSafePublicTarget fija IP y bloquea IP privada en DNS rebinding
        $pinnedInfo = $downloader->validateSafePublicTarget('https://www.dropbox.com/s/pinned/single.mp3');
        $this->assertTrue($pinnedInfo['valid']);
        $this->assertSame('93.184.216.34', $pinnedInfo['resolved_ip']);
        $this->assertSame('www.dropbox.com', $pinnedInfo['host']);
        $this->assertSame(443, $pinnedInfo['port']);

        // 2. Host que resuelve a red privada 10.0.0.15 es bloqueado antes de hacer petición HTTP
        $rebindRes = $downloader->processLink($links[1]);
        $this->assertSame(PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE, $rebindRes['status']);
        Http::assertNotSent(static fn ($req): bool => str_contains($req->url(), 'rebind.attacker.test'));
    }

    public function test_http_exceptions_never_leak_signed_urls_or_tokens_in_reasons_logs_json_or_telegram(): void
    {
        Log::spy();

        $dnsMock = Mockery::mock(PressMaterialDnsResolver::class);
        $dnsMock->shouldReceive('resolve')->andReturn(['93.184.216.34']);
        $this->app->instance(PressMaterialDnsResolver::class, $dnsMock);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.telegram.org')) {
                return Http::response(['ok' => true, 'result' => ['message_id' => 999]], 200);
            }

            throw new ConnectionException(
                'cURL error 28: Timeout on https://www.dropbox.com/s/secret/track.mp3?rlkey=EXCEP_SECRET_999&st=TOK777#FRAG888'
            );
        });

        $release = $this->createPendingRelease('Exception Leak Test', 'No Leak');
        $extracted = app(PressMaterialLinkExtractor::class)->extract(
            'https://www.dropbox.com/s/secret/track.mp3?rlkey=EXCEP_SECRET_999&st=TOK777#FRAG888'
        );
        $link = app(PressMaterialRegistryService::class)->registerForDelivery($release, $extracted, 'press.sevenrockradio@gmail.com')['links'][0];

        // Agotar intentos para provocar estado de atención Telegram en temporary_failure
        $downloader = app(PressMaterialDownloadService::class);
        for ($i = 0; $i < 3; $i++) {
            Carbon::setTestNow(now()->addHours(3));
            $downloader->processLink($link->fresh());
        }

        $fresh = $link->fresh();
        $this->assertSame(PressMaterialLink::STATUS_TEMPORARY_FAILURE, $fresh->status);
        $this->assertStringNotContainsString('EXCEP_SECRET_999', (string) $fresh->last_result_reason);
        $this->assertStringNotContainsString('TOK777', (string) $fresh->last_result_reason);
        $this->assertStringNotContainsString('FRAG888', (string) $fresh->last_result_reason);
        $this->assertStringNotContainsString('dropbox.com/s/secret', (string) $fresh->last_result_reason);

        $jsonDump = json_encode($fresh->toArray());
        $this->assertStringNotContainsString('EXCEP_SECRET_999', (string) $jsonDump);
        $this->assertStringNotContainsString('TOK777', (string) $jsonDump);
        $this->assertStringNotContainsString('FRAG888', (string) $jsonDump);

        Log::shouldNotHaveReceived('warning', static function ($message, $context = []): bool {
            return str_contains(json_encode($context) . ' ' . $message, 'EXCEP_SECRET_999');
        });

        $tg = app(PressMaterialTelegramNotifier::class)->sendPendingAttentionSummary();
        $this->assertTrue($tg['sent']);

        Http::assertSent(static function ($req): bool {
            if (! str_contains($req->url(), 'api.telegram.org')) {
                return false;
            }
            $text = (string) ($req['text'] ?? '');

            return ! str_contains($text, 'EXCEP_SECRET_999')
                && ! str_contains($text, 'TOK777')
                && ! str_contains($text, 'FRAG888')
                && ! str_contains($text, 'dropbox.com');
        });
    }

    public function test_r2_private_verification_blocks_unverified_or_public_misconfig_without_fallback_and_preserves_legacy_local(): void
    {
        $validMp3 = "ID3\x03\x00\x00\x00\x00\x00\x20" . str_repeat("\xFF\xFB\x90\x00", 200);
        Http::fake([
            'cdn.example.test/*' => Http::response($validMp3, 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        $release = $this->createPendingRelease('R2 Verify Gate', 'Private Gate');
        $extracted = app(PressMaterialLinkExtractor::class)->extract('https://cdn.example.test/verify-gate.mp3');
        $link = app(PressMaterialRegistryService::class)->registerForDelivery($release, $extracted, 'press.sevenrockradio@gmail.com')['links'][0];

        $downloader = app(PressMaterialDownloadService::class);

        // 1. Falta verificar privacidad en Cloudflare (private_bucket_verified=false)
        config(['services.press_materials.private_bucket_verified' => false]);
        $resUnverified = $downloader->processBatch(10);
        $this->assertSame('storage_not_ready', $resUnverified['status']);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('r2_private')->allFiles());

        // 2. Bucket privado igual al bucket público
        config([
            'services.press_materials.private_bucket_verified' => true,
            'filesystems.disks.r2_private.bucket' => 'sevenrock-public-media',
        ]);
        $resSameBucket = $downloader->processLink($link);
        $this->assertSame(PressMaterialLink::STATUS_PENDING, $resSameBucket['status']);
        $this->assertStringContainsString('distinto del bucket público', $resSameBucket['reason']);

        // 3. Disco r2_private con URL pública configurada
        config([
            'filesystems.disks.r2_private.bucket' => 'sevenrock-private-press',
            'filesystems.disks.r2_private.url' => 'https://pub-bad.r2.dev',
        ]);
        $resPublicUrl = $downloader->processLink($link);
        $this->assertSame(PressMaterialLink::STATUS_PENDING, $resPublicUrl['status']);
        $this->assertStringContainsString('URL pública', $resPublicUrl['reason']);

        Http::assertNothingSent();

        // 4. Registro histórico previo guardado en 'local' sigue siendo descargable por admin; 'public' bloqueado (404)
        $legacyLocal = PressMaterialLink::query()->create([
            'linkable_type' => $release->getMorphClass(),
            'linkable_id' => $release->id,
            'url_hash' => hash('sha256', 'https://cdn.example.test/legacy-local.mp3'),
            'encrypted_url' => 'https://cdn.example.test/legacy-local.mp3',
            'redacted_url' => 'https://cdn.example.test/legacy-local.mp3',
            'host' => 'cdn.example.test',
            'provider' => 'direct_file',
            'provider_capability' => PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD,
            'status' => PressMaterialLink::STATUS_DOWNLOADED_VERIFIED,
            'storage_disk' => 'local',
            'storage_path' => 'press-materials/legacy/track.mp3',
            'original_filename' => 'legacy-track.mp3',
            'detected_mime' => 'audio/mpeg',
            'file_size_bytes' => strlen($validMp3),
        ]);
        Storage::disk('local')->put('press-materials/legacy/track.mp3', $validMp3);

        $unsafePublic = PressMaterialLink::query()->create([
            'linkable_type' => $release->getMorphClass(),
            'linkable_id' => $release->id,
            'url_hash' => hash('sha256', 'https://cdn.example.test/bad-public.mp3'),
            'encrypted_url' => 'https://cdn.example.test/bad-public.mp3',
            'redacted_url' => 'https://cdn.example.test/bad-public.mp3',
            'host' => 'cdn.example.test',
            'provider' => 'direct_file',
            'provider_capability' => PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD,
            'status' => PressMaterialLink::STATUS_DOWNLOADED_VERIFIED,
            'storage_disk' => 'public',
            'storage_path' => 'press-materials/bad/track.mp3',
        ]);
        Storage::disk('public')->put('press-materials/bad/track.mp3', $validMp3);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(route('admin.press-materials.download', $legacyLocal))->assertOk();
        $this->actingAs($admin)->get(route('admin.press-materials.download', $unsafePublic))->assertNotFound();
    }

    public function test_http_transport_uses_curl_handler_without_stream_handler_fallback_and_applies_curlopt_resolve_and_bounded_sink(): void
    {
        $tmpDir = storage_path('app/private/tmp');
        if (! is_dir($tmpDir)) {
            mkdir($tmpDir, 0700, true);
        }
        $tempPath = $tmpDir . DIRECTORY_SEPARATOR . 'pml_transport_test_' . bin2hex(random_bytes(6)) . '.tmp';
        touch($tempPath);

        try {
            $capturedDeprecations = [];
            $abortedOversize = false;
            $onOversize = static function () use (&$abortedOversize): void {
                $abortedOversize = true;
            };

            $spyFactory = new class(1) extends CurlFactory
            {
                public ?EasyHandle $capturedEasy = null;

                public bool $capturedHandleIsCurl = false;

                /** @var array<string, mixed> */
                public array $capturedOptions = [];

                public function create(RequestInterface $request, array $options): EasyHandle
                {
                    $easy = parent::create($request, $options);
                    $this->capturedEasy = $easy;
                    $this->capturedHandleIsCurl = $easy->handle instanceof \CurlHandle;
                    $this->capturedOptions = $options;
                    $this->release($easy);

                    throw new \RuntimeException('SPY_CURL_HANDLE_CAPTURED');
                }
            };

            $curlHandler = new CurlHandler(['handle_factory' => $spyFactory]);
            $pressHandler = new PressMaterialCurlHandler($tempPath, 2048, $onOversize, $curlHandler);

            $downloader = app(PressMaterialDownloadService::class);
            $pendingRequest = $downloader->buildPinnedCurlRequest(
                $pressHandler,
                'www.dropbox.com',
                443,
                '93.184.216.34',
                2048,
                15,
                $onOversize
            );

            // 1. Verificar por introspección que HandlerStack usa PressMaterialCurlHandler -> CurlHandler (sin StreamHandler)
            $stack = $pendingRequest->buildHandlerStack();
            $refStack = new \ReflectionObject($stack);
            $refHandlerProp = $refStack->getProperty('handler');
            $refHandlerProp->setAccessible(true);
            $baseHandler = $refHandlerProp->getValue($stack);

            $this->assertInstanceOf(PressMaterialCurlHandler::class, $baseHandler);
            $this->assertInstanceOf(CurlHandler::class, $baseHandler->innerHandler());

            $rawOptions = $pendingRequest->getOptions();
            $this->assertArrayNotHasKey('stream', $rawOptions);
            $this->assertFalse($rawOptions['allow_redirects']);
            $this->assertTrue($rawOptions['verify']);
            $this->assertSame('', $rawOptions['proxy']);
            $this->assertSame(['www.dropbox.com:443:93.184.216.34'], $rawOptions['curl'][CURLOPT_RESOLVE] ?? null);

            // 2. Ejecutar contra CurlFactory real instrumentada (sin tráfico externo) y detectar deprecaciones
            set_error_handler(static function (int $severity, string $message) use (&$capturedDeprecations): bool {
                if ($severity === E_USER_DEPRECATED) {
                    $capturedDeprecations[] = $message;

                    return true;
                }

                return false;
            });

            try {
                try {
                    $pendingRequest->get('https://www.dropbox.com/s/test/single.mp3?dl=1');
                    $this->fail('Se esperaba excepción sentinela antes de curl_exec.');
                } catch (\Throwable $e) {
                    $this->assertStringContainsString('SPY_CURL_HANDLE_CAPTURED', $e->getMessage());
                }
            } finally {
                restore_error_handler();
            }

            $this->assertSame([], $capturedDeprecations, 'Guzzle emitió deprecaciones en opciones cURL: ' . implode(' | ', $capturedDeprecations));
            $this->assertTrue($pressHandler->didInvokeCurl());
            $this->assertFalse($spyFactory->capturedOptions['stream']);
            $this->assertSame(['www.dropbox.com:443:93.184.216.34'], $spyFactory->capturedOptions['curl'][CURLOPT_RESOLVE] ?? null);
            $this->assertNotNull($spyFactory->capturedEasy);
            $this->assertTrue($spyFactory->capturedHandleIsCurl);
            $this->assertInstanceOf(BoundedPrivateFileStream::class, $spyFactory->capturedEasy->sink);

            // 3. Verificar corte inmediato de BoundedPrivateFileStream cuando supera maxBytes (sin Content-Length)
            $bounded = new BoundedPrivateFileStream($tempPath, 1024, $onOversize);
            $this->assertSame(600, $bounded->write(str_repeat('A', 600)));
            $this->assertSame(0, $bounded->write(str_repeat('B', 600)));
            $this->assertTrue($bounded->hasExceededLimit());
            $this->assertTrue($abortedOversize);
            $this->assertSame(600, $bounded->bytesWritten());
            $bounded->close();
            $this->assertLessThanOrEqual(1024, filesize($tempPath));

            // 4. Verificar que on_headers aborta inmediatamente ante Content-Length excesivo
            $abortedOversize = false;
            $this->expectException(PressMaterialOversizeException::class);
            try {
                ($rawOptions['on_headers'])(new Psr7Response(200, ['Content-Length' => '999999']));
            } finally {
                $this->assertTrue($abortedOversize);
            }
        } finally {
            @unlink($tempPath);
        }
    }

    public function test_unwritable_private_temp_directory_returns_controlled_temporary_failure_without_fallback_to_system_tmp(): void
    {
        $sandboxDir = storage_path('app/private/unwritable_test_' . bin2hex(random_bytes(4)));
        mkdir($sandboxDir, 0700, true);
        // 1. Archivo regular en lugar de directorio falla siempre
        $notADirPath = $sandboxDir . DIRECTORY_SEPARATOR . 'blocked_tmp_target';
        file_put_contents($notADirPath, 'not-a-directory');

        // 2. Directorio real con permisos 0500 (no escribible por www-data sin 0777)
        $readOnlyDir = $sandboxDir . DIRECTORY_SEPARATOR . 'readonly_tmp_dir';
        mkdir($readOnlyDir, 0500, true);

        $beforeSystemTmp = glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pml_*') ?: [];

        try {
            Http::fake();
            $release = $this->createPendingRelease('Temp Dir Guard', 'No Tmp Fallback');
            $extracted = app(PressMaterialLinkExtractor::class)->extract(
                "Audio 1: https://cdn.example.test/protected-track.mp3?token=SECRET_TMP_TOK\nAudio 2: https://cdn.example.test/protected-track-2.mp3?token=SECRET_TMP_TOK2"
            );
            $links = app(PressMaterialRegistryService::class)->registerForDelivery($release, $extracted, 'press.sevenrockradio@gmail.com')['links'];

            config(['services.press_materials.temp_dir' => $notADirPath]);
            $res = app(PressMaterialDownloadService::class)->processLink($links[0]);

            $this->assertSame(PressMaterialLink::STATUS_TEMPORARY_FAILURE, $res['status']);
            $fresh = $links[0]->fresh();
            $this->assertSame(PressMaterialLink::STATUS_TEMPORARY_FAILURE, $fresh->status);
            $this->assertSame(1, $fresh->attempts);
            $this->assertNotNull($fresh->next_retry_at);
            $this->assertNull($fresh->storage_path);
            $this->assertStringNotContainsString('SECRET_TMP_TOK', (string) $fresh->last_result_reason);
            $this->assertStringNotContainsString('https://', (string) $fresh->last_result_reason);

            // Directorio 0500 no escribible (ejecutando como www-data no-root)
            if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
                config(['services.press_materials.temp_dir' => $readOnlyDir]);
                $resRo = app(PressMaterialDownloadService::class)->processLink($links[1]);
                $this->assertSame(PressMaterialLink::STATUS_TEMPORARY_FAILURE, $resRo['status']);
                $this->assertSame(1, $links[1]->fresh()->attempts);
                $this->assertNull($links[1]->fresh()->storage_path);
            }

            Http::assertNothingSent();

            $afterSystemTmp = glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pml_*') ?: [];
            $this->assertSame($beforeSystemTmp, $afterSystemTmp, 'No debe existir fallback a sys_get_temp_dir().');
        } finally {
            @chmod($readOnlyDir, 0700);
            @rmdir($readOnlyDir);
            @unlink($notADirPath);
            @rmdir($sandboxDir);
        }
    }

    public function test_status_badge_classes_use_only_semantic_colors_across_all_statuses(): void
    {
        $forbiddenPattern = '/(#|emerald-|amber-|rose-|sky-|gray-|slate-|zinc-|red-|green-|blue-|white|black)/i';

        $cases = [
            [PressMaterialLink::STATUS_PENDING, false, 'info'],
            [PressMaterialLink::STATUS_PENDING, true, 'warning'],
            [PressMaterialLink::STATUS_DOWNLOADED_VERIFIED, false, 'success'],
            [PressMaterialLink::STATUS_AUTH_OR_PASSWORD_REQUIRED, false, 'warning'],
            [PressMaterialLink::STATUS_TEMPORARY_FAILURE, false, 'warning'],
            [PressMaterialLink::STATUS_INTEGRATION_PENDING, false, 'warning'],
            [PressMaterialLink::STATUS_EXPIRED, false, 'error'],
            [PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE, false, 'error'],
        ];

        foreach ($cases as [$status, $manual, $expectedSemantic]) {
            $link = new PressMaterialLink([
                'status' => $status,
                'requires_manual_selection' => $manual,
            ]);
            $classes = $link->statusBadgeClasses();

            $this->assertDoesNotMatchRegularExpression($forbiddenPattern, $classes);
            $this->assertStringContainsString($expectedSemantic, $classes);
        }
    }
}
