@props(['slides' => [], 'autoSlides' => [], 'interval' => 5000, 'transition' => 'slide', 'ambientDevControls' => null, 'dailyTribute' => null])

@php
    $showAmbientDevControls = $ambientDevControls !== null
        ? (bool) $ambientDevControls
        : ! app()->environment('production');
    $isRetiredHeroImage = static function (?string $img): bool {
        $normalized = strtolower(trim((string) $img));
        if ($normalized === '') {
            return false;
        }
        $path = parse_url($normalized, PHP_URL_PATH) ?: $normalized;

        return str_ends_with($path, 'audience_opt.jpg');
    };

    $rawSlides = is_array($slides)
        ? array_values(array_filter($slides, static function ($s) use ($isRetiredHeroImage): bool {
            if (! is_array($s)) {
                return false;
            }
            $isVideo = ($s['media_type'] ?? 'image') === 'video' && ! empty($s['video_url'] ?? null);
            $img = (string) ($s['image'] ?? '');
            if (! $isVideo && $isRetiredHeroImage($img)) {
                return false;
            }

            return $img !== '' || $isVideo;
        }))
        : [];
    $autoSlides = is_array($autoSlides) ? array_values($autoSlides) : [];

    // Demo de grupos intermedios SOLO en desarrollo (?hero_demo_groups=1), en memoria:
    // no crea registros ni existe en producción. Sirve para revisar el ambiente detrás de las tarjetas.
    $heroDemoGroups = ! app()->environment('production')
        && request()->query('hero_demo_groups') === '1'
        && empty($autoSlides);
    if ($heroDemoGroups) {
        $demoCard = static fn (string $img, string $title, string $subtitle, string $badge, string $action, float $tilt, bool $main = false): array => [
            'image' => asset('assets/lucille/' . $img),
            'object_position' => '50% 40%',
            'title' => $title,
            'subtitle' => $subtitle,
            'schedule' => '',
            'badge' => $badge,
            'url' => '#',
            'external' => false,
            'action_label' => $action,
            'is_main' => $main,
            'tilt' => $tilt,
        ];
        $autoSlides = [
            [
                'type' => 'group-cards',
                'group' => 'news',
                'label' => 'Noticias Rock (demo)',
                'cards' => [
                    $demoCard('guitar-1245856_1920.jpg', 'Demo · Gira de invierno', '1 de diciembre', 'Demo', 'Leer noticia', -2.4, true),
                    $demoCard('microphone-1206364_1920.jpg', 'Demo · Nuevo directo', '30 de noviembre', 'Demo', 'Leer noticia', 1.8),
                    $demoCard('guitarist-407212_1920.jpg', 'Demo · Entrevista exclusiva', '29 de noviembre', 'Demo', 'Leer noticia', -1.6),
                    $demoCard('audience_opt.jpg', 'Demo · Festival confirmado', '28 de noviembre', 'Demo', 'Leer noticia', 2.2),
                ],
            ],
            [
                'type' => 'group-cards',
                'group' => 'releases',
                'label' => 'Nuevos Lanzamientos (demo)',
                'cards' => [
                    $demoCard('album1.jpg', 'Demo · Álbum uno', 'Banda demo', 'Demo', 'Ver lanzamiento', -2.4, true),
                    $demoCard('album2.jpg', 'Demo · Álbum dos', 'Banda demo', 'Demo', 'Ver lanzamiento', 1.8),
                    $demoCard('album3.jpg', 'Demo · Álbum tres', 'Banda demo', 'Demo', 'Ver lanzamiento', -1.6),
                ],
            ],
        ];
    }

    $fallbackImage = asset('assets/lucille/pedalboard-1511069_1920.jpg');
    if (empty($rawSlides) && empty($autoSlides)) {
        $rawSlides = [['image' => $fallbackImage, 'role' => 'opening']];
    }

    $intermediateDelay = max(2000, (int) $interval);

    $normalizeSeasonal = static function (array $slide, string $role) use ($fallbackImage): array {
        $rawImg = trim((string) ($slide['image'] ?? ''));
        $imageUrl = $rawImg !== ''
            ? (str_starts_with($rawImg, 'http://') || str_starts_with($rawImg, 'https://') ? $rawImg : asset($rawImg))
            : $fallbackImage;

        $mediaType = ($slide['media_type'] ?? 'image') === 'video' && ! empty($slide['video_url'] ?? null) ? 'video' : 'image';
        $videoUrl = trim((string) ($slide['video_url'] ?? ''));
        $ytId = $mediaType === 'video' ? \App\Support\YouTubeUrl::videoId($videoUrl) : null;
        $durationSec = (int) ($slide['duration_seconds'] ?? 10);
        $durationMs = max(2000, min(60000, $durationSec * 1000));

        return [
            'type' => 'seasonal',
            'role' => $role,
            'label' => $role === 'closing' ? 'Cierre navideño' : 'Apertura navideña',
            'media_type' => $mediaType,
            'image' => $imageUrl,
            'video_url' => $videoUrl,
            'youtube_id' => $ytId,
            'action_url' => trim((string) ($slide['action_url'] ?? '')),
            'duration_ms' => $durationMs,
        ];
    };

    // Build exact sequence: Opening (10s) -> Groups (5s each) -> Closing (10s if distinct seasonal slide exists)
    $sequence = [];

    if (! empty($autoSlides)) {
        $openingRaw = collect($rawSlides)->first(fn ($s) => ($s['role'] ?? '') === 'opening')
            ?? ($rawSlides[0] ?? null);
        $closingRaw = collect($rawSlides)->first(fn ($s) => ($s['role'] ?? '') === 'closing')
            ?? ($dailyTribute ? ($rawSlides[0] ?? null) : ($rawSlides[1] ?? null));

        if ($dailyTribute) {
            $sequence[] = [
                'type' => 'seasonal',
                'role' => 'opening',
                'label' => $dailyTribute['artist'].' · '.$dailyTribute['date_label'],
                'media_type' => 'image',
                'image' => $dailyTribute['image'],
                'video_url' => '',
                'youtube_id' => null,
                'action_url' => $dailyTribute['url'],
                'duration_ms' => 10000,
            ];
        } elseif ($openingRaw !== null) {
            $sequence[] = $normalizeSeasonal($openingRaw, 'opening');
        }

        foreach ($autoSlides as $groupSlide) {
            $cards = $groupSlide['cards'] ?? [];
            if (empty($cards)) {
                continue;
            }
            $sequence[] = [
                'type' => 'group-cards',
                'group' => $groupSlide['group'] ?? 'group',
                'label' => $groupSlide['label'] ?? 'Destacados',
                'cards' => $cards,
                'duration_ms' => $intermediateDelay,
            ];
        }

        if ($closingRaw !== null) {
            $sequence[] = $normalizeSeasonal($closingRaw, 'closing');
        }
    } else {
        if ($dailyTribute) {
            $sequence[] = [
                'type' => 'seasonal',
                'role' => 'opening',
                'label' => $dailyTribute['artist'].' · '.$dailyTribute['date_label'],
                'media_type' => 'image',
                'image' => $dailyTribute['image'],
                'video_url' => '',
                'youtube_id' => null,
                'action_url' => $dailyTribute['url'],
                'duration_ms' => 10000,
            ];
        }
        foreach ($rawSlides as $idx => $s) {
            if ($dailyTribute && $idx === 0 && ($s['role'] ?? '') === 'opening') {
                continue;
            }
            $role = ($s['role'] ?? '') ?: ($idx === count($rawSlides) - 1 && ($idx > 0 || $dailyTribute) ? 'closing' : 'opening');
            $sequence[] = $normalizeSeasonal($s, $role);
        }
    }

    $normalOpening = ($openingRaw ?? null) !== null
        ? $normalizeSeasonal($openingRaw, 'opening')
        : ($sequence[0] ?? ['action_url' => '#navidad-con-actitud', 'label' => 'Seven Rock Radio']);
    $totalSlideCount = count($sequence);
    $durations = array_map(static fn (array $s): int => (int) ($s['duration_ms'] ?? 5000), $sequence);
    $slideKinds = array_map(static fn (array $s): string => $s['type'] === 'seasonal' ? 'seasonal' : 'group', $sequence);
@endphp

@push('preloads')
    @if (!empty($sequence[0]['image']))
        <link rel="preload" as="image" fetchpriority="high" href="{{ $sequence[0]['image'] }}">
    @endif
@endpush

<section
    x-data="{
        active: 0,
        assetsReady: document.readyState === 'complete',
        assetLoadHandler: null,
        holidayCurrent: {{ Js::from($dailyTribute) }},
        prevActive: 0,
        direction: 1,
        total: {{ $totalSlideCount }},
        durations: {{ Js::from($durations) }},
        kinds: {{ Js::from($slideKinds) }},
        timer: null,
        userPaused: false,
        holidayDialogOpen: false,
        hovered: false,
        focused: false,
        reducedMotion: false,
        dragStartX: 0,
        dragMoved: false,
        ambientDevEnabled: {{ Js::from($showAmbientDevControls) }},
        ambientMode: 'auto',
        ambientPhase: 'night',
        localTimeLabel: '',
        dayOpacity: 0,
        transitionOpacity: 0,
        nightOpacity: 1,
        inViewport: true,
        tabVisible: true,
        mobileStatic: false,
        ambientTimer: null,
        ambientObserver: null,
        onVisibilityChange: null,
        mqReducedMotion: null,
        mqMobileAmbient: null,
        posterObserver: null,
        posterResizeHandler: null,
        init() {
            this.assetLoadHandler = () => { this.assetsReady = true; };
            if (!this.assetsReady) window.addEventListener('load', this.assetLoadHandler, { once: true });
            this.mqReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
            this.reducedMotion = this.mqReducedMotion.matches;
            this.mqReducedMotion.addEventListener('change', (e) => {
                this.reducedMotion = e.matches;
                this.syncAutoPlay();
                this.syncAmbientTicker();
            });
            this.initAmbient();
            this.initPosterInset();
            this.syncVideos();
            this.syncAutoPlay();
        },
        destroy() {
            if (this.assetLoadHandler) window.removeEventListener('load', this.assetLoadHandler);
            this.posterObserver?.disconnect();
            if (this.posterResizeHandler) window.removeEventListener('resize', this.posterResizeHandler);
            if (this.timer) {
                clearTimeout(this.timer);
                this.timer = null;
            }
            if (this.ambientTimer) {
                clearTimeout(this.ambientTimer);
                this.ambientTimer = null;
            }
            if (this.ambientObserver) {
                this.ambientObserver.disconnect();
                this.ambientObserver = null;
            }
            if (this.onVisibilityChange) {
                document.removeEventListener('visibilitychange', this.onVisibilityChange);
                this.onVisibilityChange = null;
            }
        },
        initPosterInset() {
            if (!this.holidayCurrent) return;
            const header = document.querySelector('body > header');
            if (!header) return;
            this.posterResizeHandler = () => {
                const bounds = header.getBoundingClientRect();
                const overlap = Math.min(bounds.height, Math.max(0, bounds.bottom - this.$el.getBoundingClientRect().top));
                this.$el.style.setProperty('--christmas-header-inset', overlap + 'px');
            };
            this.posterResizeHandler();
            if (typeof ResizeObserver !== 'undefined') {
                this.posterObserver = new ResizeObserver(this.posterResizeHandler);
                this.posterObserver.observe(header);
            } else {
                window.addEventListener('resize', this.posterResizeHandler);
            }
        },
        get ambientPaused() {
            return !this.inViewport || !this.tabVisible || this.reducedMotion || this.mobileStatic;
        },
        get ambientIndicatorLabel() {
            const labels = {
                day: 'Ambiente de día',
                dawn: 'Amanecer',
                dusk: 'Atardecer',
                night: 'Ambiente nocturno',
            };
            const name = labels[this.ambientPhase] ?? 'Ambiente nocturno';
            const suffix = (this.ambientDevEnabled && this.ambientMode !== 'auto') ? ' (prueba)' : '';
            return this.localTimeLabel ? `${this.localTimeLabel} · ${name}${suffix}` : `${name}${suffix}`;
        },
        formatLocalTime24(dateObj) {
            const d = dateObj instanceof Date && !Number.isNaN(dateObj.getTime()) ? dateObj : new Date();
            const hh = String(d.getHours()).padStart(2, '0');
            const mm = String(d.getMinutes()).padStart(2, '0');
            return `${hh}:${mm}`;
        },
        smoothstep(edge0, edge1, x) {
            const t = Math.max(0, Math.min(1, (x - edge0) / (edge1 - edge0)));
            return t * t * (3 - 2 * t);
        },
        computeAmbientForDate(dateObj) {
            const d = dateObj instanceof Date && !Number.isNaN(dateObj.getTime()) ? dateObj : new Date();
            const h = d.getHours() + (d.getMinutes() / 60) + (d.getSeconds() / 3600);
            const r = (v) => Number(v.toFixed(3));

            // Amanecer 06:00–08:30: el humo se disipa primero, luego luz cálida, luego el sol de día.
            if (h >= 6 && h < 8.5) {
                return {
                    night: r(1 - this.smoothstep(6, 7, h)),
                    transition: r(Math.sin(Math.PI * this.smoothstep(6, 8.5, h))),
                    day: r(this.smoothstep(7.25, 8.5, h)),
                    phase: 'dawn',
                };
            }
            if (h >= 8.5 && h < 18) {
                return { day: 1, transition: 0, night: 0, phase: 'day' };
            }
            // Atardecer 18:00–21:00: el sol cede a la luz cálida; el humo solo entra al final.
            if (h >= 18 && h < 21) {
                return {
                    day: r(1 - this.smoothstep(18, 19.25, h)),
                    transition: r(Math.sin(Math.PI * this.smoothstep(18, 21, h))),
                    night: r(this.smoothstep(20, 21, h)),
                    phase: 'dusk',
                };
            }
            return { day: 0, transition: 0, night: 1, phase: 'night' };
        },
        shouldLoadSlideAssets(i) {
            return this.active === i || this.prevActive === i || (this.assetsReady && (this.active + 1) % this.total === i);
        },
        slideClass(i) {
            return this.active === i
                ? 'translate-x-0 opacity-100 z-20'
                : (this.active > i ? '-translate-x-full opacity-0 z-10' : 'translate-x-full opacity-0 z-10');
        },
        refreshAmbient(customDate = null) {
            const now = customDate instanceof Date && !Number.isNaN(customDate.getTime()) ? customDate : new Date();
            this.localTimeLabel = this.formatLocalTime24(now);

            let result;
            if (this.ambientDevEnabled && this.ambientMode !== 'auto') {
                if (this.ambientMode === 'day') {
                    result = { day: 1, transition: 0, night: 0, phase: 'day' };
                } else if (this.ambientMode === 'transition') {
                    result = { day: 0.12, transition: 1, night: 0, phase: 'dusk' };
                } else {
                    result = { day: 0, transition: 0, night: 1, phase: 'night' };
                }
            } else {
                result = this.computeAmbientForDate(now);
            }

            this.dayOpacity = result.day;
            this.transitionOpacity = result.transition;
            this.nightOpacity = result.night;
            this.ambientPhase = result.phase;
        },
        setAmbientMode(mode) {
            if (!this.ambientDevEnabled) return;
            this.ambientMode = ['auto', 'day', 'transition', 'night'].includes(mode) ? mode : 'auto';
            this.refreshAmbient();
            this.syncAmbientTicker();
        },
        syncAmbientTicker() {
            if (this.ambientTimer) {
                clearTimeout(this.ambientTimer);
                this.ambientTimer = null;
            }
            if (this.inViewport && this.tabVisible) {
                const now = new Date();
                const msToNextMinute = Math.max(500, ((60 - now.getSeconds()) * 1000) - now.getMilliseconds() + 50);
                this.ambientTimer = setTimeout(() => {
                    this.refreshAmbient();
                    this.syncAmbientTicker();
                }, msToNextMinute);
            }
        },
        initAmbient() {
            if (this.ambientDevEnabled) {
                const params = new URLSearchParams(window.location.search);
                const forced = (params.get('hero_ambient') || '').toLowerCase();
                if (['day', 'transition', 'night', 'auto'].includes(forced)) {
                    this.ambientMode = forced;
                } else if (forced === 'dawn' || forced === 'dusk') {
                    this.ambientMode = 'transition';
                }
            }

            this.mqMobileAmbient = window.matchMedia('(max-width: 767.98px), (hover: none) and (pointer: coarse)');
            this.mobileStatic = this.mqMobileAmbient.matches;
            this.mqMobileAmbient.addEventListener('change', (e) => {
                this.mobileStatic = e.matches;
            });

            this.tabVisible = !document.hidden;
            this.onVisibilityChange = () => {
                this.tabVisible = !document.hidden;
                if (this.tabVisible) {
                    this.refreshAmbient();
                }
                this.syncAmbientTicker();
            };
            document.addEventListener('visibilitychange', this.onVisibilityChange);

            if ('IntersectionObserver' in window) {
                this.ambientObserver = new IntersectionObserver((entries) => {
                    const entry = entries[0];
                    if (!entry) return;
                    const visible = entry.isIntersecting && entry.intersectionRatio > 0.01;
                    if (visible !== this.inViewport) {
                        this.inViewport = visible;
                        if (visible && this.ambientMode === 'auto') {
                            this.refreshAmbient();
                        }
                        this.syncAmbientTicker();
                    }
                }, { threshold: [0, 0.02] });
                this.ambientObserver.observe(this.$root);
            }

            this.refreshAmbient();
            this.syncAmbientTicker();
        },
        get isPlaying() {
            return !this.userPaused && !this.holidayDialogOpen && !this.reducedMotion && !this.hovered && !this.focused;
        },
        syncAutoPlay() {
            if (this.timer) {
                clearTimeout(this.timer);
                this.timer = null;
            }
            if (this.total >= 2 && this.isPlaying) {
                const ms = this.durations[this.active] ?? 5000;
                this.timer = setTimeout(() => {
                    this.next();
                }, ms);
            }
        },
        syncVideos() {
            this.$root.querySelectorAll('video[data-hero-video]').forEach((vid) => {
                const idx = Number(vid.dataset.slideIndex);
                if (idx === this.active) {
                    if (!vid.getAttribute('src') && vid.dataset.src) {
                        vid.setAttribute('src', vid.dataset.src);
                    }
                    vid.play().catch(() => {});
                } else {
                    vid.pause();
                }
            });
        },
        next() {
            this.direction = 1;
            this.prevActive = this.active;
            this.active = (this.active + 1) % this.total;
            this.syncVideos();
            this.syncAutoPlay();
        },
        prev() {
            this.direction = -1;
            this.prevActive = this.active;
            this.active = (this.active - 1 + this.total) % this.total;
            this.syncVideos();
            this.syncAutoPlay();
        },
        go(index) {
            if (index === this.active) return;
            this.direction = index > this.active ? 1 : -1;
            this.prevActive = this.active;
            this.active = index;
            this.syncVideos();
            this.syncAutoPlay();
        },
        togglePlayPause() {
            this.userPaused = !this.userPaused;
            this.syncAutoPlay();
        },
        onHover(state) {
            this.hovered = state;
            this.syncAutoPlay();
        },
        onFocus(state) {
            this.focused = state;
            this.syncAutoPlay();
        },
        onCardPointerDown(e) {
            this.dragStartX = e.clientX ?? 0;
            this.dragMoved = false;
        },
        onCardPointerMove(e) {
            if (Math.abs((e.clientX ?? 0) - this.dragStartX) > 10) {
                this.dragMoved = true;
            }
        },
        onCardClick(e) {
            if (this.dragMoved) {
                e.preventDefault();
                this.dragMoved = false;
            }
        }
    }"
    x-init="init"
    @mouseenter="onHover(true)"
    @mouseleave="onHover(false)"
    @focusin="onFocus(true)"
    @focusout="if (!$el.contains($event.relatedTarget)) onFocus(false)"
    @keydown.arrow-left="prev()"
    @keydown.arrow-right="next()"
    @hero-pause.window="onHover(true)"
    @hero-resume.window="onHover(false)"
    @hero-ambient-clock.window="if (ambientDevEnabled && $event.detail?.iso) { ambientMode = 'auto'; refreshAmbient(new Date($event.detail.iso)); syncAmbientTicker(); }"
    :style="`--hero-day-opacity: ${dayOpacity}; --hero-transition-opacity: ${transitionOpacity}; --hero-night-opacity: ${nightOpacity};`"
    :data-hero-ambient-phase="ambientPhase"
    :data-hero-ambient-mode="ambientMode"
    :data-hero-ambient-paused="ambientPaused ? 'true' : 'false'"
    :data-hero-active-kind="kinds[active] ?? 'seasonal'"
    role="region"
    aria-roledescription="carrusel"
    aria-label="Portada principal de Seven Rock Radio"
    x-on:christmas-updated.window="holidayCurrent = $event.detail.current"
    x-on:christmas-lightbox.window="holidayDialogOpen = $event.detail.open; syncAutoPlay()"
    class="relative overflow-hidden hero-rocks-section bg-[#0b0b0d]"
>
    {{-- Filtro SVG para efecto de papel rasgado --}}
    <svg width="0" height="0" class="absolute pointer-events-none" aria-hidden="true">
        <filter id="torn-paper">
            <feTurbulence type="fractalNoise" baseFrequency="0.04" numOctaves="3" result="noise" />
            <feDisplacementMap in="SourceGraphic" in2="noise" scale="4" xChannelSelector="R" yChannelSelector="G" />
        </filter>
    </svg>

    {{-- ═══════════ Piso 1: fondos de cada diapositiva (fotos, vídeo, degradados) ═══════════ --}}
    <div class="absolute inset-0 z-0" data-hero-stage="background">
        @foreach ($sequence as $index => $slide)
            @if ($slide['type'] === 'seasonal')
                <div
                    data-hero-slide-bg="{{ $index }}"
                    @if ($index !== 0) x-cloak @endif
                    :class="slideClass({{ $index }})"
                    class="absolute inset-0 hero-slide transition-all duration-700 ease-out motion-reduce:transition-none"
                    @if ($index === 0)
                        style="background-image: url('{{ $slide['image'] }}');"
                    @else
                        :style="{ backgroundImage: shouldLoadSlideAssets({{ $index }}) ? 'url(' + {{ Js::from($slide['image']) }} + ')' : 'none' }"
                    @endif
                    @if ($index === 0 && $dailyTribute)
                        :style="{ backgroundImage: 'url(' + (holidayCurrent?.image || {{ Js::from($normalOpening['image']) }}) + ')' }"
                        data-christmas-opening
                    @endif
                    :aria-hidden="(active !== {{ $index }}).toString()"
                >
                    @if ($slide['media_type'] === 'video' && $slide['youtube_id'])
                        <img src="{{ $slide['image'] }}" alt="{{ $slide['label'] }}" class="hero-slide-img" loading="{{ $index === 0 ? 'eager' : 'lazy' }}">
                        <template x-if="active === {{ $index }}">
                            <iframe
                                src="https://www.youtube.com/embed/{{ $slide['youtube_id'] }}?autoplay=1&mute=1&controls=0&loop=1&playlist={{ $slide['youtube_id'] }}&rel=0&playsinline=1"
                                title="{{ $slide['label'] }}"
                                class="absolute inset-0 z-10 h-full w-full pointer-events-none"
                                frameborder="0"
                                allow="autoplay; encrypted-media; picture-in-picture"
                            ></iframe>
                        </template>
                    @elseif ($slide['media_type'] === 'video' && $slide['video_url'] !== '')
                        <video
                            data-hero-video
                            data-slide-index="{{ $index }}"
                            data-src="{{ $slide['video_url'] }}"
                            poster="{{ $slide['image'] }}"
                            muted
                            loop
                            playsinline
                            preload="none"
                            class="hero-slide-img"
                        ></video>
                    @else
                        <img
                            @if ($index === 0)
                                src="{{ $slide['image'] }}"
                            @else
                                x-bind:src="shouldLoadSlideAssets({{ $index }}) ? {{ Js::from($slide['image']) }} : null"
                            @endif
                            @if ($index === 0 && $dailyTribute)
                                :src="holidayCurrent?.image || {{ Js::from($normalOpening['image']) }}"
                                :alt="holidayCurrent ? holidayCurrent.artist + ' · ' + holidayCurrent.date_label : {{ Js::from($normalOpening['label']) }}"
                                style="object-fit: contain; padding-top: var(--christmas-header-inset, 0px);"
                            @endif
                            alt="{{ $slide['label'] }}"
                            class="hero-slide-img"
                            width="1920"
                            height="1080"
                            loading="{{ $index === 0 ? 'eager' : 'lazy' }}"
                            fetchpriority="{{ $index === 0 ? 'high' : 'low' }}"
                            decoding="async"
                            onerror="if (!this.dataset.fallbackApplied) { this.dataset.fallbackApplied = '1'; this.src = '{{ $fallbackImage }}'; this.parentElement.style.backgroundImage = 'url(\'{{ $fallbackImage }}\')'; }"
                        >
                    @endif
                </div>
            @else
                <div
                    data-hero-slide-bg="{{ $index }}"
                    @if ($index !== 0) x-cloak @endif
                    :class="slideClass({{ $index }})"
                    class="absolute inset-0 program-grid-slide bg-[#141110] transition-all duration-700 ease-out motion-reduce:transition-none"
                    style="background-image: radial-gradient(circle at 50% 35%, rgba(195,39,32,0.16), rgba(12,12,14,0.96));"
                    aria-hidden="true"
                >
                    <div class="program-grid-noise"></div>
                    <div class="program-grid-vignette-left"></div>
                    <div class="program-grid-vignette-right"></div>
                </div>
            @endif
        @endforeach
    </div>

    {{-- ═══════════ Piso 2: UNA única capa ambiental compartida por todo el hero ═══════════ --}}
    <div class="hero-ambient" aria-hidden="true" data-hero-ambient>
        <div class="hero-ambient__band hero-ambient__band--day" :data-ambient-band-hidden="(dayOpacity <= 0.001).toString()">
            <div class="hero-ambient__day-beam hero-ambient__animated"></div>
            <div class="hero-ambient__day-shaft hero-ambient__animated"></div>
        </div>
        <div class="hero-ambient__band hero-ambient__band--transition" :data-ambient-band-hidden="(transitionOpacity <= 0.001).toString()">
            <div class="hero-ambient__twilight-glow"></div>
            <div class="hero-ambient__twilight-ray hero-ambient__animated"></div>
        </div>
        <div class="hero-ambient__band hero-ambient__band--night" :data-ambient-band-hidden="(nightOpacity <= 0.001).toString()">
            <div class="hero-ambient__smoke hero-ambient__smoke--1 hero-ambient__animated"></div>
            <div class="hero-ambient__smoke hero-ambient__smoke--2 hero-ambient__animated"></div>
            <div class="hero-ambient__smoke hero-ambient__smoke--3 hero-ambient__animated"></div>
            <div class="hero-ambient__smoke hero-ambient__smoke--4 hero-ambient__animated"></div>
        </div>
    </div>

    {{-- ═══════════ Piso 3: contenido interactivo (enlaces, encabezados y tarjetas) ═══════════ --}}
    <div class="absolute inset-0 z-20 pointer-events-none" data-hero-stage="foreground">
        @foreach ($sequence as $index => $slide)
            @if ($slide['type'] === 'seasonal')
                {{-- Apertura / Cierre Navideño (recto, sin tarjetas superpuestas) --}}
                <div
                    data-hero-slide="{{ $index }}"
                    data-hero-role="{{ $slide['role'] }}"
                    data-hero-duration="{{ $slide['duration_ms'] }}"
                    @if ($index !== 0) x-cloak @endif
                    :class="slideClass({{ $index }}) + (active === {{ $index }} ? ' pointer-events-auto' : ' pointer-events-none')"
                    class="absolute inset-0 transition-all duration-700 ease-out motion-reduce:transition-none"
                    :aria-hidden="(active !== {{ $index }}).toString()"
                    :inert="active !== {{ $index }}"
                >
                    @if ($slide['action_url'] !== '')
                        <a
                            href="{{ $slide['action_url'] }}"
                            @if ($index === 0 && $dailyTribute)
                                :href="holidayCurrent?.url || {{ Js::from($normalOpening['action_url'] ?: '#navidad-con-actitud') }}"
                                :aria-label="holidayCurrent ? 'Ampliar homenaje a ' + holidayCurrent.artist : {{ Js::from($normalOpening['label']) }}"
                            @endif
                            aria-label="{{ $slide['label'] }}"
                            class="absolute inset-0 z-20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[#c32720]"
                        ></a>
                    @endif
                </div>
            @else
                {{-- Grupo intermedio con tarjetas de papel rasgado --}}
                @php
                    $cards = $slide['cards'] ?? [];
                    $cardCount = count($cards);
                    $desktopCols = $cardCount <= 2 ? 'md:grid-cols-2 md:max-w-[760px]' : ($cardCount === 3 ? 'md:grid-cols-3 md:max-w-[1060px]' : 'md:grid-cols-2 lg:grid-cols-4 md:max-w-[1200px]');
                @endphp
                <div
                    data-hero-slide="{{ $index }}"
                    data-hero-group="{{ $slide['group'] }}"
                    data-hero-duration="{{ $slide['duration_ms'] }}"
                    @if ($index !== 0) x-cloak @endif
                    :class="slideClass({{ $index }}) + (active === {{ $index }} ? ' pointer-events-auto' : ' pointer-events-none')"
                    class="absolute inset-0 flex items-center justify-center overflow-hidden transition-all duration-700 ease-out motion-reduce:transition-none"
                    :aria-hidden="(active !== {{ $index }}).toString()"
                    :inert="active !== {{ $index }}"
                >
                    <div class="relative z-20 mx-auto flex h-full w-full max-w-[1260px] flex-col justify-center px-3 sm:px-6 pt-24 pb-16 sm:pt-28 md:pt-28 md:pb-20">
                        {{-- Encabezado del grupo sin repetición ni separación audible (siempre debajo de la barra de navegación) --}}
                        @php
                            $groupLabel = trim((string) ($slide['label'] ?? 'Destacados'));
                            $groupWords = preg_split('/\s+/u', $groupLabel, -1, PREG_SPLIT_NO_EMPTY) ?: [$groupLabel];
                            $isSingleWord = count($groupWords) === 1;
                            if (! $isSingleWord) {
                                $groupTopPart = $groupWords[0];
                                $groupBottomPart = implode(' ', array_slice($groupWords, 1));
                            } else {
                                $singleWord = $groupWords[0] ?? $groupLabel;
                                $wordLen = mb_strlen($singleWord);
                                $splitAt = $wordLen > 1 ? max(1, (int) floor($wordLen / 2)) : $wordLen;
                                $groupTopPart = mb_substr($singleWord, 0, $splitAt);
                                $groupBottomPart = mb_substr($singleWord, $splitAt);
                            }
                        @endphp
                        <div class="mb-4 sm:mb-6 text-center">
                            <h2 class="inline-flex {{ $isSingleWord ? 'flex-row flex-nowrap items-baseline justify-center whitespace-nowrap' : 'flex-col items-center' }}">
                                <span class="sr-only">{{ $groupLabel }}</span>
                                @if ($isSingleWord)
                                    <span aria-hidden="true" class="inline-block rounded bg-[#c32720]/90 pl-2 pr-0.5 py-0.5 font-display text-xl sm:text-2xl md:text-3xl font-bold uppercase leading-none tracking-[0.06em] text-white shadow-[0_2px_18px_rgba(0,0,0,0.65)]">{{ $groupTopPart }}</span>@if ($groupBottomPart !== '')<span aria-hidden="true" class="inline-block py-0.5 font-display text-xl sm:text-2xl md:text-3xl uppercase leading-none tracking-[0.06em] text-[#f5f5f5] drop-shadow-[0_2px_18px_rgba(0,0,0,0.9)]">{{ $groupBottomPart }}</span>@endif
                                @else
                                    <span aria-hidden="true" class="inline-block rounded bg-[#c32720]/90 px-2.5 py-0.5 font-display text-[10px] font-bold uppercase tracking-[0.22em] text-white shadow">
                                        {{ $groupTopPart }}
                                    </span>
                                    @if ($groupBottomPart !== '')
                                        <span aria-hidden="true" class="mt-1.5 font-display text-xl sm:text-2xl md:text-3xl uppercase tracking-[0.06em] text-[#f5f5f5] drop-shadow-[0_2px_18px_rgba(0,0,0,0.9)]">
                                            {{ $groupBottomPart }}
                                        </span>
                                    @endif
                                @endif
                            </h2>
                        </div>

                        {{-- Tarjetas rasgadas: scroll horizontal táctil en móvil, grilla equilibrada en escritorio --}}
                        <div class="flex gap-4 overflow-x-auto snap-x snap-mandatory px-3 pb-3 md:mx-auto md:grid {{ $desktopCols }} md:gap-5 lg:gap-6 md:overflow-visible md:px-0 md:pb-0 w-full items-stretch">
                            @foreach ($cards as $ci => $card)
                                @php
                                    $tilt = (float) ($card['tilt'] ?? 0);
                                    $isVideo = ($slide['group'] ?? '') === 'videos';
                                    $isReleaseCard = (($slide['group'] ?? '') === 'releases') || (($card['media_fit'] ?? 'cover') === 'contain');
                                    $aspectClass = $isVideo ? 'aspect-video' : 'aspect-[4/3]';
                                @endphp
                                <a
                                    href="{{ $card['url'] }}"
                                    @if (!empty($card['external'])) target="_blank" rel="noopener noreferrer" @endif
                                    aria-label="{{ $card['action_label'] }}: {{ $card['title'] }}"
                                    @pointerdown="onCardPointerDown($event)"
                                    @pointermove="onCardPointerMove($event)"
                                    @click="onCardClick($event)"
                                    class="group relative flex w-[74vw] max-w-[280px] shrink-0 snap-center md:w-auto md:max-w-none flex-col bg-[#f4f1ea] p-2 sm:p-2.5 shadow-[0_18px_42px_rgba(0,0,0,0.85)] transition-transform duration-300 ease-out hover:rotate-0 hover:-translate-y-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#c32720] focus-visible:ring-offset-2 focus-visible:ring-offset-[#121215]"
                                    style="transform: rotate({{ $tilt }}deg); filter: url(#torn-paper);"
                                >
                                    <div class="relative w-full {{ $aspectClass }} overflow-hidden bg-[#121215]">
                                        <img
                                            @if ($index === 0)
                                                src="{{ $card['image'] }}"
                                            @else
                                                x-bind:src="shouldLoadSlideAssets({{ $index }}) ? {{ Js::from($card['image']) }} : null"
                                            @endif
                                            fetchpriority="low"
                                            alt="{{ $card['title'] }}"
                                            loading="lazy"
                                            decoding="async"
                                            onerror="if (!this.dataset.fallbackApplied) { this.dataset.fallbackApplied = '1'; this.src = '{{ asset('assets/lucille/logo.png') }}'; }"
                                            class="h-full w-full {{ $isReleaseCard ? 'object-contain object-center p-1.5 bg-[#0e0e11]' : 'object-cover' }}"
                                            style="object-position: {{ $card['object_position'] ?? '50% 12%' }};"
                                        >
                                        <span class="absolute top-2.5 left-2.5 z-10 bg-[#c32720] px-2 py-0.5 text-[10px] font-bold uppercase tracking-widest text-white shadow">
                                            {{ $card['badge'] }}
                                        </span>
                                    </div>

                                    <div class="flex flex-1 flex-col justify-between bg-[#101012] p-3 text-left">
                                        <div>
                                            <p class="font-display text-sm sm:text-[15px] uppercase tracking-wider text-white line-clamp-2 leading-snug group-hover:text-[#ff5b52] transition-colors">
                                                {{ $card['title'] }}
                                            </p>
                                            @if (!empty($card['subtitle']))
                                                <p class="mt-1 font-sans text-[11px] uppercase tracking-wide text-gray-300 truncate">
                                                    {{ $card['subtitle'] }}
                                                </p>
                                            @endif
                                            @if (!empty($card['schedule']))
                                                <p class="mt-1 font-sans text-[11px] font-semibold text-[#ff5b52] truncate">
                                                    {{ $card['schedule'] }}
                                                </p>
                                            @endif
                                        </div>
                                        <span class="mt-2.5 inline-flex items-center gap-1 font-display text-[11px] uppercase tracking-[0.14em] text-gray-200 group-hover:text-white">
                                            {{ $card['action_label'] }} <span aria-hidden="true">&rarr;</span>
                                        </span>
                                    </div>
                                </a>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif
        @endforeach
    </div>

    {{-- Overlays sutiles solo en slides estacionales --}}
    <div class="pointer-events-none absolute inset-0 z-10 bg-[rgba(0,0,0,.18)]"></div>

    @if ($totalSlideCount > 1)
        <div class="absolute bottom-3 sm:bottom-4 left-1/2 z-30 flex -translate-x-1/2 items-center gap-1.5 rounded-full border border-white/10 bg-black/65 px-2.5 py-1 backdrop-blur-sm" role="group" aria-label="Controles del carrusel de portada">
            <button type="button"
                @click="prev()"
                aria-label="Diapositiva anterior"
                class="w-7 h-7 flex items-center justify-center rounded-full text-white/80 hover:text-white hover:bg-white/10 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-lucille-accent">
                <span aria-hidden="true">&lsaquo;</span>
            </button>

            <button type="button"
                @click="togglePlayPause()"
                :aria-label="isPlaying ? 'Pausar rotación del hero' : 'Reanudar rotación del hero'"
                :aria-pressed="(!isPlaying).toString()"
                class="w-7 h-7 flex items-center justify-center rounded-full text-white/80 hover:text-white hover:bg-white/10 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-lucille-accent">
                <svg x-show="isPlaying" class="w-2.5 h-2.5 fill-current" viewBox="0 0 24 24" aria-hidden="true"><rect x="6" y="4" width="4" height="16"/><rect x="14" y="4" width="4" height="16"/></svg>
                <svg x-show="!isPlaying" class="w-2.5 h-2.5 fill-current" viewBox="0 0 24 24" aria-hidden="true"><polygon points="5,3 19,12 5,21"/></svg>
            </button>

            @foreach ($sequence as $i => $s)
                <button type="button"
                    class="w-6 h-6 flex items-center justify-center p-0 bg-transparent rounded-full transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-lucille-accent"
                    @click="go({{ $i }})"
                    :aria-current="active === {{ $i }} ? 'true' : 'false'"
                    aria-label="Ir a {{ $s['label'] }} ({{ $i + 1 }} de {{ $totalSlideCount }})">
                    <span class="h-2 w-2 rounded-full border border-white/70 transition pointer-events-none" :class="active === {{ $i }} ? 'bg-lucille-accent border-lucille-accent scale-110' : 'bg-transparent'"></span>
                </button>
            @endforeach

            <button type="button"
                @click="next()"
                aria-label="Siguiente diapositiva"
                class="w-7 h-7 flex items-center justify-center rounded-full text-white/80 hover:text-white hover:bg-white/10 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-lucille-accent">
                <span aria-hidden="true">&rsaquo;</span>
            </button>
        </div>
    @endif

    <div
        class="hero-ambient-indicator"
        data-hero-ambient-indicator
        x-show="localTimeLabel !== ''"
        x-cloak
    >
        <span class="hero-ambient-indicator__dot" aria-hidden="true"></span>
        <span x-text="ambientIndicatorLabel"></span>
    </div>

    @if ($showAmbientDevControls)
        <div
            class="hero-ambient-dev"
            data-hero-ambient-dev-selector
            role="group"
            aria-label="Selector temporal de ambiente del hero (solo desarrollo)"
        >
            <span class="hero-ambient-dev__label">Ambiente (Dev)</span>
            <button
                type="button"
                class="hero-ambient-dev__btn"
                :class="{ 'is-active': ambientMode === 'auto' }"
                :aria-pressed="(ambientMode === 'auto').toString()"
                @click="setAmbientMode('auto')"
            >
                Auto
            </button>
            <button
                type="button"
                class="hero-ambient-dev__btn"
                :class="{ 'is-active': ambientMode === 'day' }"
                :aria-pressed="(ambientMode === 'day').toString()"
                @click="setAmbientMode('day')"
            >
                Día
            </button>
            <button
                type="button"
                class="hero-ambient-dev__btn"
                :class="{ 'is-active': ambientMode === 'transition' }"
                :aria-pressed="(ambientMode === 'transition').toString()"
                @click="setAmbientMode('transition')"
            >
                Transición
            </button>
            <button
                type="button"
                class="hero-ambient-dev__btn"
                :class="{ 'is-active': ambientMode === 'night' }"
                :aria-pressed="(ambientMode === 'night').toString()"
                @click="setAmbientMode('night')"
            >
                Noche
            </button>
        </div>
    @endif
</section>
