<?php

namespace App\Http\Controllers;

use App\Http\Requests\ContactFormRequest;
use App\Models\Album;
use App\Models\BandNewsBrief;
use App\Models\Event;
use App\Models\GalleryImage;
use App\Models\MasterProgram;
use App\Models\Product;
use App\Models\Post;
use App\Models\PostReaction;
use App\Models\PostTaxonomy;
use App\Models\RadioProgram;
use App\Models\TalentAlbum;
use App\Models\ThemeSetting;
use App\Models\Video;
use App\Models\NewRelease;
use App\Models\Agency;
use App\Services\ArchiveOrgService;
use App\Support\HeadlineTickerService;
use App\Support\PublicMediaUrl;
use App\Support\ProgramScheduleService;
use App\Support\WordPressContent;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Mail;
use App\Mail\ContactMail;

class SiteController extends Controller
{
    public function home(ArchiveOrgService $archiveOrgService): View
    {
        $theme          = ThemeSetting::current();
        $latestPodcasts = $this->resolveHomePodcasts($archiveOrgService, $theme);
        $galleryImages  = $this->cachedGalleryImages(7, 15);
        $latestAlbum    = $this->cachedLatestAlbum(15);

        [$events, $newReleases, $agencies] = $this->homeCollections();
        [$noticiasRock, $efemerides]       = $this->homePosts();
        $featuredVideos = $this->safeValue(
            fn () => Video::query()->where('is_featured', true)->latest()->take(3)->get(),
            collect()
        );

        [$heroAutoSlides, $nextProgramData] = $this->buildHeroAutoSlides(
            $theme, $noticiasRock, $efemerides, $newReleases, $featuredVideos
        );

        $lowerNewsPosts = $this->latestPosts($noticiasRock, 15);
        $posts = array_slice($lowerNewsPosts, 0, 3);
        $carouselPosts = array_slice($lowerNewsPosts, 3, 12);

        return view('pages.home', [
            'christmasGallery' => app(\App\Services\ChristmasGallery::class)->snapshot(),
            'events'         => $events,
            'album'          => $latestAlbum,
            'featuredVideos' => $featuredVideos,
            'galleryImages'   => $galleryImages,
            'posts'           => $posts,
            'carouselPosts'   => $carouselPosts,
            'bandNewsBriefs'  => $this->homeBandNewsBriefs(),
            'noticiasRock'    => $noticiasRock,
            'efemerides'      => $efemerides,
            'newReleases'     => $newReleases,
            'nextProgram'     => $nextProgramData ?? $this->safeValue(
                fn () => app(ProgramScheduleService::class)->resolve(5),
                app(ProgramScheduleService::class)->fallback()
            ),
            'headlineTicker'  => $this->headlineTicker(),
            'featuredStories' => $this->safeValue(
                fn () => $theme->featuredStories(),
                ThemeSetting::defaults()['featured_stories'] ?? []
            ),
            'latestPodcasts'  => $latestPodcasts,
            'agencies'        => $agencies,
            'heroAutoSlides'  => $heroAutoSlides,
        ]);
    }

    /**
     * Resolve latest podcasts for the home page.
     *
     * @return array<string, mixed>
     */
    private function resolveHomePodcasts(ArchiveOrgService $archiveOrgService, ThemeSetting $theme): array
    {
        $payload = $this->safeValue(fn () => $archiveOrgService->homePodcastPayload(20), []);

        if (! is_array($payload) || empty($payload['episodes'] ?? [])) {
            return $theme->latestPodcasts();
        }

        return $payload;
    }

    /**
     * Fetch active brief band announcements for the «Novedades de bandas» strip.
     */
    private function homeBandNewsBriefs(): \Illuminate\Support\Collection
    {
        return $this->safeValue(function () {
            if (! Schema::hasTable('band_news_briefs')) {
                return collect();
            }

            BandNewsBrief::expireElapsed();

            return BandNewsBrief::query()
                ->visibleOnHome()
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->take(20)
                ->get();
        }, collect());
    }

    /**
     * Fetch home page collections: events, new releases, agencies.
     *
     * @return array{0: \Illuminate\Database\Eloquent\Collection, 1: \Illuminate\Database\Eloquent\Collection, 2: \Illuminate\Database\Eloquent\Collection}
     */
    private function homeCollections(): array
    {
        $events = $this->cachedEvents(
            'home-upcoming',
            fn () => Event::query()->published()->upcoming()->orderBy('starts_at')->limit(3)->get(),
            10
        );

        $newReleases = $this->safeValue(
            fn () => NewRelease::query()
                ->publiclyAccessible()
                ->where('show_in_feed', true)
                ->orderByRaw('COALESCE(published_at, created_at) DESC')
                ->orderByDesc('id')
                ->take(4)
                ->get(),
            collect()
        );

        $agencies = $this->safeValue(
            fn () => Agency::query()
                ->where('is_active', true)
                ->whereNotNull('logo_path')
                ->orderBy('sort_order')
                ->get(),
            collect()
        );

        return [$events, $newReleases, $agencies];
    }

    /**
     * Fetch news posts and rock ephemeris for the home page.
     *
     * @return array{0: \Illuminate\Database\Eloquent\Collection, 1: \Illuminate\Database\Eloquent\Collection}
     */
    private function homePosts(): array
    {
        $noticiasRock = $this->safeValue(
            function () {
                $query = Post::query()
                    ->with(['taxonomies', 'sanitizedMeta'])
                    ->published()
                    ->fromDarthVader()
                    ->whereNotNull('published_at')
                    ->where('published_at', '<=', now())
                    ->where(function ($q) {
                        $q->whereJsonContains('categories', 'Noticias Rock')
                          ->orWhereHas('taxonomies', fn ($t) => $t->where('name', 'Noticias Rock'));
                    })
                    ->where(function ($q): void {
                        $q->whereNull('categories')
                            ->orWhere('categories', 'not like', '%Hoy en el Rock%');
                    })
                    ->whereDoesntHave('taxonomies', fn ($t) => $t->where('name', 'Hoy en el Rock'))
                    ->where(function ($q): void {
                        $q->whereNull('content')->orWhere('content', 'not like', '%html,body,table%');
                    })
                    ->where(function ($q): void {
                        $q->whereNull('excerpt')
                            ->orWhere(function ($sub): void {
                                $sub->where('excerpt', 'not like', '%html,body,table%')
                                    ->where('excerpt', 'not like', '%mso-table-lspace%');
                            });
                    });

                if (Schema::hasTable('email_post_sanitized_meta')) {
                    $query->whereDoesntHave('sanitizedMeta', function ($mq): void {
                        $mq->where('element_id', 'like', '%-F%');
                    });
                }

                if (Schema::hasColumn('posts', 'status')) {
                    $query->where(function ($q): void {
                        $q->whereNull('status')
                            ->orWhereNotIn('status', ['draft', 'rejected', 'pending', 'pending_review', 'archived']);
                    });
                }

                $candidates = $query
                    ->orderByDesc('published_at')
                    ->orderByDesc('id')
                    ->take(15)
                    ->get();

                $selected = collect();
                $seenKeys = [];

                foreach ($candidates as $post) {
                    $storyKey = Post::normalizedStoryKey($post);
                    if ($storyKey !== '' && isset($seenKeys[$storyKey])) {
                        continue;
                    }
                    if ($storyKey !== '') {
                        $seenKeys[$storyKey] = true;
                    }
                    $selected->push($post);

                    if ($selected->count() >= 5) {
                        break;
                    }
                }

                return $selected;
            },
            collect()
        );

        $efemerides = $this->safeValue(
            function () {
                $tz = config('app.timezone', 'America/Caracas');
                $nowTz = \Carbon\Carbon::now($tz);
                $today = $nowTz->format('Y-m-d');

                $baseQuery = fn () => Post::query()
                    ->published()
                    ->where(function ($q) {
                        $q->whereJsonContains('categories', 'Hoy en el Rock')
                          ->orWhereHas('taxonomies', fn ($t) => $t->where('name', 'Hoy en el Rock'));
                    })
                    ->where(function ($q) {
                        $q->where('author_email', 'dark.vader.agent@gmail.com')
                          ->orWhereNull('author_email');
                    })
                    ->where('content', 'not like', '%html,body,table%')
                    ->where('excerpt', 'not like', '%html,body,table%')
                    ->where('excerpt', 'not like', '%mso-table-lspace%');

                $todayItems = $baseQuery()
                    ->whereDate('published_at', $today)
                    ->orderBy('published_at')
                    ->orderBy('id')
                    ->take(20)
                    ->get();

                if ($todayItems->isNotEmpty()) {
                    return $todayItems;
                }

                // Coincidencia estricta por mes y día de hoy (efemérides verificadas del mismo día y mes)
                $sameDayMonthItems = $baseQuery()
                    ->whereMonth('published_at', $nowTz->month)
                    ->whereDay('published_at', $nowTz->day)
                    ->orderBy('published_at')
                    ->orderBy('id')
                    ->take(20)
                    ->get();

                if ($sameDayMonthItems->isNotEmpty()) {
                    return $sameDayMonthItems;
                }

                // Si faltan entradas verificadas para hoy, no reutilizar contenido de otro día
                return collect();
            },
            collect()
        );

        return [$noticiasRock, $efemerides];
    }

    /**
     * Build the ordered hero intermediate group slides.
     *
     * Sequence of intermediate groups:
     * 1. Programas (prioritizing live program)
     * 2. Noticias
     * 3. Efemérides
     * 4. Nuevos lanzamientos
     * 5. Vídeos
     *
     * @param  \Illuminate\Support\Collection  $noticiasRock
     * @param  \Illuminate\Support\Collection  $efemerides
     * @param  \Illuminate\Support\Collection  $newReleases
     * @param  \Illuminate\Support\Collection  $featuredVideos
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>|null}
     */
    private function buildHeroAutoSlides(
        ThemeSetting $theme,
        \Illuminate\Support\Collection $noticiasRock,
        \Illuminate\Support\Collection $efemerides,
        \Illuminate\Support\Collection $newReleases,
        \Illuminate\Support\Collection $featuredVideos
    ): array {
        $nextProgramData = $this->safeValue(
            fn () => app(ProgramScheduleService::class)->resolve(5),
            app(ProgramScheduleService::class)->fallback()
        );

        if (! $theme->hero_auto_slides) {
            return [[], $nextProgramData];
        }

        $tilts = [-2.4, 1.8, -1.6, 2.2];
        $slides = [];

        // 1. Programas
        $programSlide = $this->buildProgramSlide($nextProgramData, $tilts);
        if ($programSlide !== null) {
            $slides[] = $programSlide;
        }

        // 2. Noticias
        $newsItems = $noticiasRock->filter(fn ($p) => ! empty($p->featured_image_url))->take(4)->values();
        if ($newsItems->isNotEmpty()) {
            $slides[] = [
                'type'  => 'group-cards',
                'group' => 'news',
                'label' => 'Noticias Rock',
                'cards' => $newsItems->map(fn ($p, $idx) => [
                    'image'           => $p->featured_image_url,
                    'object_position' => $p->featuredImageObjectPosition(),
                    'title'           => trim((string) $p->title),
                    'subtitle'        => $p->published_at?->locale('es')->translatedFormat('j \d\e F') ?? '',
                    'schedule'        => '',
                    'badge'           => 'Noticia',
                    'url'             => $p->url,
                    'external'        => false,
                    'action_label'    => 'Leer noticia',
                    'is_main'         => $idx === 0,
                    'tilt'            => $tilts[$idx % count($tilts)],
                ])->all(),
            ];
        }

        // 3. Efemérides
        $ephemerisItems = $efemerides->filter(fn ($p) => ! empty($p->featured_image_url))->take(4)->values();
        if ($ephemerisItems->isNotEmpty()) {
            $slides[] = [
                'type'  => 'group-cards',
                'group' => 'ephemerides',
                'label' => 'Efemérides del Rock',
                'cards' => $ephemerisItems->map(fn ($p, $idx) => [
                    'image'           => $p->featured_image_url,
                    'object_position' => $p->featuredImageObjectPosition(),
                    'title'           => trim((string) $p->title),
                    'subtitle'        => $p->published_at?->locale('es')->translatedFormat('j \d\e F') ?? '',
                    'schedule'        => '',
                    'badge'           => 'Efeméride',
                    'url'             => $p->url,
                    'external'        => false,
                    'action_label'    => 'Leer efeméride',
                    'is_main'         => $idx === 0,
                    'tilt'            => $tilts[$idx % count($tilts)],
                ])->all(),
            ];
        }

        // 4. Nuevos lanzamientos
        $releaseItems = $newReleases->filter(fn ($r) => ! empty($r->cover_image_url))->take(4)->values();
        if ($releaseItems->isNotEmpty()) {
            $slides[] = [
                'type'  => 'group-cards',
                'group' => 'releases',
                'label' => 'Nuevos Lanzamientos',
                'cards' => $releaseItems->map(fn ($r, $idx) => [
                    'image'           => $r->cover_image_url,
                    'object_position' => '50% 15%',
                    'title'           => trim((string) $r->title),
                    'subtitle'        => trim((string) $r->artist_name),
                    'schedule'        => '',
                    'badge'           => 'Lanzamiento',
                    'url'             => ! empty($r->slug) ? route('new-releases.single', $r->slug) : route('new-releases.index'),
                    'external'        => false,
                    'action_label'    => 'Ver lanzamiento',
                    'is_main'         => $idx === 0,
                    'tilt'            => $tilts[$idx % count($tilts)],
                ])->all(),
            ];
        }

        // 5. Vídeos
        $videoItems = $featuredVideos->filter(fn ($v) => ! empty($v->youtube_url))->take(3)->values();
        if ($videoItems->isNotEmpty()) {
            $fallbackVideoImg = $theme->home_video_image_url;
            $slides[] = [
                'type'  => 'group-cards',
                'group' => 'videos',
                'label' => 'Vídeos Destacados',
                'cards' => $videoItems->map(fn ($v, $idx) => [
                    'image'           => $v->resolvedThumbnailUrl($fallbackVideoImg),
                    'object_position' => $v->thumbnailObjectPosition(),
                    'title'           => trim((string) $v->title),
                    'subtitle'        => '',
                    'schedule'        => '',
                    'badge'           => $idx === 0 ? 'Nuevo vídeo' : 'Vídeo',
                    'url'             => (string) $v->youtube_url,
                    'external'        => true,
                    'action_label'    => 'Ver vídeo',
                    'is_main'         => $idx === 0,
                    'tilt'            => $tilts[$idx % count($tilts)],
                ])->all(),
            ];
        }

        return [$slides, $nextProgramData];
    }

    /**
     * Build the program grid slide card list from the resolved program data.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, float>  $tilts
     * @return array<string, mixed>|null
     */
    private function buildProgramSlide(array $data, array $tilts = [-2.4, 1.8, -1.6, 2.2]): ?array
    {
        $cards = [];

        $programImage = $data['image'] ?? null;
        if ($programImage && ! str_contains((string) $programImage, 'lucille/')) {
            $mainImg = str_starts_with((string) $programImage, 'http') ? (string) $programImage : asset((string) $programImage);
            $cards[] = [
                'image'           => $mainImg,
                'object_position' => '50% 15%',
                'title'           => $data['title'] ?? 'PROGRAMACIÓN',
                'subtitle'        => $data['host'] ?? '',
                'schedule'        => $data['schedule'] ?? '',
                'badge'           => $data['badge'] ?? 'En parrilla',
                'url'             => $data['url'] ?? (! empty($data['slug']) ? route('programs.detail', $data['slug']) : route('programs')),
                'external'        => false,
                'action_label'    => 'Ver programa',
                'is_main'         => true,
                'tilt'            => $tilts[0],
            ];
        }

        foreach ($data['upcoming'] ?? [] as $up) {
            if (count($cards) >= 4) {
                break;
            }
            $upImg = $up['image'] ?? null;
            if (! $upImg || str_contains((string) $upImg, 'lucille/')) {
                continue;
            }
            $idx = count($cards);
            $resolvedImg = str_starts_with((string) $upImg, 'http') ? (string) $upImg : asset((string) $upImg);
            $cards[] = [
                'image'           => $resolvedImg,
                'object_position' => '50% 15%',
                'title'           => $up['title'] ?? '',
                'subtitle'        => $up['host'] ?? '',
                'schedule'        => $up['time'] ?? $up['schedule'] ?? '',
                'badge'           => $up['badge'] ?? 'Próximo',
                'url'             => $up['url'] ?? (! empty($up['slug']) ? route('programs.detail', $up['slug']) : route('programs')),
                'external'        => false,
                'action_label'    => 'Ver programa',
                'is_main'         => false,
                'tilt'            => $tilts[$idx % count($tilts)],
            ];
        }

        if ($cards === []) {
            return null;
        }

        return [
            'type'  => 'group-cards',
            'group' => 'programs',
            'label' => 'Programas',
            'cards' => $cards,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────

    public function events(): View
    {
        return $this->eventsCatalog(
            title: 'Próximos conciertos',
            subtitle: 'Fechas de conciertos',
            description: 'Próximos eventos, conciertos y festivales de rock. Mantente al día con la agenda musical de Seven Rock Radio.',
            events: $this->cachedEvents('upcoming', fn () => Event::query()->published()->upcoming()->orderBy('starts_at')->get(), 15)
        );
    }

    public function upcomingEvents(): View
    {
        return $this->eventsCatalog(
            title: 'Próximos eventos',
            subtitle: 'Eventos futuros',
            description: 'Eventos futuros, conciertos y festivales de rock. Mantente al dia con la agenda musical de Seven Rock Radio.',
            events: $this->cachedEvents('upcoming', fn () => Event::query()->published()->upcoming()->orderBy('starts_at')->get(), 15)
        );
    }

    public function pastEvents(): View
    {
        return $this->eventsCatalog(
            title: 'Eventos pasados',
            subtitle: 'Eventos ya ocurridos',
            description: 'Eventos ya ocurridos, conciertos y festivales de rock archivados por fecha.',
            events: $this->cachedEvents('past', fn () => Event::query()->published()->where('starts_at', '<', now()->startOfDay())->orderByDesc('starts_at')->get(), 15)
        );
    }

    public function allEvents(): View
    {
        return $this->eventsCatalog(
            title: 'Todos los eventos',
            subtitle: 'Agenda completa',
            description: 'Todos los eventos, conciertos y festivales de rock listados por fecha.',
            events: $this->cachedEvents('all', fn () => Event::query()->published()->orderByDesc('starts_at')->get(), 20)
        );
    }

    public function eventSingle(string $slug): View
    {
        return view('pages.event-single', [
            'event' => $this->singleEvent($slug),
        ]);
    }

    public function newReleases(): View
    {
        $newReleases = NewRelease::query()
            ->publiclyAccessible()
            ->where('is_active', true)
            ->where('show_in_feed', true)
            ->whereNotNull('audio_path')
            ->where('audio_path', '!=', '')
            ->orderByDesc('released_at')
            ->latest()
            ->paginate(12);

        return view('pages.new-releases-index', [
            'newReleases' => $newReleases,
        ]);
    }

    public function agencyPublicProfile(string $slug): View
    {
        $agency = Agency::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->firstOrFail();

        $bands = $agency->radioArtists()->orderBy('name')->get();

        return view('pages.agency-public', [
            'agency' => $agency,
            'bands' => $bands,
        ]);
    }

    public function newReleaseSingle(string $slug): View
    {
        $newRelease = NewRelease::query()
            ->with('radioArtist')
            ->publiclyAccessible()
            ->where('slug', $slug)
            ->firstOrFail();

        return view('pages.new-release-single', [
            'newRelease' => $newRelease,
        ]);
    }

    public function discography(): View
    {
        $allAlbums = $this->cachedDiscographyAlbums();

        return view('pages.discography', [
            'albums' => $allAlbums,
        ]);
    }

    public function albumSingle(string $slug): View
    {
        $albumData = $this->cachedAlbumBySlug($slug);

        if ($albumData) {
            $album = new Album();
            $album->forceFill($albumData);
            $album->exists = true;

            return view('pages.album-single', [
                'album' => $this->adminAlbumViewData($album),
            ]);
        }

        $talentAlbum = $this->cachedTalentAlbumBySlug($slug);

        if ($talentAlbum) {
            return view('pages.album-single', [
                'album' => $this->talentAlbumViewData($talentAlbum),
            ]);
        }

        abort(404);
    }

    public function videos(): View
    {
        $videos = collect();

        if (Schema::hasTable('talent_media') && Schema::hasTable('talents')) {
            $videos = \App\Models\TalentMedia::query()
                ->where('type', 'video')
                ->where('status', 'approved')
                ->where('is_exclusive', false)
                ->whereHas('talent', fn ($q) => $q->publiclyVisible())
                ->with('talent')
                ->latest()
                ->get();
        }

        return view('pages.videos', [
            'videos' => $videos,
        ]);
    }

    public function videoSingle(string $slug): View
    {
        /** @var Video|null $video */
        $video = $this->safeValue(fn () => Video::query()->where('slug', $slug)->first(), null);

        if ($video) {
            return view('pages.video-single', [
                'video' => [
                    'title' => $video->title,
                    'artist' => $video->summary ?: 'Featured video',
                    'image' => $video->image_url,
                    'categories' => ['video'],
                    'embed' => $this->youtubeEmbedUrl((string) $video->youtube_url),
                    'content' => array_values(array_filter([
                        $video->summary,
                        'This video entry is managed from the admin panel and now powers the public catalog.',
                    ])),
                ],
            ]);
        }

        return view('pages.video-single', [
            'video' => $this->singleVideo(),
        ]);
    }

    public function gallery(): View
    {
        $images = $this->cachedGalleryImages(20, 15);

        return view('pages.gallery', [
            'images' => $images,
        ]);
    }

    public function programs(ArchiveOrgService $archiveOrgService): View
    {
        $cached = $this->cachedProgramsCatalog($archiveOrgService);

        $programsByDay = $cached['programsByDay'];
        
        $allProgramIds = collect($programsByDay)
            ->flatMap(fn ($day) => collect($day['programs'])->pluck('id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $freshPrograms = MasterProgram::query()
            ->whereIn('id', $allProgramIds)
            ->get()
            ->keyBy('id');

        foreach ($programsByDay as &$dayGroup) {
            foreach ($dayGroup['programs'] as &$prog) {
                $dbProg = $freshPrograms->get($prog['id']);
                if ($dbProg) {
                    $archiveOrgService->syncProgramViews($dbProg);
                    $prog['vistas_archive'] = $dbProg->vistas_archive;
                    $prog['escuchas_locales'] = $dbProg->escuchas_locales;
                    $prog['vistas_totales'] = $dbProg->vistas_totales;
                } else {
                    $prog['vistas_archive'] = 0;
                    $prog['escuchas_locales'] = 0;
                    $prog['vistas_totales'] = 0;
                }
            }
        }
        unset($dayGroup, $prog);

        return view('pages.programs', [
            'programsByDay' => $programsByDay,
            'latestEpisodes' => $cached['latestEpisodes'],
            'groupedEpisodes' => $cached['groupedEpisodes'],
            'programSlugMap' => $cached['programSlugMap'] ?? [],
        ]);
    }

    public function multimedia(ArchiveOrgService $archiveOrgService): View
    {
        $programsCache = $this->cachedProgramsCatalog($archiveOrgService);

        $videos = $this->safeValue(
            fn () => Video::query()->latest()->take(12)->get(),
            collect()
        );

        $songs = $this->safeValue(
            fn () => NewRelease::query()
                ->with('radioArtist')
                ->publiclyAccessible()
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('released_at')->orWhere('released_at', '<=', now()))
                ->orderByDesc('released_at')
                ->orderByDesc('id')
                ->take(50)
                ->get(),
            collect()
        );

        $galleryImages = $this->cachedGalleryImages(24, 15);

        return view('pages.multimedia', [
            'programsByDay'  => $programsCache['programsByDay']  ?? [],
            'groupedEpisodes'=> $programsCache['groupedEpisodes'] ?? [],
            'programSlugMap' => $programsCache['programSlugMap']  ?? [],
            'latestEpisodes' => $programsCache['latestEpisodes']  ?? [],
            'videos'         => $videos,
            'songs'          => $songs,
            'galleryImages'  => $galleryImages,
        ]);
    }

    private function cachedProgramsCatalog(ArchiveOrgService $archiveOrgService): array
    {
        $cacheVersion = $this->cacheVersion('programs');

        return Cache::remember(
            "site.programs.catalog.v{$cacheVersion}",
            now()->addMinutes(10),
            function () use ($archiveOrgService): array {
                $programsByDay = [];
                $latestEpisodes = [];
                $groupedEpisodes = [];

                try {
                    $masterPrograms = MasterProgram::query()
                        ->where('activo', true)
                        ->with(['emisiones' => fn ($q) => $q->where('activo', true)])
                        ->orderBy('nombre')
                        ->get();

                    $dayOrder = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
                    $dayLabels = [
                        'LUNES' => 'Lunes',
                        'MARTES' => 'Martes',
                        'MIERCOLES' => 'Miércoles',
                        'JUEVES' => 'Jueves',
                        'VIERNES' => 'Viernes',
                        'SABADO' => 'Sábado',
                        'DOMINGO' => 'Domingo',
                    ];

                    $grouped = [];
                    foreach ($masterPrograms as $program) {
                        /** @var MasterProgram $program */
                        $emisiones = $program->emisiones;

                        if ($emisiones->isNotEmpty()) {
                            // Una entrada por cada emisión activa
                            foreach ($emisiones as $em) {
                                $day = strtoupper(trim((string) $em->dia_semana));
                                $hora = substr(trim((string) $em->hora_inicio), 0, 5);
                                $grouped[$day][] = [
                                    'id'                 => $program->id,
                                    'title'              => $em->tipo !== 'normal' && filled($em->etiqueta) ? $em->etiqueta : $program->nombre,
                                    'name'               => $program->nombre,
                                    'cover'              => $program->cover_url,
                                    'host'               => \App\Support\ProgramTextNormalizer::limpiarConductor($program->host),
                                    'conductor'          => $program->conductor,
                                    'schedule'           => $day . ' · ' . $hora,
                                    'description'        => \App\Support\ProgramTextNormalizer::limpiarDescripcion($program->description),
                                    'genre'              => $program->genero,
                                    'hora'               => $hora,
                                    'archive_identifier' => $program->archive_identifier,
                                    'slug'               => $program->publicSlug(),
                                    'tipo_emision'       => $em->tipo,
                                    'enlace_en_vivo'     => $em->enlace,
                                    'url_podcast'        => $em->url_podcast ?: ($program->archive_identifier ? 'https://archive.org/details/' . $program->archive_identifier : null),
                                ];
                            }
                        } else {
                            // Retrocompatibilidad: programa histórico sin emisiones configuradas
                            $day = strtoupper(trim((string) $program->dia_transmision));
                            if ($day !== '') {
                                $hora = substr(trim((string) $program->hora_transmision), 0, 5);
                                $grouped[$day][] = [
                                    'id'                 => $program->id,
                                    'title'              => $program->nombre,
                                    'name'               => $program->nombre,
                                    'cover'              => $program->cover_url,
                                    'host'               => \App\Support\ProgramTextNormalizer::limpiarConductor($program->host),
                                    'conductor'          => $program->conductor,
                                    'schedule'           => $program->schedule,
                                    'description'        => \App\Support\ProgramTextNormalizer::limpiarDescripcion($program->description),
                                    'genre'              => $program->genero,
                                    'hora'               => $hora,
                                    'archive_identifier' => $program->archive_identifier,
                                    'slug'               => $program->publicSlug(),
                                    'tipo_emision'       => 'normal',
                                    'enlace_en_vivo'     => null,
                                    'url_podcast'        => $program->archive_identifier ? 'https://archive.org/details/' . $program->archive_identifier : null,
                                ];
                            }
                        }
                    }

                    foreach ($dayOrder as $day) {
                        if (! empty($grouped[$day])) {
                            usort($grouped[$day], fn ($a, $b) => ($a['hora'] ?? '99:99') <=> ($b['hora'] ?? '99:99'));
                            $programsByDay[] = [
                                'day'      => $day,
                                'label'    => $dayLabels[$day] ?? $day,
                                'programs' => $grouped[$day],
                            ];
                        }
                    }

                    $payload = $archiveOrgService->homePodcastPayload(20);
                    $latestEpisodes = $payload['episodes'] ?? [];
                    if (! empty($payload['featured']['src'] ?? '')) {
                        array_unshift($latestEpisodes, $payload['featured']);
                    }

                    foreach ($latestEpisodes as $ep) {
                        $progName = trim((string) ($ep['program'] ?? $ep['title'] ?? 'Sin programa'));
                        if (! isset($groupedEpisodes[$progName])) {
                            $groupedEpisodes[$progName] = [];
                        }

                        $src = $ep['src'] ?? '';
                        $exists = false;
                        foreach ($groupedEpisodes[$progName] as $existing) {
                            if (($existing['src'] ?? '') === $src) {
                                $exists = true;
                                break;
                            }
                        }

                        if (! $exists) {
                            $groupedEpisodes[$progName][] = $ep;
                        }
                    }

                    foreach ($groupedEpisodes as $name => &$eps) {
                        usort($eps, function ($a, $b) {
                            $da = $a['date'] ?? '';
                            $db = $b['date'] ?? '';
                            $tsA = $da ? (\Carbon\Carbon::createFromFormat('d/m/Y', $da)?->timestamp ?? 0) : 0;
                            $tsB = $db ? (\Carbon\Carbon::createFromFormat('d/m/Y', $db)?->timestamp ?? 0) : 0;
                            return $tsB - $tsA;
                        });
                    }
                    unset($eps);

                    uasort($groupedEpisodes, function ($a, $b) {
                        $dateA = $a[0]['date'] ?? '';
                        $dateB = $b[0]['date'] ?? '';
                        $tsA = $dateA ? (\Carbon\Carbon::createFromFormat('d/m/Y', $dateA)?->timestamp ?? 0) : 0;
                        $tsB = $dateB ? (\Carbon\Carbon::createFromFormat('d/m/Y', $dateB)?->timestamp ?? 0) : 0;
                        return $tsB - $tsA;
                    });
                } catch (\Throwable) {
                }

                $programSlugMap = [];
                try {
                    if (isset($masterPrograms)) {
                        $programSlugMap = $masterPrograms
                            ->filter(fn ($p) => filled($p->archive_identifier))
                            ->pluck('archive_identifier', 'nombre')
                            ->toArray();
                    }
                } catch (\Throwable) {
                }

                return [
                    'programsByDay' => $programsByDay,
                    'latestEpisodes' => $latestEpisodes,
                    'groupedEpisodes' => $groupedEpisodes,
                    'programSlugMap' => $programSlugMap,
                ];
            }
        );
    }

    public function programDetail(string $identifier, ArchiveOrgService $archiveOrgService): View
    {
        $program = null;
        $episodes = [];
        try {
            $masterProgram = MasterProgram::query()
                ->where('archive_identifier', $identifier)
                ->orWhere('id', is_numeric($identifier) ? (int)$identifier : 0)
                ->orWhere('storage_folder', $identifier)
                ->first();

            try {
                $cacheKey = "site.program.detail.archive_data." . md5($identifier);
                $archiveData = Cache::remember($cacheKey, now()->addMinutes(30), function () use ($identifier, $masterProgram) {
                    $json = @file_get_contents('https://archive.org/details/' . rawurlencode($identifier) . '?output=json', false, stream_context_create([
                        'http' => ['timeout' => 8, 'method' => 'GET'],
                        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
                    ]));
                    
                    if ($json !== false) {
                        $data = json_decode($json, true);
                        if (is_array($data) && !empty($data['files'])) {
                            $files = $data['files'];
                            $metadata = $data['metadata'] ?? [];
                            $parsedEpisodes = [];
                            foreach ($files as $key => $file) {
                                $name = $file['name'] ?? ltrim($key, '/');
                                $format = strtolower($file['format'] ?? '');
                                if (str_ends_with($name, '.mp3') || str_contains($format, 'mp3')) {
                                    $parsedEpisodes[] = [
                                        'id' => $name,
                                        'title' => trim($file['title'] ?? $name),
                                        'src' => 'https://archive.org/download/' . rawurlencode($identifier) . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($name, '/')))),
                                        'published_at' => $file['mtime'] ?? 0,
                                        'views' => $file['downloads'] ?? null,
                                        'duration' => trim($file['length'] ?? ''),
                                        'size' => $file['size'] ?? null,
                                        'archive_desc' => $file['description'] ?? $file['comment'] ?? null,
                                    ];
                                }
                            }
                            usort($parsedEpisodes, fn($a, $b) => ($b['published_at'] ?? 0) <=> ($a['published_at'] ?? 0));
                            
                            $desc = $metadata['description'] ?? '';
                            if (is_array($desc)) $desc = $desc[0] ?? '';
                            
                            $programData = [
                                'id' => $identifier,
                                'title' => $masterProgram?->nombre ?? ($metadata['title'][0] ?? $metadata['title'] ?? 'Programa'),
                                'name' => $masterProgram?->nombre ?? ($metadata['title'][0] ?? $metadata['title'] ?? 'Programa'),
                                'cover' => $masterProgram?->cover_url ?: asset('assets/lucille/logo.png'),
                                'host' => \App\Support\ProgramTextNormalizer::limpiarConductor($masterProgram?->host ?? ($metadata['creator'][0] ?? $metadata['creator'] ?? '')),
                                'conductor' => $masterProgram?->conductor ?? '',
                                'schedule' => $masterProgram?->schedule ?? '',
                                'description' => \App\Support\ProgramTextNormalizer::limpiarDescripcion($masterProgram?->description ?: trim(strip_tags(is_string($desc) ? $desc : ''))),
                                'social_1' => $masterProgram?->red_social1_url ?: null,
                                'social_2' => $masterProgram?->red_social2_url ?: null,
                                'mixcloud' => $masterProgram?->url_mixcloud ?: null,
                            ];
                            
                            return ['episodes' => $parsedEpisodes, 'program' => $programData];
                        }
                    }
                    return null;
                });
                
                if ($archiveData) {
                    $episodes = $archiveData['episodes'];
                    $program = $archiveData['program'];
                }
            } catch (\Throwable) {
            }

            if (!$program && $masterProgram) {
                $program = [
                    'id' => $identifier,
                    'title' => $masterProgram->nombre,
                    'name' => $masterProgram->nombre,
                    'cover' => $masterProgram->cover_url ?: asset('assets/lucille/logo.png'),
                    'host' => \App\Support\ProgramTextNormalizer::limpiarConductor($masterProgram->host ?? ''),
                    'conductor' => $masterProgram->conductor ?? '',
                    'schedule' => $masterProgram->schedule ?? '',
                    'description' => \App\Support\ProgramTextNormalizer::limpiarDescripcion($masterProgram->description ?? ''),
                    'social_1' => $masterProgram->red_social1_url ?: null,
                    'social_2' => $masterProgram->red_social2_url ?: null,
                    'mixcloud' => $masterProgram->url_mixcloud ?: null,
                ];
            }

            if ($program && $masterProgram) {
                $program['social_1'] = $masterProgram->red_social1_url ?: ($program['social_1'] ?? null);
                $program['social_2'] = $masterProgram->red_social2_url ?: ($program['social_2'] ?? null);
                $program['mixcloud'] = $masterProgram->url_mixcloud ?: ($program['mixcloud'] ?? null);
            }

            // Fallback de episodios si Archive.org no respondió o no contiene archivos
            if (empty($episodes) && $masterProgram) {
                $localList = RadioProgram::query()
                    ->where('master_program_id', $masterProgram->id)
                    ->orderByDesc('id')
                    ->get();
                foreach ($localList as $rp) {
                    $episodes[] = [
                        'id' => basename($rp->archivo_mp3 ?: 'ep-' . $rp->id . '.mp3'),
                        'title' => $rp->titulo_episodio ?: ($masterProgram->nombre . ' - Ep. ' . ($rp->numero_episodio ?? $rp->id)),
                        'src' => $rp->audioPlaybackUrl(),
                        'published_at' => $rp->created_at?->timestamp ?? 0,
                        'views' => null,
                        'duration' => $rp->duracion_estimada ? gmdate('H:i:s', (int)$rp->duracion_estimada) : '',
                        'size' => null,
                        'archive_desc' => null,
                    ];
                }
            }

            // Enriquecer cada episodio con reseña individual y enlace a ficha
            $localEpisodes = $masterProgram
                ? RadioProgram::query()->where('master_program_id', $masterProgram->id)->get()
                : collect();

            foreach ($episodes as &$ep) {
                $matchedRp = null;
                $epId = (string) ($ep['id'] ?? '');
                $epTitle = (string) ($ep['title'] ?? '');

                if ($localEpisodes->isNotEmpty()) {
                    // 1. Por coincidencia en nombre de archivo MP3 o ruta remota
                    $baseId = basename($epId);
                    $matchedRp = $localEpisodes->first(function ($rp) use ($baseId) {
                        $f1 = $rp->archivo_mp3 ? basename($rp->archivo_mp3) : null;
                        $f2 = $rp->archive_org_remote_path ? basename($rp->archive_org_remote_path) : null;
                        return ($f1 && $f1 === $baseId) || ($f2 && $f2 === $baseId);
                    });

                    // 2. Por número de episodio extraído de título o archivo
                    if (!$matchedRp) {
                        $epNum = self::extractEpisodeNumber($epTitle, $epId);
                        if ($epNum !== null) {
                            $matchedRp = $localEpisodes->first(fn ($rp) => (int)$rp->numero_episodio === (int)$epNum);
                        }
                    }

                    // 3. Por título exacto
                    if (!$matchedRp && $epTitle !== '') {
                        $cleanEpTitle = mb_strtolower(trim($epTitle));
                        $matchedRp = $localEpisodes->first(function ($rp) use ($cleanEpTitle) {
                            return $rp->titulo_episodio && mb_strtolower(trim($rp->titulo_episodio)) === $cleanEpTitle;
                        });
                    }
                }

                // Reseña del capítulo: prioridad editorial local -> Archive.org específico
                $review = null;
                if ($matchedRp) {
                    $rawLocal = $matchedRp->live_description ?: $matchedRp->resena ?: $matchedRp->comentario_episodio ?: $matchedRp->editorial_summary;
                    $review = self::cleanEpisodeReviewText($rawLocal, $program['description'] ?? null);
                }

                if ($review === null && !empty($ep['archive_desc'])) {
                    $review = self::cleanEpisodeReviewText($ep['archive_desc'], $program['description'] ?? null);
                }

                $ep['description'] = $review;

                // Ficha individual: solo si el episodio existe y está aprobado
                if ($matchedRp && $masterProgram && $matchedRp->isApproved() && !empty($matchedRp->numero_episodio)) {
                    $ep['episode_url'] = route('public.podcasts.episode', [
                        'programSlug' => $masterProgram->publicSlug(),
                        'episodeNumber' => (int) $matchedRp->numero_episodio,
                    ]);
                } else {
                    $ep['episode_url'] = null;
                }
            }
            unset($ep);
        } catch (\Throwable) {
        }

        if (!$program) {
            abort(404);
        }

        $page = max(1, (int) request()->integer('page', 1));
        $perPage = 12;
        $offset = ($page - 1) * $perPage;

        $paginatedEpisodes = new \Illuminate\Pagination\LengthAwarePaginator(
            array_slice($episodes, $offset, $perPage),
            count($episodes),
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );

        return view('pages.program-detail', [
            'program' => $program,
            'episodes' => $paginatedEpisodes,
        ]);
    }

    public function talentAlbumSingle(string $id, string $slug): View
    {
        $album = TalentAlbum::query()
            ->whereKey((int) $id)
            ->where('is_published', true)
            ->with('talent.media')
            ->firstOrFail();

        if ($album->slug !== $slug) {
            abort(404);
        }

        return view('pages.album-single', [
            'album' => $this->talentAlbumViewData($album),
        ]);
    }

    public function photoAlbum(): View
    {
        return view('pages.photo-album', [
            'album' => [
                'title' => 'Green Day',
                'artist' => 'Bad Company',
                'image' => 'assets/lucille/man-597179_1920.jpg',
                'categories' => ['Music festivals', 'On tour'],
            ],
            'images' => $this->photoAlbumImages(),
        ]);
    }

    public function blog(): View
    {
        return $this->blogListing(
            pageTitle: 'Blog',
            pageSubtitle: null,
            pageDescription: 'Blog de Seven Rock Radio. Noticias, entrevistas, lanzamientos y articulos sobre rock y metal.',
            posts: $this->cachedPublishedPostsPaginator(20)
        );
    }

    public function blogStandard(): View
    {
        return $this->blogListing(
            pageTitle: 'Blog',
            pageSubtitle: null,
            pageDescription: 'Blog de Seven Rock Radio. Noticias, entrevistas, lanzamientos y articulos sobre rock y metal.',
            posts: $this->cachedPublishedPostsPaginator(20)
        );
    }

    public function blogCategory(string $slug): View
    {
        return $this->blogArchive(
            type: PostTaxonomy::TYPE_CATEGORY,
            slug: $slug,
            pageTitle: 'Categoría',
            pageSubtitle: 'Artículos filtrados por categoría'
        );
    }

    public function blogTag(string $slug): View
    {
        return $this->blogArchive(
            type: PostTaxonomy::TYPE_TAG,
            slug: $slug,
            pageTitle: 'Etiqueta',
            pageSubtitle: 'Artículos filtrados por etiqueta'
        );
    }

    public function blogDateArchive(string $year, ?string $month = null): View
    {
        $page = max(1, (int) request()->integer('page', 1));
        $version = $this->cacheVersion('posts');
        $monthValue = $month !== null ? str_pad((string) ((int) $month), 2, '0', STR_PAD_LEFT) : null;
        $monthLabel = $monthValue ? \Carbon\Carbon::createFromFormat('!m', $monthValue)?->format('F') : null;
        $archiveLabel = $monthLabel ? "{$monthLabel} {$year}" : (string) $year;
        $cacheKey = "site.blog.archives.date.{$year}." . ($monthValue ?? 'all') . ".v{$version}.page{$page}.per20";

        $cached = Cache::remember(
            $cacheKey,
            now()->addMinutes(10),
            function () use ($year, $monthValue, $page): array {
                $query = Post::query()
                    ->published()
                    ->whereYear('published_at', (int) $year);

                if ($monthValue !== null) {
                    $query->whereMonth('published_at', (int) $monthValue);
                }

                $query->orderByDesc('published_at');

                if (Schema::hasTable('post_reactions')) {
                    $query->withCount([
                        'reactions as likes_count' => fn ($reactionQuery) => $reactionQuery->where('reaction_type', 'like'),
                    ]);
                }

                $paginator = $query->paginate(20, ['*'], 'page', $page);

                return [
                    'items' => $paginator->getCollection()->map(fn ($post) => $post->toArray())->all(),
                    'total' => $paginator->total(),
                    'lastPage' => $paginator->lastPage(),
                ];
            }
        );

        $posts = new \Illuminate\Pagination\LengthAwarePaginator(
            $cached['items'] ?? [],
            (int) ($cached['total'] ?? 0),
            20,
            $page,
            [
                'path' => \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => 'page',
                'lastPage' => (int) ($cached['lastPage'] ?? 1),
            ]
        );

        return $this->blogListing(
            pageTitle: 'Archivos',
            pageSubtitle: $archiveLabel,
            pageDescription: $monthLabel
                ? "Entradas publicadas en {$archiveLabel}."
                : "Entradas publicadas durante {$year}.",
            posts: $posts
        );
    }

    public function singlePost(string $year, string $month, string $day, string $slug): View|RedirectResponse|\Illuminate\Http\Response
    {
        $targetDate = sprintf('%04d-%02d-%02d', (int) $year, (int) $month, (int) $day);

        /** @var Post|null $post */
        $post = $this->safeValue(function () use ($slug, $targetDate) {
            return Post::query()
                ->published()
                ->where('slug', $slug)
                ->whereDate('published_at', $targetDate)
                ->first();
        }, null);

        $isPreview = false;

        // Si la fecha en la URL no coincide exactamente, buscar si el post existe con ese slug
        if (! $post) {
            /** @var Post|null $postBySlug */
            $postBySlug = $this->safeValue(function () use ($slug) {
                return Post::query()
                    ->published()
                    ->where('slug', $slug)
                    ->first();
            }, null);

            // Redirección canónica 301 a la URL real del artículo si existe en otra fecha
            if ($postBySlug && $postBySlug->published_at && ! empty($postBySlug->slug)) {
                return redirect()->to($postBySlug->url, 301);
            }

            // Comprobar si existe un borrador con ese slug
            $postDraft = $this->safeValue(function () use ($slug) {
                return Post::query()->where('slug', $slug)->first();
            }, null);

            if ($postDraft && (! $postDraft->is_published || $postDraft->status !== 'published')) {
                // Visitantes anónimos no pueden previsualizar borradores
                if (! auth()->check()) {
                    abort(404);
                }

                /** @var \App\Models\User $currentUser */
                $currentUser = auth()->user();
                if (! $this->canPreviewDraft($currentUser)) {
                    abort(403, 'No tienes permisos administrativos ni editoriales para previsualizar este borrador.');
                }

                $post = $postDraft;
                $isPreview = true;
            }

            if (! $post) {
                // Si la noticia no existe, responder 404 (nunca mostrar la última noticia como sustituto)
                abort(404);
            }
        }

        if ($post) {
            $recentPosts = $this->safeValue(fn () => Post::query()->published()->whereDoesntHave('taxonomies', fn ($q) => $q->where('name', 'Hoy en el Rock'))->latest('published_at')->limit(5)->get()->toArray(), collect());
            return view('pages.single-post', [
                'blogCategories' => $this->blogTaxonomyTerms(PostTaxonomy::TYPE_CATEGORY, ['Design', 'Discussion', 'Music', 'Singles', 'Typography', 'Uncategorized']),
                'blogTags' => $this->blogTaxonomyTerms(PostTaxonomy::TYPE_TAG, ['articles', 'concerts', 'live', 'music', 'news', 'on stage']),
                'post' => [
                    'id' => $post->id,
                    'title' => $post->title,
                    'date' => $post->published_at ? $post->published_at->locale('es')->translatedFormat('d \d\e F, Y') : trim("{$year}-{$month}-{$day}"),
                    'author' => $post->author,
                    'categories' => $post->categoryNames(),
                    'image' => $post->featured_image_url,
                    'image_source' => $post->image_source,
                    'image_alt' => $post->image_alt,
                    'image_object_position' => $post->featuredImageObjectPosition(),
                    'image_focal_mode' => $post->image_focal_mode ?? 'auto',
                    'image_focal_x' => $post->image_focal_x,
                    'image_focal_y' => $post->image_focal_y,
                    'facebook_url' => $post->facebook_url,
                    'instagram_url' => $post->instagram_url,
                    'twitter_url' => $post->twitter_url,
                    'youtube_url' => $post->youtube_url,
                    'external_link_url' => $post->external_link_url,
                    'external_link_label' => $post->external_link_label,
                    'source_name' => $post->source_name,
                    'source_url' => $post->source_url,
                    'meta_title' => $post->meta_title,
                    'meta_description' => $post->meta_description,
                    'excerpt' => $post->clean_excerpt,
                    'content' => WordPressContent::toRenderableBlocks($post->content),
                    'quote' => $post->quote ?: '',
                    'likes_count' => $this->postLikesCount($post->id),
                    'liked' => $this->hasPostLiked($post->id),
                    'en_memoria' => (bool) $post->en_memoria,
                    'en_memoria_nombre' => $post->en_memoria_nombre,
                ],
                'prevPost' => $this->safeValue(fn () => Post::query()->published()
                    ->whereDoesntHave('taxonomies', fn ($q) => $q->where('name', 'Hoy en el Rock'))
                    ->where(function ($q) use ($post) {
                        $q->where('published_at', '<', $post->published_at)
                          ->orWhere(function ($q) use ($post) {
                              $q->where('published_at', '=', $post->published_at)
                                ->where('id', '<', $post->id);
                          });
                    })
                    ->orderByDesc('published_at')
                    ->orderByDesc('id')
                    ->first(['title', 'slug', 'published_at']), null),
                'nextPost' => $this->safeValue(fn () => Post::query()->published()
                    ->whereDoesntHave('taxonomies', fn ($q) => $q->where('name', 'Hoy en el Rock'))
                    ->where(function ($q) use ($post) {
                        $q->where('published_at', '>', $post->published_at)
                          ->orWhere(function ($q) use ($post) {
                              $q->where('published_at', '=', $post->published_at)
                                ->where('id', '>', $post->id);
                          });
                    })
                    ->orderBy('published_at')
                    ->orderBy('id')
                    ->first(['title', 'slug', 'published_at']), null),
                'recentPosts' => $recentPosts,
                'archives' => $this->cachedPostArchives(),
                'archiveActiveYear' => $post->published_at?->format('Y'),
                'archiveActiveMonth' => $post->published_at?->format('m'),
                'comments' => $this->safeValue(
                    fn () => \App\Models\Comment::query()
                        ->where('post_id', $post->id)
                        ->where('approved', true)
                        ->orderBy('created_at')
                        ->get()
                        ->toArray(),
                    []
                ),
            ]);

            if ($isPreview) {
                $response = response($view);
                $response->headers->addCacheControlDirective('no-store', true);
                $response->headers->addCacheControlDirective('no-cache', true);
                $response->headers->addCacheControlDirective('private', true);
                $response->headers->addCacheControlDirective('must-revalidate', true);
                $response->headers->set('Pragma', 'no-cache');
                $response->headers->set('Expires', '0');

                return $response;
            }

            return $view;
        }

        return view('pages.single-post', [
            'post' => $this->inspirationPost(),
            'recentPosts' => [],
            'prevPost' => null,
            'nextPost' => null,
            'blogCategories' => $this->blogTaxonomyTerms(PostTaxonomy::TYPE_CATEGORY, ['Design', 'Discussion', 'Music', 'Singles', 'Typography', 'Uncategorized']),
            'blogTags' => $this->blogTaxonomyTerms(PostTaxonomy::TYPE_TAG, ['articles', 'concerts', 'live', 'music', 'news', 'on stage']),
            'archives' => $this->cachedPostArchives(),
            'archiveActiveYear' => null,
            'archiveActiveMonth' => null,
            'comments' => [],
        ]);
    }

    /**
     * Determina si el usuario autenticado tiene permisos administrativos o editoriales
     * para previsualizar borradores no publicados.
     */
    protected function canPreviewDraft(?\App\Models\User $user): bool
    {
        if (! $user) {
            return false;
        }

        // 1. Acceso de administrador por método del modelo
        if (method_exists($user, 'hasAdminAccess') && $user->hasAdminAccess()) {
            return true;
        }

        // 2. Columna is_admin o role admin
        if ((bool) ($user->is_admin ?? false) || (string) ($user->role ?? '') === 'admin') {
            return true;
        }

        // 3. Permiso Spatie específico 'manage posts'
        if (method_exists($user, 'can') && $user->can('manage posts')) {
            return true;
        }

        // 4. Roles editoriales o administrativos Spatie
        if (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['Super Admin', 'Editor/Locutor', 'admin'])) {
            return true;
        }

        return false;
    }

    private function cachedPostArchives(): array
    {
        $version = $this->cacheVersion('posts');

        return Cache::remember(
            "site.posts.archives.v{$version}",
            now()->addHours(24),
            function (): array {
                if (! Schema::hasTable('posts')) {
                    return [];
                }

                $driver = DB::connection()->getDriverName();
                $isSqlite = $driver === 'sqlite';
                $yrSql = $isSqlite ? "strftime('%Y', published_at)" : 'YEAR(published_at)';
                $moSql = $isSqlite ? "strftime('%m', published_at)" : 'MONTH(published_at)';

                return Post::query()
                    ->published()
                    ->whereNotNull('published_at')
                    ->selectRaw("{$yrSql} as yr, {$moSql} as mo")
                    ->groupByRaw("{$yrSql}, {$moSql}")
                    ->orderByDesc('yr')
                    ->orderByDesc('mo')
                    ->get()
                    ->groupBy(fn ($row) => (string) $row->yr)
                    ->map(function ($rows, string $year): array {
                        $months = collect($rows)
                            ->map(function ($row) use ($year): array {
                                $monthValue = str_pad((string) ((int) $row->mo), 2, '0', STR_PAD_LEFT);
                                $monthLabel = \DateTime::createFromFormat('!m', $monthValue)?->format('F') ?? '';

                                return [
                                    'year' => $year,
                                    'month' => $monthValue,
                                    'label' => trim($monthLabel . ' ' . $year),
                                    'url' => route('blog.archives', [
                                        'year' => $year,
                                        'month' => $monthValue,
                                    ]),
                                ];
                            })
                            ->filter()
                            ->values()
                            ->all();

                        return [
                            'year' => $year,
                            'label' => $year,
                            'url' => route('blog.archives', ['year' => $year]),
                            'months' => $months,
                        ];
                    })
                    ->values()
                    ->all();
            }
        );
    }

    private function postLikesCount(int $postId): int
    {
        return (int) PostReaction::query()
            ->where('post_id', $postId)
            ->where('reaction_type', 'like')
            ->count();
    }

    private function hasPostLiked(int $postId): bool
    {
        $ownerKey = $this->contentReactionOwnerKey();
        if ($ownerKey === '') {
            return false;
        }

        return PostReaction::query()
            ->where('post_id', $postId)
            ->where('reaction_type', 'like')
            ->where('owner_key', $ownerKey)
            ->exists();
    }

    private function contentReactionOwnerKey(): string
    {
        if (\Illuminate\Support\Facades\Auth::check()) {
            return 'user:' . (string) \Illuminate\Support\Facades\Auth::id();
        }

        $cookieValue = trim((string) request()->cookie('sr_content_reactions_owner', ''));

        return $cookieValue !== '' ? 'visitor:' . $cookieValue : '';
    }

    public function shop(): View
    {
        return view('pages.shop', [
            'products' => $this->safeValue(fn () => $this->products(), $this->fallbackProducts()),
        ]);
    }

    public function productSingle(string $slug): View
    {
        $product = $this->safeValue(fn () => $this->productBySlug($slug), $this->fallbackProducts()[0]);

        return view('pages.product-single', [
            'product' => $product,
            'relatedProducts' => $this->safeValue(fn () => $this->relatedProducts($product['slug']), $this->fallbackProducts()),
        ]);
    }

    public function contact(): View
    {
        return view('pages.contact');
    }

    /**
     * @param  array<int, int>  $excludeIds
     * @return array<int, array<string, mixed>>
     */
    private function latestPosts(\Illuminate\Support\Collection|array $upperBlockPosts = [], int $maxTotal = 15): array
    {
        $version = $this->cacheVersion('posts');
        $upperCollection = $upperBlockPosts instanceof \Illuminate\Support\Collection
            ? $upperBlockPosts
            : collect($upperBlockPosts);

        $normalizedExclude = [];
        $excludedStoryKeys = [];
        $excludedSlugs = [];

        foreach ($upperCollection as $item) {
            if ($item instanceof Post) {
                $normalizedExclude[] = (int) $item->id;
                $slug = trim((string) $item->slug);
                if ($slug !== '') {
                    $excludedSlugs[strtolower($slug)] = true;
                }
                $storyKey = Post::normalizedStoryKey($item);
                if ($storyKey !== '') {
                    $excludedStoryKeys[$storyKey] = true;
                }
            } elseif (is_numeric($item)) {
                $normalizedExclude[] = (int) $item;
            }
        }

        $normalizedExclude = array_values(array_unique(array_filter($normalizedExclude)));
        sort($normalizedExclude);
        $excludeSignature = implode(',', $normalizedExclude) . '|' . implode('|', array_keys($excludedStoryKeys));
        $excludeKey = $excludeSignature !== '|' ? md5($excludeSignature) : 'none';
        $maxTotal = max(1, $maxTotal);

        return Cache::remember("site.home.latest_posts.v5.{$version}.{$maxTotal}.{$excludeKey}", now()->addMinutes(10), function () use ($normalizedExclude, $excludedStoryKeys, $excludedSlugs, $maxTotal): array {
            try {
                if (! DB::connection()->getSchemaBuilder()->hasTable('posts')) {
                    return [];
                }

                $hasStatus = Schema::hasColumn('posts', 'status');

                $query = Post::query()
                    ->with(['taxonomies', 'sanitizedMeta'])
                    ->published()
                    ->fromApprovedPromotionalEmail()
                    ->whereNotNull('published_at')
                    ->where('published_at', '<=', now())
                    ->where(function ($q): void {
                        $q->whereNull('categories')
                            ->orWhere('categories', 'not like', '%Hoy en el Rock%');
                    })
                    ->whereDoesntHave('taxonomies', fn ($t) => $t->where('name', 'Hoy en el Rock'))
                    ->where(function ($q): void {
                        $q->whereNull('content')->orWhere('content', 'not like', '%html,body,table%');
                    })
                    ->where(function ($q): void {
                        $q->whereNull('excerpt')
                            ->orWhere(function ($sub): void {
                                $sub->where('excerpt', 'not like', '%html,body,table%')
                                    ->where('excerpt', 'not like', '%mso-table-lspace%');
                            });
                    });

                if ($hasStatus) {
                    $query->where(function ($q): void {
                        $q->whereNull('status')
                            ->orWhereNotIn('status', ['draft', 'rejected', 'pending', 'pending_review', 'archived']);
                    });
                }

                if ($normalizedExclude !== []) {
                    $query->whereNotIn('id', $normalizedExclude);
                }

                $candidates = $query
                    ->orderByDesc('published_at')
                    ->orderByDesc('id')
                    ->limit(max(24, $maxTotal * 3))
                    ->get();

                $selected = collect();
                $seenStoryKeys = $excludedStoryKeys;

                foreach ($candidates as $post) {
                    $slug = strtolower(trim((string) $post->slug));
                    if ($slug !== '' && isset($excludedSlugs[$slug])) {
                        continue;
                    }

                    $storyKey = Post::normalizedStoryKey($post);
                    if ($storyKey !== '' && isset($seenStoryKeys[$storyKey])) {
                        continue;
                    }
                    if ($storyKey !== '') {
                        $seenStoryKeys[$storyKey] = true;
                    }

                    $selected->push($post);

                    if ($selected->count() >= $maxTotal) {
                        break;
                    }
                }

                return $selected
                    ->map(static function (Post $post): array {
                        $publishedAt = $post->published_at;
                        $categories = $post->categoryNames();
                        $primaryCategory = $categories[0] ?? 'Actualidad';
                        $rawImage = trim((string) ($post->featured_image ?? ''));
                        $imageUrl = $rawImage !== '' ? $post->featured_image_url : null;

                        return [
                            'id' => (int) $post->id,
                            'title' => trim((string) $post->title),
                            'date' => $publishedAt?->locale('es')->translatedFormat('j \d\e F \d\e Y') ?? '',
                            'date_compact' => $publishedAt?->locale('es')->translatedFormat('j M Y') ?? '',
                            'category' => $primaryCategory,
                            'categories' => $categories !== [] ? $categories : [$primaryCategory],
                            'excerpt' => $post->clean_excerpt,
                            'has_image' => $rawImage !== '',
                            'image' => $imageUrl,
                            'image_alt' => trim((string) ($post->image_alt ?: $post->title)),
                            'image_object_position' => $post->featuredImageObjectPosition(),
                            'url' => $post->url,
                        ];
                    })
                    ->all();
            } catch (\Throwable) {
                return [];
            }
        });
    }

    private function cacheVersion(string $scope, int $fallback = 1): int
    {
        return (int) Cache::rememberForever("cache.version.{$scope}", static fn () => $fallback);
    }

    private function cachedPublishedPostsPaginator(int $perPage = 20)
    {
        $page = max(1, (int) request()->integer('page', 1));
        $version = $this->cacheVersion('posts');

        $cached = Cache::remember(
            "site.posts.paginator.safe.v{$version}.page{$page}.per{$perPage}",
            now()->addMinutes(10),
            function () use ($perPage, $page) {
                $query = Post::query()->published()->orderByDesc('published_at');

                // Excluir "Hoy en el Rock" del feed principal
                $query->whereDoesntHave('taxonomies', function ($q) {
                    $q->where('name', 'Hoy en el Rock');
                });

                if (Schema::hasTable('post_reactions')) {
                    $query->withCount([
                        'reactions as likes_count' => fn ($reactionQuery) => $reactionQuery->where('reaction_type', 'like'),
                    ]);
                }

                $paginator = $query->paginate($perPage, ['*'], 'page', $page);

                return [
                    'items' => $paginator->getCollection()->map(fn ($post) => $post->toArray())->all(),
                    'total' => $paginator->total(),
                    'lastPage' => $paginator->lastPage(),
                ];
            }
        );

        return new \Illuminate\Pagination\LengthAwarePaginator(
            $cached['items'] ?? [],
            (int) ($cached['total'] ?? 0),
            $perPage,
            $page,
            [
                'path' => \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => 'page',
                'lastPage' => (int) ($cached['lastPage'] ?? 1),
            ]
        );
    }

    /**
     * @return array
     */
    private function cachedEfemeridesArchive(): array
    {
        $version = $this->cacheVersion('posts');
        return Cache::remember("site.sidebar.efemerides.v{$version}", now()->addHours(1), function () {
            try {
                return Post::query()
                    ->published()
                    ->whereHas('taxonomies', function ($q) {
                        $q->where('name', 'Hoy en el Rock');
                    })
                    ->orderByDesc('published_at')
                    ->limit(5)
                    ->get()
                    ->map(function ($post) {
                        $publishedAt = $post->published_at;
                        return [
                            'id' => $post->id,
                            'title' => $post->title,
                            'content' => $post->excerpt ?: $post->title,
                            'date_formatted' => $publishedAt ? $publishedAt->format('F j, Y') : now()->format('F j, Y'),
                            'url' => route('posts.single', [
                                'year' => $publishedAt?->format('Y') ?? now()->format('Y'),
                                'month' => $publishedAt?->format('m') ?? now()->format('m'),
                                'day' => $publishedAt?->format('d') ?? now()->format('d'),
                                'slug' => (string) $post->slug,
                            ]),
                        ];
                    })
                    ->all();
            } catch (\Throwable) {
                return [];
            }
        });
    }

    private function cachedEvents(string $scope, callable $resolver, int $minutes = 15): mixed
    {
        $version = $this->cacheVersion('events');

        return Cache::remember(
            "site.events.{$scope}.v{$version}",
            now()->addMinutes($minutes),
            function () use ($resolver) {
                $result = $resolver();

                if ($result instanceof \Illuminate\Database\Eloquent\Collection) {
                    return $result->toArray();
                }

                return collect($result)
                    ->map(function ($event): array {
                        $startsAt = data_get($event, 'starts_at');

                        return [
                            'slug' => (string) data_get($event, 'slug', ''),
                            'title' => (string) data_get($event, 'title', ''),
                            'starts_at' => $startsAt instanceof \DateTimeInterface
                                ? $startsAt->format('Y-m-d H:i:s')
                                : (string) $startsAt,
                            'location' => data_get($event, 'location'),
                            'venue' => (string) data_get($event, 'venue', ''),
                            'ticket_label' => (string) data_get($event, 'ticket_label', 'Details'),
                        ];
                    })
                    ->values()
                    ->all();
            }
        );
    }

    private function cachedGalleryImages(int $limit = 20, int $minutes = 15): array
    {
        $version = $this->cacheVersion('gallery');

        return Cache::remember(
            "site.gallery.images.v{$version}.limit{$limit}",
            now()->addMinutes($minutes),
            function () use ($limit) {
                return GalleryImage::query()
                    ->ordered()
                    ->limit($limit)
                    ->get()
                    ->map(fn ($img) => [
                        'image_url' => $img->image_url,
                        'caption' => $img->caption,
                    ])
                    ->toArray();
            }
        );
    }

    private function cachedLatestAlbum(int $minutes = 15): ?array
    {
        $version = $this->cacheVersion('albums');

        return Cache::remember(
            "site.albums.latest.v{$version}",
            now()->addMinutes($minutes),
            fn () => Album::query()->latest('released_at')->first()?->toArray()
        );
    }

    private function cachedAlbumBySlug(string $slug): ?array
    {
        $version = $this->cacheVersion('albums');

        return Cache::remember(
            "site.albums.single.admin.{$slug}.v{$version}",
            now()->addMinutes(20),
            fn () => Album::query()->where('slug', $slug)->first()?->toArray()
        );
    }

    private function cachedTalentAlbumBySlug(string $slug): ?array
    {
        $version = $this->cacheVersion('albums');

        return Cache::remember(
            "site.albums.single.talent.{$slug}.v{$version}",
            now()->addMinutes(20),
            fn () => TalentAlbum::query()->where('slug', $slug)->with('talent.media')->first()?->toArray()
        );
    }

    private function cachedDiscographyAlbums(): array
    {
        $version = $this->cacheVersion('albums');

        return Cache::remember(
            "site.albums.discography.v{$version}",
            now()->addMinutes(20),
            function (): array {
                $talentAlbums = TalentAlbum::query()
                    ->where('is_published', true)
                    ->with('talent')
                    ->orderByDesc('release_date')
                    ->get()
                    ->map(fn (TalentAlbum $a) => [
                        'id' => $a->id,
                        'title' => $a->title,
                        'slug' => $a->slug,
                        'artist' => $a->talent->band_name ?? 'Artista',
                        'cover' => $a->coverUrl() ?? asset('assets/lucille/man-597179_1920.jpg'),
                        'date' => $a->release_date ? \Carbon\Carbon::parse($a->release_date)->format('F j, Y') : '',
                        'sort' => $a->release_date?->timestamp ?? 0,
                        'type' => 'talent',
                        'url' => route('albums.single', ['slug' => $a->slug]),
                    ]);

                $adminAlbums = Album::query()
                    ->whereNotNull('title')
                    ->orderByDesc('released_at')
                    ->get()
                    ->map(fn (Album $a) => [
                        'id' => $a->id,
                        'title' => $a->title,
                        'slug' => $a->slug,
                        'artist' => $a->artist ?? 'Artista',
                        'cover' => $a->cover_image_url,
                        'date' => $a->released_at ? \Carbon\Carbon::parse($a->released_at)->format('F j, Y') : '',
                        'sort' => $a->released_at?->timestamp ?? 0,
                        'type' => 'admin',
                        'url' => route('albums.single', ['slug' => $a->slug]),
                    ]);

                return $talentAlbums->concat($adminAlbums)->sortByDesc('sort')->values()->all();
            }
        );
    }

    /**
     * @return View
     */
    private function blogListing(string $pageTitle, ?string $pageSubtitle, string $pageDescription, mixed $posts): View
    {
        $version = $this->cacheVersion('posts');

        return view('pages.blog-standard', [
            'pageTitle' => $pageTitle,
            'pageSubtitle' => $pageSubtitle,
            'pageDescription' => $pageDescription,
            'posts' => $posts,
            'sidebarEfemerides' => $this->cachedEfemeridesArchive(),
            'recentPosts' => Cache::remember(
                "site.posts.recent.v{$version}",
                now()->addMinutes(10),
                function () {
                    $query = Post::query()
                        ->published()
                        ->whereDoesntHave('taxonomies', fn ($q) => $q->where('name', 'Hoy en el Rock'))
                        ->latest('published_at')
                        ->limit(5);

                    if (Schema::hasTable('post_reactions')) {
                        $query->withCount([
                            'reactions as likes_count' => fn ($reactionQuery) => $reactionQuery->where('reaction_type', 'like'),
                        ]);
                    }

                    return $query->get()->toArray();
                }
            ),
            'blogCategories' => $this->blogTaxonomyTerms(PostTaxonomy::TYPE_CATEGORY, ['Design', 'Discussion', 'Music', 'Singles', 'Typography', 'Uncategorized']),
            'blogTags' => $this->blogTaxonomyTerms(PostTaxonomy::TYPE_TAG, ['articles', 'concerts', 'live', 'music', 'news', 'on stage']),
        ]);
    }

    private function blogArchive(string $type, string $slug, string $pageTitle, string $pageSubtitle): View
    {
        $taxonomy = PostTaxonomy::query()
            ->where('type', $type)
            ->where('slug', $slug)
            ->first();

        abort_if(! $taxonomy, 404);

        $version = $this->cacheVersion('posts');
        $page = max(1, (int) request()->integer('page', 1));
        $cached = Cache::remember(
            "site.blog.archive.safe.{$type}.{$slug}.v{$version}.page{$page}.per20",
            now()->addMinutes(10),
            function () use ($type, $slug, $page): array {
                $query = Post::query()
                    ->published()
                    ->whereHas('taxonomies', function ($query) use ($type, $slug): void {
                        $query->where('type', $type)->where('slug', $slug);
                    })
                    ->orderByDesc('published_at');

                if (Schema::hasTable('post_reactions')) {
                    $query->withCount([
                        'reactions as likes_count' => fn ($reactionQuery) => $reactionQuery->where('reaction_type', 'like'),
                    ]);
                }

                $paginator = $query->paginate(20, ['*'], 'page', $page);

                return [
                    'items' => $paginator->getCollection()->map(fn ($post) => $post->toArray())->all(),
                    'total' => $paginator->total(),
                    'lastPage' => $paginator->lastPage(),
                ];
            }
        );

        $posts = new \Illuminate\Pagination\LengthAwarePaginator(
            $cached['items'] ?? [],
            (int) ($cached['total'] ?? 0),
            20,
            $page,
            [
                'path' => \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => 'page',
                'lastPage' => (int) ($cached['lastPage'] ?? 1),
            ]
        );

        return $this->blogListing(
            pageTitle: $taxonomy->name,
            pageSubtitle: $pageSubtitle,
            pageDescription: $this->blogArchiveDescription($taxonomy->name, $type),
            posts: $posts
        );
    }

    /**
     * @param array<int, string> $fallback
     * @return array<int, string>
     */
    private function blogTaxonomyTerms(string $type, array $fallback = []): array
    {
        $version = $this->cacheVersion('posts');
        $cacheKey = "site.blog.taxonomy.{$type}.v{$version}";

        return Cache::remember($cacheKey, now()->addMinutes(20), function () use ($type, $fallback): array {
            if (DB::connection()->getSchemaBuilder()->hasTable('post_taxonomies') && DB::connection()->getSchemaBuilder()->hasTable('post_taxonomy_post')) {
                $terms = PostTaxonomy::query()
                    ->where('type', $type)
                    ->whereHas('posts', fn ($query) => $query->published())
                    ->orderBy('name')
                    ->pluck('name')
                    ->all();

                $result = array_values(array_unique(array_filter(array_map('trim', $terms))));

                if (! empty($result)) {
                    return $result;
                }
            }

            return array_values(array_unique(array_filter(array_map('trim', $fallback))));
        });
    }

    private function blogArchiveDescription(string $term, string $type): string
    {
        $label = $type === PostTaxonomy::TYPE_TAG ? 'etiqueta' : 'categoría';

        return "Entradas del blog filtradas por la {$label} {$term}.";
    }

    /**
     * @param array<int, string> $values
     * @param array<int, string> $fallback
     * @return array<int, string>
     */
    private function mergeTaxonomyValues(array $values, string $type, array $fallback = []): array
    {
        $terms = array_values(array_filter(array_map('trim', $values)));

        $terms = array_merge($terms, $this->blogTaxonomyTerms($type, $fallback));

        return array_values(array_unique(array_filter(array_map('trim', $terms))));
    }

    private function headlineTicker(): array
    {
        try {
            return app(HeadlineTickerService::class)->resolve();
        } catch (\Throwable) {
            return [
                'label' => 'Editorial feed',
                'subtitle' => 'Latest headlines',
                'items' => [],
            ];
        }
    }

    private function excerptFromContent(string $content, string $fallback = ''): string
    {
        $fallback = trim($fallback);
        if ($fallback !== '') {
            return $fallback;
        }

        $content = trim($content);
        if ($content === '') {
            return '';
        }

        $blocks = json_decode($content, true);
        if (is_array($blocks)) {
            foreach ($blocks as $block) {
                $html = data_get($block, 'content.html');
                if (! is_string($html)) {
                    continue;
                }

                $text = trim(preg_replace('/\s+/u', ' ', strip_tags($html)) ?? '');
                if ($text !== '') {
                    return \Illuminate\Support\Str::limit($text, 140, '');
                }
            }
        }

        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($content)) ?? '');

        return $text !== '' ? \Illuminate\Support\Str::limit($text, 140, '') : '';
    }





    public function contactSend(ContactFormRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        // Solicitudes del Plan Pro (página informativa): se identifican de forma explícita,
        // aunque la persona edite el texto del mensaje.
        if ($request->input('plan_interest') === 'pro') {
            $validated['message'] = '[SOLICITUD PLAN PRO · 7 €/mes] ' . $validated['message'];
        }

        try {
            Mail::to(config('mail.from.address', 'prog.sevenrockradio@gmail.com'))->send(new ContactMail(
                senderName: $validated['name'],
                senderEmail: $validated['email'],
                senderPhone: $validated['phone'] ?? '',
                messageBody: $validated['message'],
                source: 'Contacto',
                bandName: $validated['band_name'] ?? null,
            ));

            app(\App\Services\ModerationService::class)->registerIfRequired('contact', [
                'subject_type' => null,
                'subject_id' => null,
                'title' => 'Formulario de Contacto',
                'summary' => \Illuminate\Support\Str::limit($validated['message'], 100),
                'submitter_name' => $validated['name'],
                'submitter_email' => $validated['email'],
                'payload' => $validated,
            ]);

            if (($validated['subject'] ?? '') === 'join_radio') {
                Mail::to($validated['email'])->send(new \App\Mail\TalentProspectMail(
                    senderName: $validated['name'],
                    bandName: $validated['band_name'] ?? '',
                ));
                return redirect()->back()->with('success', '¡Mensaje enviado correctamente! Te hemos enviado un correo con la información de nuestros planes.');
            }

            return redirect()->back()->with('success', '¡Mensaje enviado correctamente!');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'Error al enviar el mensaje. Intenta de nuevo más tarde.');
        }
    }
    public function homeContactSend(ContactFormRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        try {
            Mail::to(config('mail.from.address', 'prog.sevenrockradio@gmail.com'))->send(new ContactMail(
                senderName: $validated['name'],
                senderEmail: $validated['email'],
                senderPhone: $validated['phone'] ?? '',
                messageBody: $validated['message'],
                source: 'Inicio',
                bandName: $validated['band_name'] ?? null,
            ));

            app(\App\Services\ModerationService::class)->registerIfRequired('contact', [
                'subject_type' => null,
                'subject_id' => null,
                'title' => 'Formulario de Contacto (Inicio)',
                'summary' => \Illuminate\Support\Str::limit($validated['message'], 100),
                'submitter_name' => $validated['name'],
                'submitter_email' => $validated['email'],
                'payload' => $validated,
            ]);

            if (($validated['subject'] ?? '') === 'join_radio') {
                Mail::to($validated['email'])->send(new \App\Mail\TalentProspectMail(
                    senderName: $validated['name'],
                    bandName: $validated['band_name'] ?? '',
                ));
                return redirect()->route('home')->with('success', 'Mensaje enviado correctamente. Te hemos enviado un correo con la información de nuestros planes.');
            }

            return redirect()->route('home')->with('success', 'Mensaje enviado correctamente. Nos pondremos en contacto pronto.');
        } catch (\Throwable $e) {
            return redirect()->route('home')->with('error', 'Error al enviar el mensaje. Intenta de nuevo más tarde.');
        }
    }

    /**
     * @template T
     * @param (callable(): T)|callable $callback
     * @param mixed $fallback
     * @return T|mixed
     */
    private function safeValue(callable $callback, mixed $fallback): mixed
    {
        if (! filter_var(env('LOCAL_DB_READS_ENABLED', true), FILTER_VALIDATE_BOOLEAN)) {
            return $fallback;
        }

        try {
            return $callback();
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /**
     * @return array<int, array{label:string,url:string}>
     */
    private function albumButtons(Album $album): array
    {
        return collect($album->buy_links ?? [])
            ->filter(fn ($link) => is_array($link) && ! empty($link['label']) && ! empty($link['url']))
            ->map(fn (array $link): array => ['label' => (string) $link['label'], 'url' => (string) $link['url']])
            ->values()
            ->all();
    }

    private function youtubeEmbedUrl(?string $url): string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }

        if (str_contains($url, 'youtube.com/embed/')) {
            return $url;
        }

        if (preg_match('~(?:v=|youtu\.be/)([A-Za-z0-9_-]{6,})~', $url, $matches)) {
            return 'https://www.youtube.com/embed/' . $matches[1] . '?autoplay=0&enablejsapi=1&wmode=transparent&rel=0&showinfo=0';
        }

        return $url;
    }

    private function nightrideAlbum(): array
    {
        return [
            'title' => 'Nightride',
            'artist' => 'Tinashe',
            'cover' => 'assets/lucille/album1.jpg',
            'date' => 'November 4, 2016',
            'label' => 'RCA',
            'producer' => 'Allen Ritter',
            'discs' => '1',
            'categories' => ['new album', 'official release'],
            'tracks' => [
                ['title' => 'Key To The Highway', 'audio' => asset('assets/lucille/preview_key_to_the_highway.mp3')],
                ['title' => 'Paint It Black', 'audio' => asset('assets/lucille/preview_paint_it_black.mp3')],
            ],
            'buttons' => [
                ['label' => 'Ver Artistas', 'url' => '/talentos'],
                ['label' => 'Buscar en Tienda', 'url' => '/shop'],
            ],
            'content' => [
                'Nightride is the second studio album released by American singer Tinashe, released on November 4, 2016. The first single from the album, Company, was released on September 16, 2016.',
                'The album includes the promotional singles Ride of Your Life and Party Favors. The album is the first part of a double album completed with Joyride.',
            ],
        ];
    }

    private function singleEvent(string $slug): array
    {
        $event = Event::query()->published()->where('slug', $slug)->first();

        if (! $event instanceof Event) {
            abort(404);
        }

        $startsAt = $event->starts_at ?? now();
        $dateEs = $startsAt->locale('es')->translatedFormat('d \d\e F, Y');
        $timeEs = $startsAt->locale('es')->translatedFormat('H:i');
        $timezoneName = config('app.timezone', 'UTC');

        return [
            'slug'         => $event->slug,
            'title'        => $event->title,
            'categories'   => $event->categories ?? [],
            'date'         => $dateEs,
            'time'         => $timeEs . ' (' . $timezoneName . ')',
            'starts_at_iso'=> $startsAt->toIso8601String(),
            'is_cancelled' => (bool) $event->is_cancelled,
            'location'     => $event->location,
            'venue'        => $event->venue,
            'venue_url'    => $event->venue_url ?: '#',
            'ticket_url'   => $event->ticket_url ?: '#',
            'ticket_label' => $event->ticket_label ?: 'Tickets',
            'facebook_url' => $event->facebook_url ?: '',
            'poster'       => PublicMediaUrl::normalizePublicUrl($event->poster) ?: 'assets/lucille/ozzfest_poster.jpg',
            'embed'        => $event->embed_url ?: '',
            'map'          => $event->map_url ?: '',
            'content'      => \App\Support\TextList::toArray($event->content),
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, Album>
     */
    private function discographyFallbackAlbums()
    {
        return collect([
            ['title' => 'Nightride', 'slug' => 'nightride', 'artist' => 'Tinashe', 'cover_image' => 'assets/lucille/album1.jpg', 'released_at' => now()->subYears(3)],
            ['title' => 'Company', 'slug' => 'company', 'artist' => 'Tinashe', 'cover_image' => 'assets/lucille/album3.jpg', 'released_at' => now()->subYears(2)],
            ['title' => 'Stereotypes', 'slug' => 'stereotypes', 'artist' => 'Black Violin', 'cover_image' => 'assets/lucille/Stereotypes.jpg', 'released_at' => now()->subYears(2)->subMonths(3)],
            ['title' => 'Here', 'slug' => 'here', 'artist' => 'Alicia Keys', 'cover_image' => 'assets/lucille/album2.jpg', 'released_at' => now()->subYears(4)],
            ['title' => 'Because Of The Times', 'slug' => 'because-of-the-times', 'artist' => 'Kings of Leon', 'cover_image' => 'assets/lucille/becauseoftimes.jpg', 'released_at' => now()->subYears(5)],
            ['title' => 'Made Up Mind', 'slug' => 'made-up-mind', 'artist' => 'Tedeschi Trucks Band', 'cover_image' => 'assets/lucille/Made-Up-Mind.jpg', 'released_at' => now()->subYears(6)],
        ])->map(function (array $album): Album {
            return Album::make($album);
        });
    }

    /**
     * @return array{
     *     title:string,
     *     artist:string,
     *     cover:string,
     *     date:string,
     *     label:string,
     *     producer:string,
     *     discs:string,
     *     categories:array<int,string>,
     *     tracks:array<int,array{title:string,duration:string,audio:string}>,
     *     buttons:array<int,array{label:string,url:string}>,
     *     content:array<int,string>
     * }
     */
    private function adminAlbumViewData(Album $album): array
    {
        return [
            'title' => $album->title,
            'artist' => $album->artist,
            'cover' => $album->cover_image_url,
            'date' => $album->released_at ? \Carbon\Carbon::parse($album->released_at)->format('F j, Y') : 'N/A',
            'label' => 'Seven Rock Radio',
            'producer' => 'Admin',
            'discs' => '1',
            'categories' => ['new album', 'official release'],
            'tracks' => array_values(array_map(static function ($track): array {
                $track = is_array($track) ? $track : [];

                return [
                    'title' => (string) ($track['title'] ?? ''),
                    'duration' => (string) ($track['duration'] ?? ''),
                    'audio' => (string) ($track['audio'] ?? ''),
                ];
            }, is_array($album->tracks ?? null) ? $album->tracks : [])),
            'buttons' => $this->albumButtons($album),
            'content' => array_values(array_filter([
                $album->summary,
                'This album is managed from the admin panel and is now part of the public catalog.',
            ])),
        ];
    }

    /**
     * @return array{
     *     title:string,
     *     artist:string,
     *     cover:string,
     *     date:string,
     *     label:string,
     *     producer:string,
     *     discs:string,
     *     categories:array<int,string>,
     *     tracks:array<int,array{title:string,duration:string,audio:string}>,
     *     buttons:array<int,array{label:string,url:string}>,
     *     content:array<int,string>
     * }
     */
    private function talentAlbumViewData(array|TalentAlbum $album): array
    {
        $talent = data_get($album, 'talent');
        $audioMedia = collect(data_get($album, 'talent.media', []));

        $tracks = collect(data_get($album, 'tracks', []))
            ->values()
            ->map(function ($track, int $index) use ($audioMedia): array {
                $media = $audioMedia[$index] ?? null;
                $directAudio = trim((string) data_get($track, 'audio', ''));
                $linkedAudio = trim((string) data_get($track, 'url', ''));
                $mediaAudio = trim((string) data_get($media, 'url', ''));
                $audio = $directAudio !== '' ? $directAudio : ($linkedAudio !== '' ? $linkedAudio : $mediaAudio);

                return [
                    'title' => trim((string) (data_get($track, 'title') ?? data_get($track, 'name') ?? 'Track ' . ($index + 1))),
                    'duration' => (string) data_get($track, 'duration', ''),
                    'audio' => $audio,
                    'audio_source' => $directAudio !== '' ? 'direct' : ($linkedAudio !== '' ? 'linked' : ($mediaAudio !== '' ? 'talent-media' : 'none')),
                ];
            })
            ->all();

        $releaseDate = data_get($album, 'release_date');
        $releaseDateLabel = $releaseDate instanceof \DateTimeInterface
            ? $releaseDate->format('F j, Y')
            : (filled($releaseDate) ? \Illuminate\Support\Carbon::parse($releaseDate)->format('F j, Y') : 'N/A');
        $cover = PublicMediaUrl::normalizePublicUrl(data_get($album, 'cover_url'))
            ?: PublicMediaUrl::normalizePublicUrl(data_get($album, 'cover_image'))
            ?: asset('assets/lucille/man-597179_1920.jpg');

        return [
            'title' => (string) data_get($album, 'title', ''),
            'artist' => (string) data_get($talent, 'band_name', 'Artista'),
            'cover' => $cover,
            'date' => $releaseDateLabel,
            'label' => (string) data_get($talent, 'band_name', 'Seven Rock Radio'),
            'producer' => (string) data_get($talent, 'band_name', 'Talent'),
            'discs' => '1',
            'categories' => ['new album', 'official release'],
            'tracks' => $tracks,
            'buttons' => [],
            'content' => array_values(array_filter([
                data_get($album, 'description'),
                'This album is managed from the talent panel and is now part of the public catalog.',
            ])),
        ];
    }

    private function videosCatalog(): array
    {
        return [
            ['title' => 'Green Day', 'slug' => 'green-day', 'image' => 'assets/lucille/pedalboard-1511069_1920.jpg', 'url' => route('videos.single', ['slug' => 'green-day'])],
            ['title' => 'Chemical Romance', 'slug' => 'chemical-romance', 'image' => 'assets/lucille/music-1284505_1920.jpg', 'url' => route('videos.single', ['slug' => 'chemical-romance'])],
            ['title' => 'Bad Company', 'slug' => 'bad-company', 'image' => 'assets/lucille/guitar-1245856_1920.jpg', 'url' => route('videos.single', ['slug' => 'bad-company'])],
            ['title' => 'Freedom At 21', 'slug' => 'gold-on-the-ceiling', 'image' => 'assets/lucille/freedom_at_21.jpg', 'url' => route('videos.single', ['slug' => 'gold-on-the-ceiling'])],
        ];
    }

    private function singleVideo(): array
    {
        return [
            'title' => 'Freedom At 21',
            'artist' => 'Jack White',
            'image' => 'assets/lucille/freedom-at-21-header.jpg',
            'categories' => ['new album', 'single'],
            'embed' => 'https://www.youtube.com/embed/s92smjLq_38?autoplay=0&enablejsapi=1&wmode=transparent&rel=0&showinfo=0',
            'content' => [
                'Gold on the Ceiling is a song by American rock band The Black Keys. It is the third track from their seventh studio album El Camino and was released as the record second single on February 25, 2012.',
                'Two videos were shot for the song. The first features footage from the band concerts, as well as candid shots of them on tour.',
                'The song moves with a serrated organ growl, hand claps and a sharp garage-pop pulse that fits the Lucille video layout.',
            ],
        ];
    }

    private function photoAlbums(): array
    {
        return [
            ['title' => 'Minor Threat', 'image' => 'assets/lucille/life-864364_1920.jpg', 'categories' => ['Backstage', 'On tour'], 'url' => route('gallery.green-day'), 'span' => 'wide'],
            ['title' => 'Bad Company', 'image' => 'assets/lucille/night-1209938_1920.jpg', 'categories' => ['Backstage', 'On tour'], 'url' => route('gallery.green-day'), 'span' => 'tall'],
            ['title' => 'The Clash', 'image' => 'assets/lucille/guitar-1758005_1920.jpg', 'categories' => ['Music festivals', 'On tour'], 'url' => route('gallery.green-day'), 'span' => 'tall'],
            ['title' => 'Chemical Romance', 'image' => 'assets/lucille/street-1026246_1920.jpg', 'categories' => ['Backstage', 'Music festivals'], 'url' => route('gallery.green-day'), 'span' => 'wide'],
            ['title' => 'Green Day', 'image' => 'assets/lucille/summerfield-336672_1920.jpg', 'categories' => ['Music festivals', 'On tour'], 'url' => route('gallery.green-day'), 'span' => 'wide'],
        ];
    }

    private function photoAlbumImages(): array
    {
        return [
            ['image' => 'assets/lucille/summerfield-336672_1920.jpg', 'caption' => 'Summerfield'],
            ['image' => 'assets/lucille/night-1209938_1920.jpg', 'caption' => 'Night'],
            ['image' => 'assets/lucille/landscape-615429_1920.jpg', 'caption' => 'Landscape'],
            ['image' => 'assets/lucille/sunrise-1239727.jpg', 'caption' => 'Sunrise'],
            ['image' => 'assets/lucille/wolf-1341881_1920.jpg', 'caption' => 'Wolves'],
            ['image' => 'assets/lucille/fashion-1636868_1920.jpg', 'caption' => 'Fashion'],
            ['image' => 'assets/lucille/guitarist-407212_1920.jpg', 'caption' => 'Guitarist'],
            ['image' => 'assets/lucille/street-1026246_1920.jpg', 'caption' => 'Street'],
        ];
    }

    private function eventsCatalog(string $title, string $subtitle, string $description, mixed $events): View
    {
        return view('pages.events', [
            'pageTitle' => $title,
            'pageSubtitle' => $subtitle,
            'description' => $description,
            'events' => $events,
        ]);
    }

    private function blogPosts(): array
    {
        return [
            [
                'title' => 'Pagination Post',
                'date' => 'November 16, 2016',
                'category' => 'Singles',
                'categories' => ['Singles', 'Uncategorized'],
                'excerpt' => 'Jazz is rage. Jazz flows like water. Jazz never seems to begin or end.',
                'image' => 'assets/lucille/man-597179_1920.jpg',
            ],
            [
                'title' => 'Beautiful Typography',
                'date' => 'November 4, 2016',
                'category' => 'Typography',
                'categories' => ['Typography', 'Uncategorized'],
                'excerpt' => 'This is heading The bank manager long ago won the battle for the heart of...',
                'image' => null,
            ],
            [
                'title' => 'Portrait Post',
                'date' => 'October 13, 2016',
                'category' => 'Music',
                'categories' => ['Music', 'Uncategorized'],
                'excerpt' => 'Sometimes I will have sections that I am not quite sure how they fit in the puzzle...',
                'image' => 'assets/lucille/new-york-1209232_1920.jpg',
            ],
            [
                'title' => 'Sound Check',
                'date' => 'September 29, 2016',
                'category' => 'On Tour',
                'categories' => ['Discussion', 'Music', 'Uncategorized'],
                'excerpt' => 'The quiet minutes before doors open carry their own kind of rhythm.',
                'image' => 'assets/lucille/guitar-1245856_1920.jpg',
            ],
            [
                'title' => 'New design trends 2016',
                'date' => 'September 11, 2016',
                'category' => 'Design',
                'categories' => ['Design', 'Uncategorized'],
                'excerpt' => 'Jazz is rage. Jazz flows like water. Jazz never seems to begin or end.',
                'image' => 'assets/lucille/street-1026246_1920.jpg',
            ],
            [
                'title' => 'Lucille',
                'date' => 'September 6, 2016',
                'category' => 'Singles',
                'categories' => ['Discussion', 'Singles', 'Uncategorized'],
                'excerpt' => 'Remember the first time you went to a show and saw your favorite band.',
                'image' => 'assets/lucille/hipster-869222_1920.jpg',
            ],
            [
                'title' => 'Inspiration',
                'date' => 'September 6, 2016',
                'category' => 'Design',
                'categories' => ['Design', 'Uncategorized'],
                'excerpt' => 'Sometimes I will have sections that I am not quite sure how they fit in the puzzle.',
                'image' => 'assets/lucille/back-1822702_1920.jpg',
            ],
            [
                'title' => 'Music Industry',
                'date' => 'August 12, 2016',
                'category' => 'Music',
                'categories' => ['Music', 'Uncategorized'],
                'excerpt' => 'The music industry changes, but the pulse of a live room still matters.',
                'image' => 'assets/lucille/sunrise-1239727.jpg',
            ],
            [
                'title' => 'Fashion and Sound',
                'date' => 'July 20, 2016',
                'category' => 'Style',
                'categories' => ['Design', 'Music'],
                'excerpt' => 'The visual language of a band is part of the same performance.',
                'image' => 'assets/lucille/fashion-1636872_1920.jpg',
            ],
        ];
    }

    private function inspirationPost(): array
    {
        return [
            'title' => 'Inspiration',
            'date' => 'September 6, 2016',
            'author' => 'admin',
            'categories' => ['Design', 'Uncategorized'],
            'image' => 'assets/lucille/back-1822702_1920.jpg',
            'likes_count' => 0,
            'liked' => false,
            'content' => [
                'Sometimes I will have sections that I am not quite sure how they fit in the puzzle of a tune, they will get moved around; what I think was originally a verse ends up becoming the chorus, or what is an intro gets dropped as a hook, things get shifted around a lot.',
                'Inspiration comes from so many sources. Music, other fiction, the non-fiction I read, TV shows, films, news reports, people I know, stories I hear, misheard words or lyrics, dreams.',
                'When you make music, you are forming these invisible vibrations in the air into different shapes and consistencies and speeds in order to create music.',
                'Sometimes I will have sections that I am not quite sure how they fit in the puzzle of a tune, they will get moved around; what I think was originally a verse ends up becoming the chorus, or what is an intro gets dropped as a hook, things get shifted around a lot.',
            ],
            'quote' => 'I think music is so diverse today, and bands are so diverse. In this age of Coachella and European festivals, anything goes, so that allowed us to try different things.',
        ];
    }

    private function products(): array
    {
        $products = $this->safeValue(fn () => Product::query()->published()->ordered()->get(), collect());

        if ($products->isNotEmpty()) {
            return $products->map(fn (Product $product): array => $product->toCatalogArray())->all();
        }

        return array_map(function (array $product): array {
            $product['image'] = $this->resolvePublicImage($product['image'] ?? '');

            return $product;
        }, [
            ['slug' => 'bring-me-the-horizon', 'title' => 'Bring Me The Horizon T-Shirt', 'price' => '£30.00', 'image' => 'assets/lucille/shop-1.jpg', 'category' => 'T-SHIRTS', 'description' => 'Each t-shirt is unique with vintage finish and mini ribbed neckline.'],
            ['slug' => 'guns-n-roses-civil-war', 'title' => 'Guns N Roses Civil War T-Shirt', 'price' => '£28.00', 'image' => 'assets/lucille/shop-4.jpg', 'category' => 'T-SHIRTS', 'description' => 'Soft cotton shirt with a distressed print and a classic fit.'],
            ['slug' => 'guns-n-roses-drum', 'title' => 'Guns N Roses Drum T-Shirt', 'price' => '£30.00', 'image' => 'assets/lucille/shop-5.jpg', 'category' => 'T-SHIRTS', 'description' => 'Drum artwork tee with a washed finish and raw edge detail.'],
            ['slug' => 'led-zeppelin', 'title' => 'Led Zeppelin T-Shirt', 'price' => '£30.00', 'image' => 'assets/lucille/shop-2.jpg', 'category' => 'T-SHIRTS', 'description' => 'A vintage-style Led Zeppelin shirt with a soft worn feel.'],
            ['slug' => 'slayer', 'title' => 'Slayer T-Shirt', 'price' => '£19.00', 'regular_price' => '£30.00', 'image' => 'assets/lucille/shop-9.jpg', 'category' => 'T-SHIRTS', 'description' => 'Limited sale tee with a reduced price and bold front print.', 'sale' => true],
            ['slug' => 'the-beatles', 'title' => 'The Beatles T-Shirt', 'price' => '£30.00', 'image' => 'assets/lucille/beatles_t_shirt.jpeg', 'category' => 'T-SHIRTS', 'description' => 'Classic Beatles tee with a soft hand feel and retro print.'],
            ['slug' => 'the-doors-tee-shirt', 'title' => 'The Doors Tee Shirt', 'price' => '£28.00', 'image' => 'assets/lucille/shop-8.jpg', 'category' => 'T-SHIRTS', 'description' => 'Faded rock tee with a clean neckline and relaxed fit.'],
            ['slug' => 'the-who', 'title' => 'The Who T-Shirt', 'price' => '£30.00', 'image' => 'assets/lucille/shop-6.jpg', 'category' => 'T-SHIRTS', 'description' => 'The Who shirt with a vintage wash and durable cotton fabric.'],
        ]);
    }

    private function productBySlug(string $slug): array
    {
        /** @var Product|null $product */
        $product = $this->safeValue(fn () => Product::query()->published()->where('slug', $slug)->first(), null);

        if ($product) {
            return $product->toCatalogArray();
        }

        foreach ($this->fallbackProducts() as $fallback) {
            if ($fallback['slug'] === $slug) {
                return $fallback;
            }
        }

        return $this->fallbackProducts()[0];
    }

    private function relatedProducts(string $currentSlug): array
    {
        /** @var Product|null $currentProduct */
        $currentProduct = $this->safeValue(fn () => Product::query()->published()->where('slug', $currentSlug)->first(), null);

        if ($currentProduct) {
            $related = $this->safeValue(function () use ($currentProduct) {
                return Product::query()
                    ->published()
                    ->where('id', '!=', $currentProduct->id)
                    ->when($currentProduct->category, fn ($query) => $query->where('category', $currentProduct->category))
                    ->ordered()
                    ->limit(4)
                    ->get();
            }, collect());

            if ($related->isEmpty()) {
                $related = $this->safeValue(function () use ($currentProduct) {
                    return Product::query()
                        ->published()
                        ->where('id', '!=', $currentProduct->id)
                        ->ordered()
                        ->limit(4)
                        ->get();
                }, collect());
            }

            if ($related->isNotEmpty()) {
                return $related->map(fn (Product $product): array => $product->toCatalogArray())->all();
            }
        }

        return array_values(array_filter($this->fallbackProducts(), static fn (array $product): bool => in_array($product['slug'], [
            'slayer',
            'guns-n-roses-civil-war',
            'led-zeppelin',
            'the-who',
        ], true) && $product['slug'] !== $currentSlug));
    }

    private function fallbackProducts(): array
    {
        return [
            ['slug' => 'bring-me-the-horizon', 'title' => 'Bring Me The Horizon T-Shirt', 'price' => '£30.00', 'image' => 'assets/lucille/shop-1.jpg', 'category' => 'T-SHIRTS', 'description' => 'Each t-shirt is unique with vintage finish and mini ribbed neckline.'],
            ['slug' => 'guns-n-roses-civil-war', 'title' => 'Guns N Roses Civil War T-Shirt', 'price' => '£28.00', 'image' => 'assets/lucille/shop-4.jpg', 'category' => 'T-SHIRTS', 'description' => 'Soft cotton shirt with a distressed print and a classic fit.'],
            ['slug' => 'guns-n-roses-drum', 'title' => 'Guns N Roses Drum T-Shirt', 'price' => '£30.00', 'image' => 'assets/lucille/shop-5.jpg', 'category' => 'T-SHIRTS', 'description' => 'Drum artwork tee with a washed finish and raw edge detail.'],
            ['slug' => 'led-zeppelin', 'title' => 'Led Zeppelin T-Shirt', 'price' => '£30.00', 'image' => 'assets/lucille/shop-2.jpg', 'category' => 'T-SHIRTS', 'description' => 'A vintage-style Led Zeppelin shirt with a soft worn feel.'],
            ['slug' => 'slayer', 'title' => 'Slayer T-Shirt', 'price' => '£19.00', 'regular_price' => '£30.00', 'image' => 'assets/lucille/shop-9.jpg', 'category' => 'T-SHIRTS', 'description' => 'Limited sale tee with a reduced price and bold front print.', 'sale' => true],
            ['slug' => 'the-beatles', 'title' => 'The Beatles T-Shirt', 'price' => '£30.00', 'image' => 'assets/lucille/beatles_t_shirt.jpeg', 'category' => 'T-SHIRTS', 'description' => 'Classic Beatles tee with a soft hand feel and retro print.'],
            ['slug' => 'the-doors-tee-shirt', 'title' => 'The Doors Tee Shirt', 'price' => '£28.00', 'image' => 'assets/lucille/shop-8.jpg', 'category' => 'T-SHIRTS', 'description' => 'Faded rock tee with a clean neckline and relaxed fit.'],
            ['slug' => 'the-who', 'title' => 'The Who T-Shirt', 'price' => '£30.00', 'image' => 'assets/lucille/shop-6.jpg', 'category' => 'T-SHIRTS', 'description' => 'The Who shirt with a vintage wash and durable cotton fabric.'],
        ];
    }

    private function resolvePublicImage(string $path): string
    {
        return PublicMediaUrl::normalizePublicUrl($path) ?: asset($path);
    }

    public function trackPlay(): \Illuminate\Http\JsonResponse
    {
        $programName = request()->query('program');
        $archiveUrl = request()->query('archive_url');

        $masterProgram = null;

        if ($archiveUrl) {
            $parts = explode('/details/', (string) $archiveUrl);
            if (isset($parts[1])) {
                $identifier = explode('?', $parts[1])[0];
                $identifier = trim(explode('/', $identifier)[0]);
                if ($identifier !== '') {
                    $masterProgram = MasterProgram::query()->where('archive_identifier', $identifier)->first();
                }
            }
        }

        if (!$masterProgram && $programName) {
            $masterProgram = MasterProgram::query()->where('nombre', $programName)->first();
        }

        if ($masterProgram) {
            $masterProgram->increment('escuchas_locales');
            $masterProgram->vistas_totales = ($masterProgram->vistas_archive ?? 0) + $masterProgram->escuchas_locales;
            $masterProgram->save();

            return response()->json([
                'success' => true,
                'escuchas_locales' => $masterProgram->escuchas_locales,
                'vistas_totales' => $masterProgram->vistas_totales
            ]);
        }

        return response()->json(['success' => false]);
    }

    public static function extractEpisodeNumber(string $title, string $id = ''): ?int
    {
        $candidates = [$title, $id];
        foreach ($candidates as $cand) {
            if ($cand === '') {
                continue;
            }
            if (preg_match('/(?:^|[_\-\s]|ep|cap|episodio|capitulo|programa)[._\-\s#]*0*(\d{1,4})(?:[._\-\s]|$)/i', $cand, $matches)) {
                $n = (int) $matches[1];
                if ($n > 0 && $n < 10000) {
                    return $n;
                }
            }
        }
        return null;
    }

    public static function cleanEpisodeReviewText(?string $text, ?string $programGeneralDescription = null): ?string
    {
        if ($text === null) {
            return null;
        }

        $raw = trim($text);
        if ($raw === '') {
            return null;
        }

        // Si viene serializado en PHP o JSON
        if (preg_match('/^[aOs]:\d+:/', $raw) || ((str_starts_with($raw, '{') && str_ends_with($raw, '}')) || (str_starts_with($raw, '[') && str_ends_with($raw, ']')))) {
            try {
                $un = @unserialize($raw);
                if ($un !== false) {
                    if (is_string($un)) {
                        $raw = $un;
                    } elseif (is_array($un)) {
                        $raw = implode(' ', array_filter(array_map('strval', $un)));
                    }
                } else {
                    $dec = json_decode($raw, true);
                    if (is_string($dec)) {
                        $raw = $dec;
                    } elseif (is_array($dec)) {
                        $raw = implode(' ', array_filter(array_map('strval', $dec)));
                    }
                }
            } catch (\Throwable) {
            }
        }

        // Quitar etiquetas HTML y decodificar entidades
        $clean = strip_tags((string) $raw);
        $clean = html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Limpiar espacios redundantes y saltos excesivos
        $clean = preg_replace('/[ \t]+/', ' ', $clean);
        $clean = preg_replace('/(\r?\n){3,}/', "\n\n", $clean);
        $clean = trim($clean);

        if ($clean === '') {
            return null;
        }

        // Descartar nombres técnicos de archivo de audio
        if (preg_match('/\.(mp3|wav|ogg|m4a|aac)$/i', $clean) && strlen($clean) < 120) {
            return null;
        }

        // Descartar si es idéntico a la descripción general del programa o subconjunto exacto
        if ($programGeneralDescription !== null) {
            $genClean = trim(strip_tags($programGeneralDescription));
            if ($genClean !== '') {
                $lowerClean = mb_strtolower($clean);
                $lowerGen = mb_strtolower($genClean);
                if ($lowerClean === $lowerGen || (strlen($lowerClean) > 25 && str_contains($lowerGen, $lowerClean))) {
                    return null;
                }
            }
        }

        return $clean !== '' ? $clean : null;
    }
}
