<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Support\ArchiveIdentifierAudit;
use App\Models\Post;
use App\Jobs\ProcessMp3Job;
use App\Models\MasterProgram;
use App\Models\RadioProgram;
use App\Models\Talent;
use App\Models\TalentSubscription;
use App\Mail\SubscriptionExpiredMail;
use App\Mail\SubscriptionRenewalMail;
use App\Services\FeaturedTalentService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use App\Support\PublicMediaUrl;
use App\Support\WordPressContent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('fix:posts', function () {
    $count = Post::where('title', 'like', '%font-family%')->update([
        'title' => 'Efemérides del Rock',
        'excerpt' => 'Efeméride recuperada.'
    ]);
    $this->info("Se arreglaron $count posts corruptos.");
})->purpose('Arregla los posts corruptos con CSS en el titulo');

Artisan::command('sevenrock:audit-archive-identifiers {--limit=200}', function () {
    $report = app(ArchiveIdentifierAudit::class)->buildReport((int) $this->option('limit'));

    $summary = $report['summary'];
    $this->info(sprintf(
        'Checked %d master programs and %d radio programs.',
        $summary['master_programs_checked'],
        $summary['radio_programs_checked']
    ));

    if (($summary['issues'] ?? 0) === 0) {
        $this->info('No archive identifier issues detected.');

        return 0;
    }

    $this->warn(sprintf('Found %d potential issue(s).', $summary['issues']));

    if ($report['master_programs'] !== []) {
        $this->line('');
        $this->line('Master programs');
        $this->table(
            ['ID', 'Name', 'Identifier', 'Issues', 'Status'],
            array_map(static fn (array $row): array => [
                $row['id'],
                $row['name'],
                $row['identifier'],
                implode(', ', $row['issues']),
                $row['status'] ?? '',
            ], $report['master_programs'])
        );
    }

    if ($report['radio_programs'] !== []) {
        $this->line('');
        $this->line('Radio programs');
        $this->table(
            ['ID', 'Title', 'Identifier', 'Remote path', 'Issues', 'Status'],
            array_map(static fn (array $row): array => [
                $row['id'],
                $row['name'],
                $row['identifier'],
                $row['remote_path'] ?? '',
                implode(', ', $row['issues']),
                $row['status'] ?? '',
            ], $report['radio_programs'])
        );
    }

    return 1;
})->purpose('Audit Archive.org identifiers and podcast metadata');

Artisan::command('podcast:refresh-catalog {--limit=20}', function (\App\Services\ArchiveOrgService $archiveOrgService) {
    $limit = max(1, min(60, (int) $this->option('limit')));
    $this->info("Refrescando catalogo de podcasts en segundo plano (limite: {$limit})...");
    $payload = $archiveOrgService->refreshCatalog($limit);
    $count = count($payload['episodes'] ?? []);
    $this->info("Catalogo actualizado correctamente. Total episodios: {$count}");

    return 0;
})->purpose('Actualiza en segundo plano el catalogo de podcasts desde Archive.org sin bloquear peticiones web');

Artisan::command('radioboss:test {--folder= : Carpeta remota destino (relativa al root del disco)} {--ext=mp3 : Extension del archivo de prueba} {--keep : No borra el archivo de prueba}', function () {
    $diskConfig = (array) config('filesystems.disks.radioboss', []);
    $host = trim((string) ($diskConfig['host'] ?? ''));
    $user = trim((string) ($diskConfig['username'] ?? ''));
    $root = (string) ($diskConfig['root'] ?? '/');
    $ssl = (bool) ($diskConfig['ssl'] ?? false);
    $passive = (bool) ($diskConfig['passive'] ?? true);
    $timeout = (int) ($diskConfig['timeout'] ?? 60);

    if ($host === '' || $user === '') {
        $this->error('Faltan credenciales. Configura RADIOBOSS_FTP_SERVER / RADIOBOSS_FTP_USER / RADIOBOSS_FTP_PASS en .env');

        return 1;
    }

    $this->line('RadioBOSS FTP test');
    $this->line('Host: ' . $host);
    $this->line('Root: ' . $root);
    $this->line('SSL (FTPS): ' . ($ssl ? 'true' : 'false'));
    $this->line('Passive: ' . ($passive ? 'true' : 'false'));
    $this->line('Timeout: ' . $timeout . 's');

    if (! $ssl) {
        $this->warn('Nota: si RadioBOSS exige TLS explicito, este test puede fallar hasta activar RADIOBOSS_FTP_SSL=true.');
    }

    $folderOption = trim((string) $this->option('folder'));
    $folder = $folderOption !== '' ? $folderOption : '__srr_ftp_test';
    $folder = str_replace('\\', '/', $folder);
    $folder = trim($folder, " \t\n\r\0\x0B/");
    $folder = str_replace('..', '', $folder);
    $folder = preg_replace('/[^A-Za-z0-9_\-\/]/', '', $folder) ?: '__srr_ftp_test';
    $folder = trim($folder, '/');
    $folder = $folder === '' ? '__srr_ftp_test' : $folder;

    $ext = trim((string) $this->option('ext')) ?: 'mp3';
    $ext = preg_replace('/[^A-Za-z0-9]/', '', $ext) ?: 'mp3';
    $fileName = '__srr_test_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(6)) . '.' . Str::lower($ext);
    $remotePath = $folder . '/' . $fileName;
    $payload = "ID3" . Str::random(128) . "\n";

    try {
        $disk = Storage::disk('radioboss');

        if (method_exists($disk, 'createDirectory')) {
            $disk->createDirectory($folder);
        }

        $this->line('Listando carpeta: ' . $folder);
        $files = $disk->files($folder);
        $this->line('OK. Archivos: ' . count($files));

        $this->line('Escribiendo: ' . $remotePath);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $payload);
        rewind($stream);
        $writeOk = $disk->writeStream($remotePath, $stream);
        fclose($stream);

        if ($writeOk === false) {
            $this->error('Fallo en writeStream() (retorno false).');

            return 1;
        }

        $this->line('Verificando exists(): ' . $remotePath);
        if (! $disk->exists($remotePath)) {
            $this->error('El archivo no aparece en exists(); revisa permisos/ruta/root.');

            return 1;
        }

        $this->line('Leyendo archivo de prueba...');
        $read = $disk->get($remotePath);
        if (! is_string($read) || $read === '') {
            $this->error('No se pudo leer el archivo (get() vacio/no string).');

            return 1;
        }

        if (! $this->option('keep')) {
            $this->line('Borrando archivo de prueba...');
            $disk->delete($remotePath);
            $this->line('OK. Borrado.');
        } else {
            $this->warn('keep=true: archivo dejado en remoto: ' . $remotePath);
        }

        $this->info('SUCCESS: Conexion y permisos OK.');

        return 0;
    } catch (\Throwable $e) {
        $this->error('FAIL: ' . $e->getMessage());
        $this->line('Tip: revisa RADIOBOSS_FTP_ROOT, permisos del usuario y RADIOBOSS_FTP_SSL/passive/timeout.');

        return 1;
    }
})->purpose('Prueba la conexion FTP a RadioBOSS');

Artisan::command('sevenrock:resolve-post-media {slug : Slug del post a inspeccionar}', function (string $slug) {
    $post = Post::query()->where('slug', $slug)->first();

    if (! $post) {
        $this->error('No existe un post con slug: ' . $slug);

        return 1;
    }

    $this->info('Post: ' . $post->title);
    $this->line('Slug: ' . $post->slug);
    $this->line('Featured image raw: ' . (string) ($post->featured_image ?? $post->featured_image_path ?? ''));
    $this->line('Featured image resolved: ' . $post->featured_image_url);

    $blocks = WordPressContent::toRenderableBlocks($post->content ?? []);
    $images = [];

    foreach ($blocks as $index => $blockHtml) {
        if (! is_string($blockHtml) || ! str_contains($blockHtml, '<img')) {
            continue;
        }

        if (! preg_match_all('/<img\b[^>]*src="([^"]*)"[^>]*alt="([^"]*)"[^>]*>/i', $blockHtml, $matches, PREG_SET_ORDER)) {
            continue;
        }

        foreach ($matches as $match) {
            $rawSrc = html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5);
            $alt = html_entity_decode($match[2] ?? '', ENT_QUOTES | ENT_HTML5);
            $resolved = PublicMediaUrl::normalizePublicUrl($rawSrc);
            $images[] = [
                'block' => $index + 1,
                'alt' => $alt,
                'raw' => $rawSrc,
                'resolved' => $resolved !== '' ? $resolved : '(no resuelto)',
            ];
        }
    }

    if ($images === []) {
        $this->warn('No se encontraron imágenes dentro del contenido renderizable.');

        return 0;
    }

    $this->table(
        ['Bloque', 'ALT', 'Raw src', 'Resolved URL'],
        array_map(static fn (array $row): array => [
            $row['block'],
            $row['alt'],
            $row['raw'],
            $row['resolved'],
        ], $images)
    );

    return 0;
})->purpose('Inspecciona la resolucion de imagenes legacy de un post');

Artisan::command('sevenrock:test-upload {--file= : Ruta relativa en storage/app/public del MP3 local} {--master-name=Seven Rock Test : Nombre del programa maestro temporal} {--folder=Programas : Carpeta FTP remota} {--archive=0 : 1 para sincronizar con Archive.org, 0 para omitirlo} {--keep-local=1 : 1 para conservar la copia local procesada}', function () {
    $storedPath = trim((string) $this->option('file'));

    if ($storedPath === '') {
        $this->error('Debes indicar --file=podcast-inbox/test/test.mp3');

        return 1;
    }

    if (! Storage::disk('public')->exists($storedPath)) {
        $this->error('No existe el MP3 local en storage/app/public: ' . $storedPath);

        return 1;
    }

    $masterName = trim((string) $this->option('master-name')) ?: 'Seven Rock Test';
    $folder = trim((string) $this->option('folder')) ?: 'Programas';
    $syncArchive = filter_var($this->option('archive'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    $syncArchive = $syncArchive ?? false;
    $keepLocalCopy = filter_var($this->option('keep-local'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    $keepLocalCopy = $keepLocalCopy ?? true;

    $master = MasterProgram::query()->firstOrCreate(
        ['nombre' => $masterName],
        [
            'conductor' => 'Seven Rock Test',
            'dia_transmision' => 'MARTES',
            'hora_transmision' => '17:00:00',
            'genero' => 'Metal',
            'ruta_ftp' => $folder,
            'activo' => true,
        ],
    );

    $episodeNumber = max(1, ((int) RadioProgram::query()->where('master_program_id', $master->id)->max('numero_episodio')) + 1);
    $radioProgram = RadioProgram::query()->create([
        'master_program_id' => $master->id,
        'titulo_programa' => (string) $master->nombre,
        'conductor' => (string) $master->conductor,
        'numero_episodio' => $episodeNumber,
        'fecha_emision' => Carbon::now()->toDateString(),
        'biografia_invitado' => 'TEST',
        'resena' => 'Upload test generado desde artisan.',
        'live_title' => 'Upload test ' . now()->format('Y-m-d H:i:s'),
        'live_description' => 'Upload test generado desde artisan.',
        'comentario_episodio' => 'Upload test generado desde artisan.',
        'archivo_mp3' => $storedPath,
        'enviado_radioboss' => false,
        'sync_archive_org' => $syncArchive,
        'caratula_programa' => null,
        'ruta_ftp_radioboss' => $folder,
        'dia_transmision' => (string) $master->dia_transmision,
        'genero_musical' => (string) $master->genero,
        'email_notificacion' => null,
    ]);

    $previousMailer = config('services.notifications.mailer');
    config(['services.notifications.mailer' => 'log']);

    try {
        ProcessMp3Job::dispatchSync($radioProgram->fresh(['masterProgram']) ?? $radioProgram, $storedPath, $keepLocalCopy);
    } catch (\Throwable $exception) {
        $radioProgram->refresh();
        $this->error('El upload de prueba falló: ' . $exception->getMessage());
        $this->line('RadioProgram ID: ' . $radioProgram->id);
        $this->line('archivo_mp3: ' . (string) $radioProgram->archivo_mp3);
        $this->line('enviado_radioboss: ' . var_export($radioProgram->enviado_radioboss, true));
        $this->line('archive_org_status: ' . (string) $radioProgram->archive_org_status);
        $this->line('delivery_status: ' . (string) ($radioProgram->delivery_status ?? ''));

        config(['services.notifications.mailer' => $previousMailer]);

        return 1;
    }

    $radioProgram->refresh();
    $this->info('Upload de prueba completado.');
    $this->line('RadioProgram ID: ' . $radioProgram->id);
    $this->line('archivo_mp3: ' . (string) $radioProgram->archivo_mp3);
    $this->line('enviado_radioboss: ' . var_export($radioProgram->enviado_radioboss, true));
    $this->line('radioboss_status: ' . (string) ($radioProgram->radioboss_status ?? ''));
    $this->line('archive_org_status: ' . (string) $radioProgram->archive_org_status);
    $this->line('delivery_status: ' . (string) ($radioProgram->delivery_status ?? ''));
    $this->line('delivery_last_error: ' . (string) ($radioProgram->delivery_last_error ?? ''));
    $this->line('delivery_metadata: ' . json_encode($radioProgram->delivery_metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    config(['services.notifications.mailer' => $previousMailer]);

    return 0;
})->purpose('Ejecuta un upload temporal real y muestra el estado guardado en radio_programs');

Artisan::command('talents:refresh-featured {--limit=6}', function () {
    $limit = max(1, (int) $this->option('limit'));
    $featuredIds = app(FeaturedTalentService::class)->getFeatured($limit)->pluck('id')->all();

    Talent::query()->update(['is_featured' => false]);

    if ($featuredIds !== []) {
        Talent::query()->whereIn('id', $featuredIds)->update(['is_featured' => true]);
    }

    $this->info('Featured talents refreshed: ' . count($featuredIds));

    return 0;
})->purpose('Refresh featured talents based on recent interactions');

// Process queue every minute

Schedule::command('queue:work', ['--stop-when-empty', '--timeout=3600'])->everyMinute()->withoutOverlapping();

// Publish scheduled posts every minute
Schedule::command('posts:publish-scheduled')->everyMinute();

// Publish dark Archive.org uploads after their broadcast date
Schedule::command('podcast:publish-archive')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/publish-archive.log'));

// Actualizar catalogo de podcasts en segundo plano cada 30 minutos
Schedule::command('podcast:refresh-catalog')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/podcast-catalog-refresh.log'));

// Reconcile stuck or partially completed podcast pipelines
Schedule::command('podcast:reconcile-pipeline', [
    '--limit' => 200,
    '--stale-minutes' => 120,
])
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/podcast-reconcile.log'));

// NOTA: podcast:restore-superseded-episode es una herramienta manual de recuperación bajo demanda;
// nunca debe ejecutarse automáticamente en cron para evitar reactivar episodios antiguos sobre entregas nuevas.

// Vigilancia de integridad de assets de diseño (cada 5 minutos, sin solapamiento)
Schedule::command('design:protect --monitor')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/design-protection.log'));

// Procesamiento periódico de entregas editoriales estructuradas DV-1 de Darth Vader (exclusivamente como borradores, cada 15 minutos, sin IA, sin solapamiento)
Schedule::command('emails:process --only-dv1')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/emails-process.log'));

// Circuito independiente de noticias externas y avisos breves (press.sevenrockradio@gmail.com y sevenrockradio@gmail.com)
Schedule::command('emails:process-external-news')
    ->cron('0 6,12,20 * * *')
    ->timezone('Europe/Madrid')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/external-news-intake.log'));

// Recuperación técnica acotada y reevaluación individual de imágenes pendientes (HTTP 429 / fallos temporales)
Artisan::command('editorial:recover-pending {--limit=8 : Máximo de piezas por ronda} {--post= : ID de una pieza concreta}', function () {
    $service = app(\App\Services\EditorialRecoveryService::class);
    $postId = $this->option('post');

    if ($postId !== null && $postId !== '') {
        $post = \App\Models\Post::find((int) $postId);
        if (! $post) {
            $this->error("Post #{$postId} no encontrado.");

            return 1;
        }
        $res = $service->reevaluatePost($post, isManualAction: false, attemptAutoPublish: true);
        $this->line(json_encode($res, JSON_UNESCAPED_UNICODE));

        return 0;
    }

    $limit = max(1, min(25, (int) $this->option('limit')));
    $summary = $service->runScheduledBatch($limit);
    $this->info("Recuperación editorial completada: procesadas={$summary['processed']}, imágenes_recuperadas={$summary['recovered']}, publicadas={$summary['published']}, reprogramadas={$summary['rescheduled']}, fallos={$summary['failed']}");

    return 0;
})->purpose('Recupera de forma acotada fallos técnicos temporales de imágenes y reevalúa piezas elegibles sin duplicar registros');

Schedule::command('editorial:recover-pending --limit=8')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/editorial-recover.log'));

// Recepción externa de programas (solo lectura IMAP, proceso separado de DV-1, cada 5 minutos sin solapamiento)
Schedule::command('external-programs:poll')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/external-programs-poll.log'));

// Recordatorios diarios y avisos de caducidad para programas externos pendientes
Schedule::command('external-programs:send-reminders')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/external-programs-reminders.log'));

// Rotate featured videos every Monday at 00:00 (legacy, not to be confused with the new rotator)
Schedule::command('videos:rotate-releases')
    ->weeklyOn(1, '00:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/videos-rotate.log'));

// Rotate featured video in the home page every Sunday at 23:50
Schedule::command('videos:rotate-featured')
    ->weeklyOn(0, '23:50')
    ->withoutOverlapping();

// Rutina de captacion de contactos (Lunes a las 04:30, hora valle)
Schedule::command('marketing:scrape-contacts --limit=500')
    ->weeklyOn(1, '04:30')
    ->withoutOverlapping();

// Envio automatico de avisos de airplay
Schedule::command('airplay:send-notices')->dailyAt('10:00')->timezone('America/Caracas');

// Gestión de vencimientos de talentos (ocultar a los 45d, purgar material a los 45+15d)
Schedule::command('talents:expire')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/talents-expire.log'));

// Avisos de suscripción de talentos (7d y 1d antes del vencimiento, y 3d antes de la purga de gracia)
Schedule::command('talents:send-expiry-warnings')
    ->dailyAt('09:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/talents-expiry-warnings.log'));

// Generación del informe semanal de audiencia (RadioBOSS + Cloudflare)
// PREPARADO Y DESACTIVADO TEMPORALMENTE (se habilitará al autorizar en producción):
// Schedule::command('audience:generate-weekly-report')
//     ->weeklyOn(1, '06:00')
//     ->timezone('Europe/Madrid')
//     ->withoutOverlapping()
//     ->appendOutputTo(storage_path('logs/audience-weekly-report.log'));

// Independent release summaries: manual approval remains mandatory.
Schedule::command('releases:telegram-digest')->everyFiveMinutes()->withoutOverlapping();

// Read-only intake; the service enforces configured mailbox, start date and authorized senders.
Schedule::command('releases:poll-intake')->everyFifteenMinutes()->withoutOverlapping();

Schedule::command('releases:notify-promoters')->everyFiveMinutes()->withoutOverlapping();

// Recuperación controlada de avisos privados fallidos a productores (sin reenviar estados inciertos)
Schedule::call(function (): void {
    app(\App\Services\ProducerTelegramNotificationService::class)->retryFailedNotifications();
})->name('producer-telegram-retry')->everyFiveMinutes()->withoutOverlapping();

// Descarga acotada y segura de material de prensa (independiente de la lectura de correo; inactiva si PRESS_MATERIALS_DOWNLOAD_ENABLED=false)
Schedule::command('press-materials:process --limit=10 --notify')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/press-materials.log'));
