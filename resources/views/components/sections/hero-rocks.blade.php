@props(['slides' => [], 'autoSlides' => [], 'interval' => 5000, 'transition' => 'slide'])

@php
    $rawSlides = is_array($slides)
        ? array_values(array_filter($slides, fn ($s) => ! empty($s['image'] ?? null) || (($s['media_type'] ?? 'image') === 'video' && ! empty($s['video_url'] ?? null))))
        : [];
    $autoSlides = is_array($autoSlides) ? array_values($autoSlides) : [];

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

    // Build exact sequence: Opening (10s) -> Groups (5s each) -> Closing (10s)
    $sequence = [];

    if (! empty($autoSlides)) {
        $openingRaw = collect($rawSlides)->first(fn ($s) => ($s['role'] ?? '') === 'opening')
            ?? ($rawSlides[0] ?? ['image' => $fallbackImage]);
        $closingRaw = collect($rawSlides)->first(fn ($s) => ($s['role'] ?? '') === 'closing')
            ?? ($rawSlides[1] ?? $rawSlides[0] ?? ['image' => $fallbackImage]);

        $sequence[] = $normalizeSeasonal($openingRaw, 'opening');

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

        $sequence[] = $normalizeSeasonal($closingRaw, 'closing');
    } else {
        foreach ($rawSlides as $idx => $s) {
            $role = ($s['role'] ?? '') ?: ($idx === count($rawSlides) - 1 && $idx > 0 ? 'closing' : 'opening');
            $sequence[] = $normalizeSeasonal($s, $role);
        }
    }

    $totalSlideCount = count($sequence);
    $durations = array_map(static fn (array $s): int => (int) ($s['duration_ms'] ?? 5000), $sequence);
@endphp

<section
    x-data="{
        active: 0,
        prevActive: 0,
        direction: 1,
        total: {{ $totalSlideCount }},
        durations: {{ Js::from($durations) }},
        timer: null,
        userPaused: false,
        hovered: false,
        focused: false,
        reducedMotion: false,
        dragStartX: 0,
        dragMoved: false,
        init() {
            const mq = window.matchMedia('(prefers-reduced-motion: reduce)');
            this.reducedMotion = mq.matches;
            mq.addEventListener('change', (e) => {
                this.reducedMotion = e.matches;
                this.syncAutoPlay();
            });
            this.syncVideos();
            this.syncAutoPlay();
        },
        get isPlaying() {
            return !this.userPaused && !this.reducedMotion && !this.hovered && !this.focused;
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
    role="region"
    aria-roledescription="carrusel"
    aria-label="Portada principal de Seven Rock Radio"
    class="relative overflow-hidden hero-rocks-section bg-[#0b0b0d]"
>
    {{-- Filtro SVG para efecto de papel rasgado --}}
    <svg width="0" height="0" class="absolute pointer-events-none" aria-hidden="true">
        <filter id="torn-paper">
            <feTurbulence type="fractalNoise" baseFrequency="0.04" numOctaves="3" result="noise" />
            <feDisplacementMap in="SourceGraphic" in2="noise" scale="4" xChannelSelector="R" yChannelSelector="G" />
        </filter>
    </svg>

    @foreach ($sequence as $index => $slide)
        @if ($slide['type'] === 'seasonal')
            {{-- ═══════════ Apertura / Cierre Navideño (recto, sin tarjetas superpuestas) ═══════════ --}}
            <div
                data-hero-slide="{{ $index }}"
                data-hero-role="{{ $slide['role'] }}"
                data-hero-duration="{{ $slide['duration_ms'] }}"
                :class="active === {{ $index }}
                    ? 'translate-x-0 opacity-100 z-20 pointer-events-auto'
                    : (active > {{ $index }} ? '-translate-x-full opacity-0 z-10 pointer-events-none' : 'translate-x-full opacity-0 z-10 pointer-events-none')"
                class="absolute inset-0 hero-slide transition-all duration-700 ease-out motion-reduce:transition-none"
                style="background-image: url('{{ $slide['image'] }}');"
                :aria-hidden="(active !== {{ $index }}).toString()"
                :inert="active !== {{ $index }}"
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
                        src="{{ $slide['image'] }}"
                        alt="{{ $slide['label'] }}"
                        class="hero-slide-img"
                        width="1920"
                        height="1080"
                        loading="{{ $index === 0 ? 'eager' : 'lazy' }}"
                        fetchpriority="{{ $index === 0 ? 'high' : 'low' }}"
                        decoding="{{ $index === 0 ? 'sync' : 'async' }}"
                        onerror="if (!this.dataset.fallbackApplied) { this.dataset.fallbackApplied = '1'; this.src = '{{ $fallbackImage }}'; this.parentElement.style.backgroundImage = 'url(\'{{ $fallbackImage }}\')'; }"
                    >
                @endif

                @if ($slide['action_url'] !== '')
                    <a
                        href="{{ $slide['action_url'] }}"
                        aria-label="{{ $slide['label'] }}"
                        class="absolute inset-0 z-20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[#c32720]"
                    ></a>
                @endif
            </div>
        @else
            {{-- ═══════════ Grupo intermedio con tarjetas de papel rasgado ═══════════ --}}
            @php
                $cards = $slide['cards'] ?? [];
                $cardCount = count($cards);
                $desktopCols = $cardCount <= 2 ? 'md:grid-cols-2 md:max-w-[760px]' : ($cardCount === 3 ? 'md:grid-cols-3 md:max-w-[1060px]' : 'md:grid-cols-2 lg:grid-cols-4 md:max-w-[1200px]');
            @endphp
            <div
                data-hero-slide="{{ $index }}"
                data-hero-group="{{ $slide['group'] }}"
                data-hero-duration="{{ $slide['duration_ms'] }}"
                :class="active === {{ $index }}
                    ? 'translate-x-0 opacity-100 z-20 pointer-events-auto'
                    : (active > {{ $index }} ? '-translate-x-full opacity-0 z-10 pointer-events-none' : 'translate-x-full opacity-0 z-10 pointer-events-none')"
                class="absolute inset-0 program-grid-slide bg-[#141110] transition-all duration-700 ease-out motion-reduce:transition-none"
                style="background-image: radial-gradient(circle at 50% 35%, rgba(195,39,32,0.16), rgba(12,12,14,0.96));"
                :aria-hidden="(active !== {{ $index }}).toString()"
                :inert="active !== {{ $index }}"
            >
                <div class="program-grid-noise"></div>
                <div class="program-grid-vignette-left"></div>
                <div class="program-grid-vignette-right"></div>

                <div class="relative z-20 mx-auto flex h-full w-full max-w-[1260px] flex-col justify-center px-3 sm:px-6 pt-24 pb-16 sm:pt-28 md:pt-28 md:pb-20">
                    {{-- Encabezado del grupo (siempre debajo de la barra de navegación) --}}
                    <div class="mb-4 sm:mb-6 text-center">
                        <span class="inline-block rounded bg-[#c32720]/90 px-2.5 py-0.5 font-display text-[10px] font-bold uppercase tracking-[0.22em] text-white shadow">
                            {{ $slide['label'] }}
                        </span>
                        <h2 class="mt-1.5 font-display text-xl sm:text-2xl md:text-3xl uppercase tracking-[0.06em] text-[#f5f5f5] drop-shadow-[0_2px_18px_rgba(0,0,0,0.9)]">
                            {{ $slide['label'] }}
                        </h2>
                    </div>

                    {{-- Tarjetas rasgadas: scroll horizontal táctil en móvil, grilla equilibrada en escritorio --}}
                    <div class="flex gap-4 overflow-x-auto snap-x snap-mandatory px-3 pb-3 md:mx-auto md:grid {{ $desktopCols }} md:gap-5 lg:gap-6 md:overflow-visible md:px-0 md:pb-0 w-full items-stretch">
                        @foreach ($cards as $ci => $card)
                            @php
                                $tilt = (float) ($card['tilt'] ?? 0);
                                $isVideo = ($slide['group'] ?? '') === 'videos';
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
                                        src="{{ $card['image'] }}"
                                        alt="{{ $card['title'] }}"
                                        loading="lazy"
                                        decoding="async"
                                        onerror="if (!this.dataset.fallbackApplied) { this.dataset.fallbackApplied = '1'; this.src = '{{ asset('assets/lucille/logo.png') }}'; }"
                                        class="h-full w-full object-cover"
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
</section>
