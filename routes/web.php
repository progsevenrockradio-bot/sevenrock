<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Admin\AlbumController as AdminAlbumController;
use App\Http\Controllers\Admin\EventController as AdminEventController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\BandProfileController as AdminBandProfileController;
use App\Http\Controllers\Admin\GalleryImageController as AdminGalleryImageController;
use App\Http\Controllers\Admin\MasterProgramController as AdminMasterProgramController;
use App\Http\Controllers\Admin\OutreachController as AdminOutreachController;
use App\Http\Controllers\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Admin\VideoController as AdminVideoController;
use App\Http\Controllers\Admin\TalentAdminController as AdminTalentAdminController;
use App\Http\Controllers\Admin\ThemeSettingsController as AdminThemeSettingsController;
use App\Http\Controllers\Admin\AuditLogController as AdminAuditLogController;
use App\Http\Controllers\Admin\EditorialSupervisorController as AdminEditorialSupervisorController;
use App\Http\Controllers\Admin\PostTaxonomyController as AdminPostTaxonomyController;
use App\Http\Controllers\Admin\PostController as AdminPostController;
use App\Http\Controllers\Admin\CommentController as AdminCommentController;
use App\Http\Controllers\Admin\SongController as AdminSongController;
use App\Http\Controllers\Admin\PodcastUploadController as AdminPodcastUploadController;
use App\Http\Controllers\Admin\AdminPodcastDeliveryReportController;
use App\Http\Controllers\Admin\AdminPodcastPresignController;
use App\Http\Controllers\Admin\AdminPodcastChunkUploadController;
use App\Http\Controllers\Admin\ProgramCodeController as AdminProgramCodeController;
use App\Http\Controllers\Admin\NewReleaseController as AdminNewReleaseController;
use App\Http\Controllers\Admin\MarketingController as AdminMarketingController;
use App\Http\Controllers\Admin\AdminMediaKitController;
use App\Http\Controllers\LegacyWordPressUploadController;
use App\Http\Controllers\PostReactionController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\Talent\DashboardController as TalentDashboardController;
use App\Http\Controllers\Talent\AuthController as TalentAuthController;
use App\Http\Controllers\Talent\MediaController as TalentMediaController;
use App\Http\Controllers\Talent\ProfileController as TalentProfileController;
use App\Http\Controllers\Talent\ProductController as TalentProductController;
use App\Http\Controllers\Talent\SubscriptionController as TalentSubscriptionController;
use App\Http\Controllers\Talent\NotificationController as TalentNotificationController;
use App\Http\Controllers\Talent\AlbumController as TalentAlbumController;
use App\Http\Controllers\Talent\PublicProfileController as TalentPublicProfileController;
use App\Http\Controllers\Talent\VerificationController as TalentVerificationController;
use App\Http\Controllers\AffiliateAuthController;
use App\Http\Controllers\CommunityWallController;
use App\Http\Controllers\Admin\ContractController as AdminContractController;
use App\Http\Controllers\Admin\EmailTemplateController as AdminEmailTemplateController;
use App\Http\Controllers\Admin\AdminAirplayController;
use App\Http\Controllers\Admin\DirectEmailController as AdminDirectEmailController;
use App\Http\Controllers\Admin\EmailLogController as AdminEmailLogController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\ContractSigningController;
use App\Http\Controllers\SubmissionController;
use App\Http\Controllers\AudienceReportController;
use App\Http\Controllers\AudienceDailyReportController;

Route::controller(\App\Http\Controllers\Admin\ModerationController::class)->prefix('moderation')->name('admin.moderation.')->middleware('signed')->group(function (): void {
    Route::get('/{item}/approve-email', 'approveFromEmail')->name('approve-email')
        ->missing(function () { abort(403, 'El enlace ha caducado o el ítem no existe.'); });
    Route::get('/{item}/reject-email', 'rejectFromEmail')->name('reject-email')
        ->missing(function () { abort(403, 'El enlace ha caducado o el ítem no existe.'); });
});

Route::controller(AdminTalentAdminController::class)->prefix('talents')->name('admin.talents.')->middleware('signed')->group(function (): void {
    Route::get('/{talent}/approve-email', 'approveFromEmail')->name('approve-email')
        ->missing(function () { abort(403, 'El enlace ha caducado o el talento no existe.'); });
    Route::get('/{talent}/reject-email', 'rejectFromEmail')->name('reject-email')
        ->missing(function () { abort(403, 'El enlace ha caducado o el talento no existe.'); });
});

Route::get('/', [SiteController::class, 'home'])->name('home');
Route::get('/navidad/estado', [\App\Http\Controllers\ChristmasGalleryController::class, 'state'])->name('christmas.state');
Route::get('/navidad/vista-previa', [\App\Http\Controllers\ChristmasGalleryController::class, 'preview'])->name('christmas.preview');
Route::get('/navidad/imagen/{id}/{size}', [\App\Http\Controllers\ChristmasGalleryController::class, 'image'])->name('christmas.image');
Route::get('/navidad/homenaje/{id}', [\App\Http\Controllers\ChristmasGalleryController::class, 'show'])->name('christmas.show');
Route::get('/novedades-bandas/{slug}', [\App\Http\Controllers\BandNewsBriefController::class, 'show'])->name('band-news-briefs.show');
Route::get('/events', [SiteController::class, 'events'])->name('events');
Route::redirect('/eventos', '/events');
Route::get('/events/upcoming', [SiteController::class, 'upcomingEvents'])->name('events.upcoming');
Route::get('/events/past', [SiteController::class, 'pastEvents'])->name('events.past');
Route::get('/events/all', [SiteController::class, 'allEvents'])->name('events.all');
Route::get('/js_events/{slug}', [SiteController::class, 'eventSingle'])->name('events.single');
Route::get('/discography', [SiteController::class, 'discography'])->name('discography');
Route::redirect('/discografia', '/discography');
Route::get('/js_albums/{slug}', [SiteController::class, 'albumSingle'])->name('albums.single');
Route::get('/videos', [SiteController::class, 'videos'])->name('videos');
Route::get('/js_videos/{slug}', [SiteController::class, 'videoSingle'])->name('videos.single');
Route::get('/gallery', [SiteController::class, 'gallery'])->name('gallery');
Route::redirect('/galeria', '/gallery');
Route::get('/js_photo_albums/5', [SiteController::class, 'photoAlbum'])->name('gallery.green-day');
Route::get('/blog', [SiteController::class, 'blog'])->name('blog');
Route::get('/blog-standard', [SiteController::class, 'blogStandard'])->name('blog.standard');
Route::get('/blog/category/{slug}', [SiteController::class, 'blogCategory'])->name('blog.category');
Route::get('/blog/tag/{slug}', [SiteController::class, 'blogTag'])->name('blog.tag');
Route::get('/blog/archives/{year}/{month?}', [SiteController::class, 'blogDateArchive'])
    ->where([
        'year' => '\d{4}',
        'month' => '\d{2}',
    ])
    ->name('blog.archives');
Route::get('/legacy-wp-uploads/{path}', [LegacyWordPressUploadController::class, 'show'])
    ->where('path', '.*')
    ->name('legacy-wp-uploads.show');
Route::get('/{year}/{month}/{day}/{slug}', [SiteController::class, 'singlePost'])
    ->where(['year' => '\d{4}', 'month' => '\d{2}', 'day' => '\d{2}'])
    ->name('posts.single');
Route::get('/shop', [SiteController::class, 'shop'])->name('shop');
Route::get('/product/{slug}', [SiteController::class, 'productSingle'])->name('products.single');
Route::view('/enviar-noticias', 'pages.send-news')->name('news-submission-guide');
Route::get('/contact', [SiteController::class, 'contact'])->name('contact');
Route::post('/contact', [SiteController::class, 'contactSend'])->middleware(['throttle:contact-form', \App\Http\Middleware\PreventSpamWithHoneypot::class])->name('contact.send');
Route::post('/home-contact', [SiteController::class, 'homeContactSend'])->middleware(['throttle:contact-form', \App\Http\Middleware\PreventSpamWithHoneypot::class])->name('home.contact.send');
Route::get('/player/popup', [PlayerController::class, 'show'])->name('player.popup');
Route::get('/search', [SearchController::class, 'index'])->middleware('throttle:public-search')->name('search');
Route::view('/privacy-policy', 'pages.privacy-policy')->name('privacy-policy');
Route::view('/copyright-policy', 'pages.copyright-policy')->name('copyright-policy');
Route::get('/new-releases', [SiteController::class, 'newReleases'])->name('new-releases.index');
Route::redirect('/lanzamientos', '/new-releases');
Route::redirect('/nuevos-lanzamientos', '/new-releases');
Route::get('/lanzamientos/{slug}', static fn (string $slug) => redirect()->route('new-releases.single', ['slug' => $slug]));
Route::get('/nuevos-lanzamientos/{slug}', static fn (string $slug) => redirect()->route('new-releases.single', ['slug' => $slug]));
Route::get('/new-releases/{slug}', [SiteController::class, 'newReleaseSingle'])->name('new-releases.single');
Route::get('/colaboradores/{slug}', [SiteController::class, 'agencyPublicProfile'])->name('agency.public-profile');
Route::post('/posts/{post}/comments', [CommentController::class, 'store'])->middleware(['throttle:comment-submit', \App\Http\Middleware\PreventSpamWithHoneypot::class])->name('posts.comments.store');
Route::post('/posts/{post}/like', [PostReactionController::class, 'toggle'])->middleware('throttle:60,1')->name('posts.like');

// Consulta Diaria de Audiencia (RadioBOSS para conductores y público)
Route::controller(AudienceDailyReportController::class)->prefix('audiencia/diaria')->name('audience.daily')->middleware('throttle:30,1')->group(function (): void {
    Route::get('/', 'index');
    Route::get('/estado', 'status')->name('.status');
    Route::get('/pdf', 'downloadPdf')->name('.pdf');
});

// Informe Semanal de Audiencia (RadioBOSS + Cloudflare)
Route::controller(AudienceReportController::class)->prefix('audiencia')->name('audience.')->group(function (): void {
    Route::get('/informe-semanal', 'index')->name('report.latest');
    Route::get('/informe-semanal/pdf', 'downloadLatestPdf')->name('report.latest.pdf');
    Route::get('/historico', 'history')->name('history');
    Route::get('/{year}/semana-{week}', 'show')->name('report.show')->whereNumber(['year', 'week']);
    Route::get('/{year}/semana-{week}/pdf', 'downloadPdf')->name('report.pdf')->whereNumber(['year', 'week']);
});

Route::get("/programas", [SiteController::class, "programs"])->name("programs");
Route::get("/programas/track-play", [SiteController::class, "trackPlay"])->name("programs.track-play");
Route::get("/programas/{identifier}", [SiteController::class, "programDetail"])->name("programs.detail");

Route::get("/multimedia", [SiteController::class, "multimedia"])->name("multimedia");
Route::get('/sitemap.xml', [\App\Http\Controllers\SitemapController::class, 'xml'])->name('sitemap');

// ── Ficha pública de episodio y descarga autorizada ──────────────────────────
Route::get('/podcasts/{programSlug}/{episodeNumber}', [\App\Http\Controllers\PublicPodcastEpisodeController::class, 'show'])->name('public.podcasts.episode');
Route::get('/podcasts/{programSlug}/{episodeNumber}/descargar', [\App\Http\Controllers\PublicPodcastEpisodeController::class, 'download'])->name('public.podcasts.download');
Route::post('/podcasts/{programSlug}/{episodeNumber}/reproduccion', [\App\Http\Controllers\PublicPodcastEpisodeController::class, 'recordPlay'])->middleware('throttle:30,1')->whereNumber('episodeNumber')->name('public.podcasts.play');

// ─────────────────────────────────────────────────────────────────────────────
// PWA — Progressive Web App (experiencia móvil /app)
// ─────────────────────────────────────────────────────────────────────────────
Route::prefix('app')->name('pwa.')->group(function (): void {
    // ── Vistas principales ──────────────────────────────────────────────────
    Route::get('/',         [\App\Http\Controllers\PwaAppController::class, 'index'])->name('index');
    Route::get('/live',     [\App\Http\Controllers\PwaAppController::class, 'live'])->name('live');
    Route::get('/podcasts', [\App\Http\Controllers\PwaAppController::class, 'podcasts'])->name('podcasts');
    Route::get('/library',  [\App\Http\Controllers\PwaAppController::class, 'library'])->name('library');

    // ── Página offline (pre-cacheada por el Service Worker) ─────────────────
    Route::view('/offline', 'pwa.offline')->name('offline');

    // ── API JSON interna ─────────────────────────────────────────────────────
    Route::prefix('api')->name('api.')->middleware('throttle:120,1')->group(function (): void {
        // Now Playing — metadata del stream en vivo (polled cada ~15s)
        Route::get('/now-playing',   [\App\Http\Controllers\PwaAppController::class, 'nowPlaying'])->name('now-playing');

        // Recent Tracks — historial real de RadioBoss (polled cada ~30s)
        Route::get('/recent-tracks', [\App\Http\Controllers\PwaAppController::class, 'recentTracks'])->name('recent-tracks');
    });

    // ── Push Notifications (Web Push / VAPID) ───────────────────────────────
    Route::prefix('push')->name('push.')->group(function (): void {
        // Clave pública VAPID (la necesita el frontend para suscribirse)
        Route::get('/vapid-key', [\App\Http\Controllers\PwaPushController::class, 'vapidPublicKey'])->name('vapid-key');

        // Suscribir este dispositivo
        Route::post('/subscribe', [\App\Http\Controllers\PwaPushController::class, 'subscribe'])
            ->name('subscribe')
            ->middleware('throttle:10,1');

        // Desuscribir este dispositivo
        Route::delete('/unsubscribe', [\App\Http\Controllers\PwaPushController::class, 'unsubscribe'])
            ->name('unsubscribe')
            ->middleware('throttle:10,1');

        // Enviar alerta "En Vivo" a todos (webhook/admin)
        Route::post('/live-alert', [\App\Http\Controllers\PwaPushController::class, 'sendLiveAlert'])
            ->name('live-alert')
            ->middleware('throttle:5,1');
    });
});




// Rutas Públicas de Invitaciones de Programas
Route::controller(\App\Http\Controllers\GuestProgramController::class)->prefix('invitacion/programa')->name('invitation.program.')->middleware('signed')->group(function (): void {
    Route::get('/{invitation}', 'edit')->name('edit');
    Route::post('/{invitation}', 'update')->name('update');
});

// Enlace privado temporal para completar datos faltantes de un lanzamiento (sin requerir cuenta)
Route::controller(\App\Http\Controllers\ReleaseCompletionController::class)->prefix('lanzamientos/completar')->name('release-completion.')->middleware(['signed', 'throttle:10,1'])->group(function (): void {
    Route::get('/{token}', 'edit')->name('edit');
    Route::post('/{token}', 'update')->name('update');
});

// Confirmación y aprobación editorial de episodios de podcast desde correo (enlace firmado + versión exacta + administrador autenticado).
// El GET solo presenta la pantalla de confirmación; la aprobación se ejecuta exclusivamente mediante POST autenticado y autorizado como administrador.
Route::middleware(['signed', 'auth', 'admin'])->prefix('podcast-editorial/{radioProgram}')->name('podcast-editorial.email.')->group(function (): void {
    Route::get('/confirmar-aprobacion', [\App\Http\Controllers\Admin\AdminPodcastEditorialController::class, 'confirmEmailApproval'])->name('confirm');
    Route::post('/confirmar-aprobacion', [\App\Http\Controllers\Admin\AdminPodcastEditorialController::class, 'approveFromEmail'])->name('approve');
});

// Portal de conductores para entrega de episodios con revisión editorial (sin acceso a /admin).
Route::prefix('conductores')->name('conductor.')->group(function (): void {
    Route::get('/', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'entry'])->name('entry');

    Route::middleware('guest')->group(function (): void {
        Route::get('/login', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'showLogin'])->name('login');
        Route::post('/login', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'login'])->middleware('throttle:login')->name('login.store');
        Route::get('/forgot-password', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'showForgotPasswordForm'])->name('password.request');
        Route::post('/forgot-password', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'sendResetLinkEmail'])->middleware('throttle:6,1')->name('password.email');
        Route::get('/reset-password/{token}', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'showResetPasswordForm'])->name('password.reset');
        Route::post('/reset-password', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'resetPassword'])->middleware('throttle:6,1')->name('password.update');
    });

    Route::post('/logout', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'logout'])->middleware('auth')->name('logout');

    Route::middleware(['auth', 'conductor'])->prefix('entregas')->name('episodes.')->group(function (): void {
        Route::get('/', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'index'])->name('index');
        Route::get('/entregas-y-emisiones', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'deliveries'])->name('deliveries.index');
        Route::get('/entregas-y-emisiones/imprimir', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'deliveriesPrint'])->name('deliveries.print');
        Route::post('/presign', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'presign'])->name('presign');
        Route::get('/crear/{masterProgram?}', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'store'])->name('store');
        Route::get('/{radioProgram}', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'show'])->name('show');
        Route::get('/{radioProgram}/editar', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'edit'])->name('edit');
        Route::put('/{radioProgram}', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'update'])->name('update');
        Route::post('/{radioProgram}/reintentar-aviso', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'retryNotification'])->name('retry-notification');
        Route::get('/{radioProgram}/descargar', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'download'])->name('download');
        Route::post('/telegram/generar-enlace', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'generateTelegramLink'])->name('telegram.generate-link');
        Route::post('/telegram/toggle', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'toggleTelegramNotifications'])->name('telegram.toggle');
        Route::post('/telegram/desvincular', [\App\Http\Controllers\Conductor\ConductorEpisodeController::class, 'unlinkTelegram'])->name('telegram.unlink');
    });
});

// Rutas de restablecimiento de contraseña para el panel de administración.
// Se conservan por compatibilidad con enlaces existentes.
Route::get('/admin/forgot-password', [AdminAuthController::class, 'showLinkRequestForm'])->name('admin.password.request');
Route::post('/admin/forgot-password', [AdminAuthController::class, 'sendResetLinkEmail'])->middleware('throttle:6,1')->name('admin.password.email');
Route::get('/admin/reset-password/{token}', [AdminAuthController::class, 'showResetForm'])->name('admin.password.reset');
Route::post('/admin/reset-password', [AdminAuthController::class, 'reset'])->middleware('throttle:6,1')->name('admin.password.update');

Route::prefix('admin')->name('admin.')->middleware('guest')->group(function (): void {
    Route::get('/login', [AdminAuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:login')->name('login.store');
});

Route::middleware(['auth', 'admin'])->group(function (): void {
    Route::get('/admin/confirm-password', [AdminAuthController::class, 'showConfirmForm'])->name('password.confirm');
    Route::post('/admin/confirm-password', [AdminAuthController::class, 'confirm'])->middleware('throttle:6,1');
});

Route::prefix('admin')->name('admin.')->middleware(['auth', 'admin', 'audit', 'throttle:admin-actions'])->group(function (): void {
    Route::get('/totp/setup', [\App\Http\Controllers\Admin\TotpController::class, 'showSetup'])->name('totp.setup');
    Route::post('/totp/setup', [\App\Http\Controllers\Admin\TotpController::class, 'confirmSetup'])->middleware('throttle:6,1')->name('totp.setup.confirm');
    Route::get('/totp/challenge', [\App\Http\Controllers\Admin\TotpController::class, 'showChallenge'])->name('totp.challenge');
    Route::post('/totp/challenge', [\App\Http\Controllers\Admin\TotpController::class, 'verifyChallenge'])->middleware('throttle:6,1')->name('totp.challenge.verify');
    Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');

    Route::controller(\App\Http\Controllers\Admin\AdminTrackSubmissionController::class)->prefix('submissions')->name('submissions.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::patch('/{submission}/status', 'updateStatus')->name('updateStatus');
        Route::delete('/{submission}', 'destroy')->name('destroy');
        Route::get('/{submission}/download', 'download')->name('download');
        Route::post('/{submission}/publish', 'publishToHub')->name('publish');
        Route::post('/{submission}/retry-notice', 'retryNotice')->name('retryNotice');
        Route::post('/bulk-publish', 'bulkPublish')->name('bulkPublish');
        Route::patch('/{submission}/toggle-feed', 'toggleFeed')->name('toggleFeed');
        Route::post('/followups/{followup}/pause', 'pauseFollowup')->name('followups.pause');
        Route::post('/followups/{followup}/resume', 'resumeFollowup')->name('followups.resume');
        Route::post('/followups/{followup}/cancel', 'cancelFollowup')->name('followups.cancel');
        Route::post('/followups/{followup}/retry', 'retryFollowup')->name('followups.retry');
    });

    Route::controller(AdminPostController::class)->prefix('posts')->name('posts.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/media', 'uploadMedia')->name('media.store');
        Route::post('/', 'store')->name('store');
        Route::get('/{post}/edit', 'edit')->name('edit');
        Route::get('/{post}', fn (\App\Models\Post $post) => redirect()->route('admin.posts.edit', $post))->name('show');
        Route::put('/{post}', 'update')->name('update');
        Route::delete('/{post}', 'destroy')->name('destroy');
        Route::match(['POST', 'PUT'], '/{post}/retry-image', 'retryImage')->name('retry-image');
    });

    Route::controller(\App\Http\Controllers\Admin\ContentTrashController::class)->prefix('content-trash')->name('content-trash.')->group(function():void {
        Route::get('/', 'index')->name('index');
        Route::post('/posts/bulk', 'bulkTrashPosts')->name('posts.bulk-move');
        Route::post('/releases/bulk', 'bulkTrashReleases')->name('releases.bulk-move');
        Route::delete('/posts/{post}', 'trashPost')->name('posts.move');
        Route::delete('/releases/{newRelease}', 'trashRelease')->name('releases.move');
        Route::post('/posts/{post}/restore', 'restorePost')->withTrashed()->name('posts.restore');
        Route::post('/releases/{newRelease}/restore', 'restoreRelease')->withTrashed()->name('releases.restore');
    });

    // FASE 6: Bandeja Editorial, Fuentes e Incidencias
    Route::controller(\App\Http\Controllers\Admin\AdminEditorialController::class)->prefix('editorial')->name('editorial.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/{post}/quick-view', 'quickView')->name('quick-view');
        Route::post('/{post}/approve', 'approve')->name('approve');
        Route::post('/{post}/approve-urls', 'approveUrls')->name('approve-urls');
        Route::post('/{post}/schedule', 'schedule')->name('schedule');
        Route::post('/{post}/reject', 'reject')->name('reject');
        Route::post('/{post}/restore', 'restore')->name('restore');
        Route::post('/{post}/reevaluate', 'reevaluate')->name('reevaluate');
        Route::post('/{post}/hold', 'hold')->name('hold');
        Route::post('/bulk-action', 'bulkAction')->name('bulk-action');
        Route::post('/telegram-alerts-toggle', 'toggleTelegramAlerts')->name('telegram-alerts-toggle');

        Route::controller(\App\Http\Controllers\Admin\AdminEditorialSourceController::class)->prefix('sources')->name('sources.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::patch('/{source}/status', 'updateStatus')->name('update-status');
            Route::put('/{source}', 'update')->name('update');
        });

        Route::controller(\App\Http\Controllers\Admin\AdminImageOriginController::class)->prefix('image-origins')->name('image-origins.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::put('/{origin}', 'update')->name('update');
            Route::patch('/{origin}/toggle', 'toggle')->name('toggle');
            Route::delete('/{origin}', 'destroy')->name('destroy');
        });

        Route::controller(\App\Http\Controllers\Admin\AdminEditorialIncidentController::class)->prefix('incidents')->name('incidents.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/{incident}/diff', 'diff')->name('diff');
            Route::post('/{incident}/resolve', 'resolve')->name('resolve');
        });
    });

    Route::controller(\App\Http\Controllers\Admin\AdminPressMaterialController::class)->prefix('press-materials')->name('press-materials.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/{pressMaterialLink}/download', 'download')->name('download');
        Route::post('/{pressMaterialLink}/retry', 'retry')->name('retry');
    });

    Route::controller(\App\Http\Controllers\Admin\ModerationController::class)->prefix('moderation')->name('moderation.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/{item}', 'show')->name('show');
        Route::post('/{item}/approve', 'approve')->name('approve');
        Route::post('/{item}/reject', 'reject')->name('reject');
    });

    Route::controller(AdminCommentController::class)->prefix('comments')->name('comments.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/{comment}/edit', 'edit')->name('edit');
        Route::put('/{comment}', 'update')->name('update');
        Route::post('/{comment}/approve', 'approve')->name('approve');
        Route::post('/{comment}/unapprove', 'unapprove')->name('unapprove');
        Route::delete('/{comment}', 'destroy')->name('destroy');
    });

    Route::controller(AdminEventController::class)->prefix('events')->name('events.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/single', 'preview')->name('single');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{event}/edit', 'edit')->name('edit');
        Route::put('/{event}', 'update')->name('update');
        Route::delete('/{event}', 'destroy')->name('destroy');
    });

    Route::controller(AdminNewReleaseController::class)->prefix('new-releases')->name('new-releases.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::post('/intake/settings', 'updateIntakeSettings')->name('intake.settings');
        Route::post('/intake/senders', 'storeIntakeSender')->name('intake.senders.store');
        Route::patch('/intake/senders/{sender}/toggle', 'toggleIntakeSender')->name('intake.senders.toggle');
        Route::delete('/intake/senders/{sender}', 'destroyIntakeSender')->name('intake.senders.destroy');
        Route::get('/{newRelease}/edit', 'edit')->name('edit');
        Route::get('/{newRelease}/publication-notice', 'publicationNoticePreview')->name('publication-notice');
        Route::put('/{newRelease}', 'update')->name('update');
        Route::delete('/{newRelease}', 'destroy')->name('destroy');
        Route::post('/{newRelease}/approve', 'approve')->name('approve');
        Route::post('/{newRelease}/reject', 'reject')->name('reject');
        Route::post('/{newRelease}/return-to-review', 'returnToReview')->name('return-to-review');
        Route::post('/{newRelease}/approve-broadcast', 'approveBroadcast')->name('approve-broadcast');
        Route::post('/{newRelease}/request-missing-data', 'requestMissingData')->name('request-missing-data');
    });

    Route::controller(AdminThemeSettingsController::class)->prefix('settings')->name('settings.')->middleware('role:Super Admin')->group(function (): void {
        Route::get('/', 'edit')->middleware('password.confirm')->name('edit');
        Route::get('/manual', 'manual')->withoutMiddleware('role:Super Admin')->name('manual');
        Route::get('/manual/pdf', 'manualPdf')->withoutMiddleware('role:Super Admin')->name('manual.pdf');
        Route::put('/', 'update')->middleware('password.confirm')->name('update');
        Route::post('/send-test-email', 'sendTestEmail')->name('send-test-email');
    });

    Route::controller(AdminAuditLogController::class)->prefix('audit-logs')->name('audit-logs.')->middleware('role:Super Admin')->group(function (): void {
        Route::get('/', 'index')->name('index');
    });

    Route::controller(AdminEditorialSupervisorController::class)->prefix('editorial-supervisor')->name('editorial-supervisor.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/toggle', 'toggle')->name('toggle');
        Route::post('/run', 'run')->name('run');
        Route::post('/findings/{finding}/review', 'reviewFinding')->name('findings.review');
    });

    Route::controller(AdminPostTaxonomyController::class)->prefix('taxonomies')->name('taxonomies.')->group(function (): void {
        Route::get('/{taxonomy}/edit', 'edit')->name('edit');
        Route::post('/', 'store')->name('store');
        Route::put('/{taxonomy}', 'update')->name('update');
        Route::delete('/{taxonomy}', 'destroy')->name('destroy');
    });

    Route::get('/muro-del-rock/preview', [TalentPublicProfileController::class, 'preview'])->name('muro.preview');

    Route::controller(AdminMasterProgramController::class)->prefix('master-programs')->name('master-programs.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/reporte', 'report')->name('report');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/parrilla', 'grid')->name('grid');
        Route::get('/{masterProgram}/edit', 'edit')->name('edit');
        Route::put('/{masterProgram}', 'update')->name('update');
        Route::delete('/{masterProgram}', 'destroy')->name('destroy');
    });

    Route::controller(\App\Http\Controllers\Admin\ProgramInvitationController::class)->prefix('master-programs/{masterProgram}/invitations')->name('master-programs.invitations.')->group(function (): void {
        Route::post('/', 'store')->name('store');
        Route::post('/{invitation}/send', 'sendEmail')->name('send');
    });

    Route::controller(\App\Http\Controllers\Admin\ProducerPortalInvitationController::class)->prefix('master-programs/{masterProgram}/portal-invitations')->name('master-programs.portal-invitations.')->group(function (): void {
        Route::post('/preview', 'preview')->name('preview');
        Route::post('/send', 'send')->name('send');
    });

    Route::prefix('programs')->name('programs.')->controller(AdminProgramCodeController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/export-pdf', 'exportPdf')->name('export-pdf');
        Route::post('/send-email', 'sendEmail')->name('send-email')->middleware('throttle:5,1');
        Route::get('/invitations', 'invitations')->name('invitations');
        Route::post('/{program}/generate-code', 'generateCode')->name('generate-code');
        Route::post('/{program}/send-invitation', 'sendInvitation')->name('send-invitation');
    });

    Route::controller(AdminPodcastUploadController::class)->prefix('podcast-uploads')->name('podcast-uploads.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/manual', 'manual')->name('manual');
        Route::get('/manual/pdf', 'manualPdf')->name('manual.pdf');
        Route::get('/publicados', 'published')->name('published');
        Route::get('/publicados/imprimir', 'publishedPrint')->name('published.print');
        Route::get('/estadisticas', [\App\Http\Controllers\Admin\PodcastStatisticsController::class, 'index'])->name('statistics');
        Route::get('/entregas-y-emisiones', [AdminPodcastDeliveryReportController::class, 'index'])->name('deliveries.index');
        Route::get('/entregas-y-emisiones/imprimir', [AdminPodcastDeliveryReportController::class, 'print'])->name('deliveries.print');
        Route::post('/conductor-portal/toggle', 'toggleConductorPortal')->name('conductor-portal.toggle');
        Route::get('/recent', 'recentUploadsFragment')->name('recent');
        Route::post('/presign', [AdminPodcastPresignController::class, 'presign'])->name('presign');
        Route::post('/chunk', [AdminPodcastChunkUploadController::class, 'uploadChunk'])->name('chunk');
        Route::post('/chunk/complete', [AdminPodcastChunkUploadController::class, 'completeChunk'])->name('chunk.complete');
        Route::post('/', 'store')->name('store');
        Route::post('/{radioProgram}/retry', 'retry')->name('retry');
        Route::get('/{radioProgram}/download', 'download')->name('download');
        Route::delete('/{id}', 'destroy')->name('destroy');

        Route::controller(\App\Http\Controllers\Admin\ExternalProgramDeliveryController::class)
            ->prefix('external-deliveries')
            ->name('external-deliveries.')
            ->group(function (): void {
                Route::post('/settings', 'updateSettings')->name('settings');
                Route::post('/manual', 'storeManual')->name('manual');
                Route::post('/{delivery}/assign-program', 'assignProgram')->name('assign-program');
                Route::post('/{delivery}/snooze', 'snooze')->name('snooze');
                Route::post('/{delivery}/mark-downloaded', 'markDownloaded')->name('mark-downloaded');
                Route::post('/{delivery}/discard', 'discard')->name('discard');
                Route::post('/{delivery}/retry-telegram', 'retryTelegram')->name('retry-telegram');
            });

        Route::controller(\App\Http\Controllers\Admin\AdminPodcastEditorialController::class)
            ->prefix('{radioProgram}/editorial')
            ->name('editorial.')
            ->group(function (): void {
                Route::get('/', 'show')->name('show');
                Route::put('/', 'update')->name('update');
                Route::post('/ai-proposal', 'requestAiProposal')->name('ai-proposal');
                Route::post('/proposal-decision', 'decideProposal')->name('proposal-decision');
                Route::post('/approve', 'approve')->name('approve');
                Route::post('/social-draft', 'generateSocialDraft')->name('social-draft');
                Route::post('/authorize-late-submission', 'authorizeLateSubmission')->name('authorize-late-submission');
                Route::post('/toggle-public-download', 'togglePublicDownload')->name('toggle-public-download');
            });
    });

    Route::controller(\App\Http\Controllers\Admin\PageCountdownController::class)->prefix('page-countdowns')->name('page-countdowns.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{pageCountdown}/edit', 'edit')->name('edit');
        Route::put('/{pageCountdown}', 'update')->name('update');
        Route::delete('/{pageCountdown}', 'destroy')->name('destroy');
    });

    Route::controller(AdminSongController::class)->prefix('songs')->name('songs.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{song}/edit', 'edit')->name('edit');
        Route::put('/{song}', 'update')->name('update');
        Route::delete('/{song}', 'destroy')->name('destroy');
    });

    Route::controller(AdminAlbumController::class)->prefix('albums')->name('albums.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{album}/edit', 'edit')->name('edit');
        Route::put('/{album}', 'update')->name('update');
        Route::delete('/{album}', 'destroy')->name('destroy');
    });

    Route::controller(AdminVideoController::class)->prefix('videos')->name('videos.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{video}/edit', 'edit')->name('edit');
        Route::put('/{video}', 'update')->name('update');
        Route::delete('/{video}', 'destroy')->name('destroy');
        Route::post('/{video}/toggle-manual', 'toggleManual')->name('toggle-manual');
    });

    Route::controller(AdminGalleryImageController::class)->prefix('gallery')->name('gallery.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{galleryImage}/edit', 'edit')->name('edit');
        Route::put('/{galleryImage}', 'update')->name('update');
        Route::delete('/{galleryImage}', 'destroy')->name('destroy');
    });

    Route::controller(AdminBandProfileController::class)->prefix('radio-artists')->name('radio-artists.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/search', 'search')->name('search');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::post('/{bandProfile}/auto-generate', 'autoGenerate')->name('auto-generate');
        Route::get('/{bandProfile}/edit', 'edit')->name('edit');
        Route::put('/{bandProfile}', 'update')->name('update');
        Route::delete('/{bandProfile}', 'destroy')->name('destroy');
    });

    Route::prefix('talents')->name('talents.')->group(function (): void {
        Route::get('/', [AdminTalentAdminController::class, 'index'])->name('index');
        Route::patch('/{talent}/toggle-featured', [AdminTalentAdminController::class, 'toggleFeatured'])->name('toggle-featured');
        Route::get('/media', [AdminTalentAdminController::class, 'media'])->name('media');
        Route::post('/media/{media}/approve', [AdminTalentAdminController::class, 'approveMedia'])->name('media.approve');
        Route::post('/media/{media}/reject', [AdminTalentAdminController::class, 'rejectMedia'])->name('media.reject');
        Route::post('/media/{media}/resend-notice', [AdminTalentAdminController::class, 'resendMediaApprovalNotice'])->name('media.resend-notice');
        Route::delete('/media/{media}', [AdminTalentAdminController::class, 'deleteMedia'])->name('media.destroy');
        Route::get('/{talent}/edit', [AdminTalentAdminController::class, 'edit'])->name('edit');
        Route::put('/{talent}', [AdminTalentAdminController::class, 'update'])->name('update');
        Route::post('/{talent}/renew', [AdminTalentAdminController::class, 'confirmRenewal'])->name('renew');
        Route::post('/{talent}/courtesy', [AdminTalentAdminController::class, 'grantCourtesy'])->name('courtesy');
        Route::post('/{talent}/subscriptions/{subscription}/refund', [AdminTalentAdminController::class, 'refundSubscription'])->name('subscriptions.refund');
        Route::post('/{talent}/suspend', [AdminTalentAdminController::class, 'suspend'])->name('suspend');
        Route::post('/{talent}/activate', [AdminTalentAdminController::class, 'activate'])->name('activate');
        Route::post('/{talent}/approve', [AdminTalentAdminController::class, 'approve'])->name('approve');
        Route::post('/{talent}/reject', [AdminTalentAdminController::class, 'reject'])->name('reject');
    });

    Route::controller(\App\Http\Controllers\Admin\PromoterCodeController::class)->prefix('talents/promoters')->name('talents.promoters.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::post('/{promoter}/expand', 'expand')->name('expand');
        Route::post('/{promoter}/renew', 'renew')->name('renew');
        Route::post('/{promoter}/send-email', 'sendEmail')->name('send-email');
        Route::post('/{promoter}/grant-courtesy', 'grantCollaboratorCourtesy')->name('grant-courtesy');
    });


    Route::controller(AdminOutreachController::class)->prefix('outreach')->name('outreach.')->group(function (): void {
        Route::get('/', 'index')->name('index');

        Route::get('/templates', 'templates')->name('templates.index');
        Route::get('/templates/create', 'templatesCreate')->name('templates.create');
        Route::post('/templates', 'templatesStore')->name('templates.store');
        Route::post('/templates/preview', 'templatePreview')->name('templates.preview');
        Route::get('/templates/{template}/edit', 'templatesEdit')->name('templates.edit');
        Route::put('/templates/{template}', 'templatesUpdate')->name('templates.update');
        Route::delete('/templates/{template}', 'templatesDestroy')->name('templates.destroy');
        Route::post('/send-test', 'sendTest')->name('send-test');

        Route::get('/contacts', 'contacts')->name('contacts.index');
        Route::get('/contacts/create', 'contactsCreate')->name('contacts.create');
        Route::post('/contacts/import', 'contactsImport')->name('contacts.import');
        Route::post('/contacts', 'contactsStore')->name('contacts.store');
        Route::get('/contacts/{contact}', 'contactsShow')->name('contacts.show');
        Route::get('/contacts/{contact}/edit', 'contactsEdit')->name('contacts.edit');
        Route::put('/contacts/{contact}', 'contactsUpdate')->name('contacts.update');

        Route::get('/campaigns', 'campaigns')->name('campaigns.index');
        Route::get('/campaigns/create', 'campaignsCreate')->name('campaigns.create');
        Route::post('/campaigns', 'campaignsStore')->name('campaigns.store');
        Route::get('/campaigns/{campaign}', 'campaignsShow')->name('campaigns.show');
    });

    Route::controller(AdminDirectEmailController::class)->prefix('direct-email')->name('direct-email.')->group(function (): void {
        Route::get('/', 'create')->name('create');
        Route::post('/send', 'send')->name('send');
    });

    Route::controller(AdminMarketingController::class)->prefix('marketing')->name('marketing.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/contacts', 'storeContact')->name('contacts.store');
        Route::delete('/contacts/{id}', 'deleteContact')->name('contacts.delete');
        Route::post('/contacts/scrape', 'triggerScrape')->name('contacts.scrape');
        Route::post('/run-worker', 'runQueueWorker')->name('run-worker');
        Route::post('/accounts', 'storeAccount')->name('accounts.store');
        Route::put('/accounts/{id}', 'updateAccount')->name('accounts.update');
        Route::delete('/accounts/{id}', 'deleteAccount')->name('accounts.delete');
        Route::get('/accounts/{id}/test', 'testConnection')->name('accounts.test');
        Route::post('/campaigns', 'storeCampaign')->name('campaigns.store');
    });

    Route::controller(AdminMediaKitController::class)->prefix('media-kit')->name('media-kit.')->group(function (): void {
        Route::get('/', 'showForm')->name('form');
        Route::post('/send', 'sendMediaKit')->name('send');
    });

    Route::prefix('contracts')->name('contracts.')->controller(AdminContractController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::post('/{contract}/send', 'send')->name('send');
        Route::get('/{contract}/download', 'download')->name('download');
        Route::delete('/{contract}', 'destroy')->name('destroy');
        Route::get('/{contract}', 'show')->name('show');
    });

    Route::prefix('email-templates')->name('email-templates.')->controller(AdminEmailTemplateController::class)->middleware('role:Super Admin')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/{path}/edit', 'edit')->name('edit');
        Route::put('/{path}', 'update')->name('update');
        Route::post('/test', 'sendTest')->name('test');
    });

    Route::prefix('email-logs')->name('email-logs.')->controller(AdminEmailLogController::class)->middleware('role:Super Admin')->group(function (): void {
        Route::get('/', 'index')->name('index');
    });

    Route::controller(AdminUserController::class)->prefix('users')->name('users.')->middleware('role:Super Admin')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{user}/edit', 'edit')->name('edit');
        Route::put('/{user}', 'update')->name('update');
        Route::delete('/{user}', 'destroy')->name('destroy');
    });

    Route::post('/logout', [AdminAuthController::class, 'logout'])->name('logout');
});

// Muro del Rock — Dirección pública principal y ficha informativa del Plan Básico
Route::get('/muro-del-rock/plan-basico', [TalentPublicProfileController::class, 'basicPlanInfo'])
    ->name('talents.plans.basic');
Route::get('/muro-del-rock/plan-pro', [TalentPublicProfileController::class, 'proPlanInfo'])
    ->name('talents.plans.pro');
Route::get('/muro-del-rock', [TalentPublicProfileController::class, 'index'])
    ->middleware('throttle:public-search')
    ->name('talents.explore');
Route::get('/muro-del-rock/{bandName}', [TalentPublicProfileController::class, 'show'])
    ->name('talents.show');

// Redirección compatible de /talentos hacia /muro-del-rock preservando query string
Route::get('/talentos', function (\Illuminate\Http\Request $request) {
    $qs = $request->getQueryString();
    return redirect()->to('/muro-del-rock' . ($qs ? '?' . $qs : ''), 301);
});

Route::prefix('talentos')->name('talents.')->group(function (): void {
    Route::get('/{talent}/og-image.png', [\App\Http\Controllers\TalentOgImageController::class, 'show'])->name('og-image');

    Route::post('/webhook/{gateway}', [TalentSubscriptionController::class, 'webhook'])->name('payment.webhook');

    Route::middleware('guest:talent')->group(function (): void {
        Route::get('/register', [TalentAuthController::class, 'showRegisterForm'])->name('register');
        Route::post('/register', [TalentAuthController::class, 'register'])->name('register.store')->middleware([\App\Http\Middleware\PreventSpamWithHoneypot::class, 'throttle:6,1']);
        Route::get('/login', [TalentAuthController::class, 'showLoginForm'])->name('login');
        Route::post('/login', [TalentAuthController::class, 'login'])->name('login.store')->middleware('throttle:login');
        Route::get('/forgot-password', [TalentAuthController::class, 'showForgotPasswordForm'])->name('password.request');
        Route::post('/forgot-password', [TalentAuthController::class, 'sendResetLinkEmail'])->name('password.email')->middleware('throttle:6,1');
        Route::get('/reset-password/{token}', [TalentAuthController::class, 'showResetPasswordForm'])->name('password.reset');
        Route::post('/reset-password', [TalentAuthController::class, 'resetPassword'])->middleware('throttle:6,1')->name('password.update');
    });

    Route::middleware(['talent'])->group(function (): void {
        Route::get('/email/verify', [TalentVerificationController::class, 'notice'])->name('verification.notice');
        Route::post('/email/verification-notification', [TalentVerificationController::class, 'resend'])->middleware('throttle:6,1')->name('verification.send');
        Route::get('/dashboard', [TalentDashboardController::class, 'index'])->name('dashboard');
        Route::prefix('store')->name('store.')->group(function (): void {
            Route::get('/', [TalentProductController::class, 'index'])->name('index');
            Route::get('/create', [TalentProductController::class, 'create'])->name('create');
            Route::post('/', [TalentProductController::class, 'store'])->name('store');
            Route::get('/{id}/edit', [TalentProductController::class, 'edit'])->name('edit');
            Route::post('/{id}', [TalentProductController::class, 'update'])->name('update');
            Route::delete('/{id}', [TalentProductController::class, 'destroy'])->name('destroy');
        });
        Route::get('/subscriptions/plans', [TalentSubscriptionController::class, 'selectPlan'])->name('subscriptions.plans');
        Route::post('/subscriptions/checkout', [TalentSubscriptionController::class, 'checkout'])->name('subscriptions.checkout');
        Route::get('/subscriptions/success', [TalentSubscriptionController::class, 'success'])->name('payment.success');
        Route::get('/subscriptions/cancel', [TalentSubscriptionController::class, 'cancel'])->name('payment.cancel');
        Route::get('/profile', [TalentProfileController::class, 'edit'])->name('profile');
        Route::put('/profile', [TalentProfileController::class, 'update'])->name('profile.update');
        Route::get('/notifications', [TalentNotificationController::class, 'edit'])->name('notifications.edit');
        Route::put('/notifications', [TalentNotificationController::class, 'update'])->name('notifications.update');
        Route::get('/media', [TalentMediaController::class, 'index'])->name('media.index');
        Route::post('/media/upload', [TalentMediaController::class, 'upload'])->name('media.upload');
        Route::post('/media', [TalentMediaController::class, 'store'])->name('media.store');
        Route::delete('/media/{id}', [TalentMediaController::class, 'destroy'])->name('media.destroy');
        Route::prefix('albums')->name('albums.')->group(function (): void {
            Route::get('/', [TalentAlbumController::class, 'index'])->name('index');
            Route::get('/create', [TalentAlbumController::class, 'create'])->name('create');
            Route::post('/', [TalentAlbumController::class, 'store'])->name('store');
            Route::get('/{id}/edit', [TalentAlbumController::class, 'edit'])->name('edit');
            Route::post('/{id}', [TalentAlbumController::class, 'update'])->name('update');
            Route::delete('/{id}', [TalentAlbumController::class, 'destroy'])->name('destroy');
        });
        Route::post('/logout', [TalentAuthController::class, 'logout'])->name('logout');
    });

    // Verificación de correo electrónico con enlace temporal firmado
    Route::get('/email/verify/{id}/{hash}', [TalentVerificationController::class, 'verify'])->name('verification.verify');

    // Rutas de entrega y descarga de medios con autorización estricta
    Route::get('/media/{id}/stream', [TalentMediaController::class, 'stream'])->name('media.stream');
    Route::get('/media/{id}/download', [TalentMediaController::class, 'download'])->name('media.download');

    Route::get('/{bandName}', function (string $bandName) {
        return redirect()->to('/muro-del-rock/' . rawurlencode($bandName), 301);
    })->name('show.legacy');
    Route::post('/{bandName}/like', [TalentPublicProfileController::class, 'like'])->name('like')->middleware('throttle:10,1');
    Route::post('/{bandName}/comment', [TalentPublicProfileController::class, 'comment'])->name('comment')->middleware([\App\Http\Middleware\PreventSpamWithHoneypot::class, 'throttle:5,1']);
});

Route::get('/diagnose-media', [\App\Http\Controllers\MediaDiagnosticController::class, 'show'])->name('admin.diagnose-media');

// Affiliate Auth Routes
Route::prefix('afiliados')->name('afiliados.')->group(function (): void {
    Route::middleware('guest:web')->group(function (): void {
        Route::get('/registro', [AffiliateAuthController::class, 'showRegisterForm'])->name('register');
        Route::post('/registro', [AffiliateAuthController::class, 'register'])->name('register.store')->middleware([\App\Http\Middleware\PreventSpamWithHoneypot::class, 'throttle:6,1']);
        Route::get('/login', [AffiliateAuthController::class, 'showLoginForm'])->name('login');
        Route::post('/login', [AffiliateAuthController::class, 'login'])->middleware('throttle:login')->name('login.store');
    });
    Route::post('/logout', [AffiliateAuthController::class, 'logout'])->name('logout')->middleware('auth:web');
});

// Agency Auth & Dashboard Routes
Route::prefix('agencias')->name('agency.')->group(function (): void {
    Route::middleware('guest:agency')->group(function (): void {
        Route::get('/login', [\App\Http\Controllers\Agency\AuthController::class, 'showLoginForm'])->name('login');
        Route::post('/login', [\App\Http\Controllers\Agency\AuthController::class, 'login'])->middleware('throttle:login')->name('login.store');
    });

    Route::middleware('auth:agency')->group(function (): void {
        Route::get('/dashboard', [\App\Http\Controllers\Agency\DashboardController::class, 'index'])->name('dashboard');
        Route::get('/profile', [\App\Http\Controllers\Agency\DashboardController::class, 'profile'])->name('profile');
        Route::put('/profile', [\App\Http\Controllers\Agency\DashboardController::class, 'updateProfile'])->name('profile.update');
        Route::get('/bands', [\App\Http\Controllers\Agency\DashboardController::class, 'bands'])->name('bands');
        Route::get('/bands/create', [\App\Http\Controllers\Agency\DashboardController::class, 'createBand'])->name('bands.create');
        Route::post('/bands', [\App\Http\Controllers\Agency\DashboardController::class, 'storeBand'])->name('bands.store');
        Route::get('/bands/{band}/edit', [\App\Http\Controllers\Agency\DashboardController::class, 'editBand'])->name('bands.edit');
        Route::put('/bands/{band}', [\App\Http\Controllers\Agency\DashboardController::class, 'updateBand'])->name('bands.update');
        Route::post('/logout', [\App\Http\Controllers\Agency\AuthController::class, 'logout'])->name('logout');
    });
});

// Community Wall & Benefits
Route::prefix('comunidad')->name('comunidad.')->group(function (): void {
    Route::middleware([\App\Http\Middleware\AuthenticateAnyGuard::class])->group(function (): void {
        Route::get('/muro', [CommunityWallController::class, 'muro'])->name('muro');
        Route::post('/muro', [CommunityWallController::class, 'post'])->name('muro.post');
        Route::get('/exclusivos', [CommunityWallController::class, 'exclusivos'])->name('exclusivos');
    });
});

// Contract Signing Routes
Route::prefix('contratos')->name('contratos.')->controller(ContractSigningController::class)->group(function (): void {
    Route::get('/firmar/{token}', 'show')->name('firmar');
    Route::post('/firmar/{token}', 'sign')->name('sign');
    Route::get('/exito/{token}', 'exito')->name('exito');
    Route::get('/descargar/{token}', 'download')->name('download');
});

// Rutas de Recepción de Maquetas (Track Submissions)
Route::get('/enviar-maqueta', [SubmissionController::class, 'create'])->name('submissions.create');
Route::post('/enviar-maqueta', [SubmissionController::class, 'store'])->name('submissions.store');

Route::get('/storage/{path}', function (string $path) {
    $publicRoot = realpath(storage_path('app/public'));
    $filePath = realpath(storage_path('app/public/' . $path));
    abort_unless($publicRoot && $filePath && is_file($filePath)
        && str_starts_with($filePath, $publicRoot . DIRECTORY_SEPARATOR), 404);
    return response()->file($filePath);
})->where('path', '.*')->name('local-storage-fallback');

Route::get('/descargar-app', [\App\Http\Controllers\AppDownloadController::class, 'download'])->name('app.download');

// Ruta de baja de correos de marketing
Route::get('/baja/{token}', function (\Illuminate\Http\Request $request, $token) {
    $contact = \App\Models\MarketingContact::where('unsubscribe_token', $token)->firstOrFail();
    
    if (!$contact->unsubscribed_at || $contact->is_active) {
        $contact->update([
            'is_active' => false,
            'unsubscribed_at' => $contact->unsubscribed_at ?? now(),
        ]);
    }

    app(\App\Services\SubmissionFollowupService::class)->cancelPendingForUnsubscribedEmail((string) $contact->email);

    return response('<html><body style="font-family: sans-serif; padding: 2rem; max-width: 600px; margin: auto; text-align: center;"><h2>Te hemos dado de baja</h2><p>No volverás a recibir nuestros correos promocionales.</p></body></html>');
})->name('marketing.unsubscribe')->middleware('signed');


Route::controller(AdminAirplayController::class)
    ->prefix('programacion')
    ->name('airplay.')
    ->middleware(['auth', 'admin'])
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/avisos', 'notices')->name('notices');
        Route::post('/avisos/enviar', 'sendNotices')->name('send-notices');
        Route::post('/token/generate', 'generateToken')->name('generate-token');
    });

// ─────────────────────────────────────────────────────────────────────────
// Entorno Local / Pruebas: Panel de Simulación del Reproductor
// ─────────────────────────────────────────────────────────────────────────
if (app()->environment(['local', 'testing'])) {
    Route::get('/dev/auto-login-admin', function () {
        $admin = \App\Models\User::where('is_admin', true)->first() ?? \App\Models\User::first();
        if ($admin) {
            \Illuminate\Support\Facades\Auth::login($admin);
            return redirect()->route('admin.dashboard');
        }
        return 'No admin user found';
    })->name('dev.auto-login-admin');
    Route::get('/dev/auto-login-talent', function () {
        $talent = \App\Models\Talent::firstOrFail();
        \Illuminate\Support\Facades\Auth::guard('talent')->login($talent);
        return redirect()->route('talents.media.index');
    })->name('dev.auto-login-talent');
    Route::get('/dev/player-scenario', [\App\Http\Controllers\Dev\PlayerScenarioController::class, 'index'])->name('dev.player-scenario');
    Route::post('/dev/player-scenario/set', [\App\Http\Controllers\Dev\PlayerScenarioController::class, 'setScenario'])->name('dev.player-scenario.set');
    Route::post('/dev/player-scenario/toggle-next-track', [\App\Http\Controllers\Dev\PlayerScenarioController::class, 'toggleNextTrack'])->name('dev.player-scenario.toggle-next');
}


require __DIR__.'/press-submissions.php';

require __DIR__.'/seo-legacy.php';

require __DIR__.'/ai-providers.php';

require __DIR__.'/radio-materials.php';
