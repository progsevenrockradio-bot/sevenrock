<x-layouts.site :title="'Seven Rock Radio - Muro del Rock'" description="Descubre bandas y artistas independientes en el Muro del Rock de Seven Rock Radio. Bandas emergentes, audio aprobado y perfiles oficiales.">
    @php
        $isDemo = (bool) ($isDemoPreview ?? false);
        $formAction = $isDemo ? route('admin.muro.preview') : route('talents.explore');

        $defaultPlansList = [
            'free'    => ['label' => 'Plan Free'],
            'basic'   => ['label' => 'Plan Basic'],
            'pro'     => ['label' => 'Plan Pro'],
            'premium' => ['label' => 'Plan Premium'],
        ];
        $availablePlans = is_array($plans ?? null) && ! empty($plans) ? $plans : $defaultPlansList;
        $selectedPlanKey = (string) ($selectedPlan ?? '');
        $selectedCountryVal = (string) ($selectedCountry ?? '');
        $hasAudioFilter = (bool) ($hasAudio ?? false);
        $currentSort = ($sort ?? 'recent') === 'popular' ? 'popular' : 'recent';
        $currentView = ($viewMode ?? 'grid') === 'list' ? 'list' : 'grid';
        $hasActiveFilters = filled($search ?? '') || filled($selectedPlanKey) || filled($selectedCountryVal) || $hasAudioFilter;

        $planThemes = [
            'premium' => [
                'border'    => 'border-[#d4af37]/35 hover:border-[#d4af37]/70',
                'badge'     => 'border-[#d4af37]/40 bg-[#d4af37]/15 text-[#f3d36b]',
                'hoverText' => 'group-hover:text-[#f3d36b]',
                'label'     => 'Plan Premium',
            ],
            'pro' => [
                'border'    => 'border-[#60a5fa]/35 hover:border-[#60a5fa]/70',
                'badge'     => 'border-[#60a5fa]/40 bg-[#60a5fa]/15 text-[#93c5fd]',
                'hoverText' => 'group-hover:text-[#93c5fd]',
                'label'     => 'Plan Pro',
            ],
            'basic' => [
                'border'    => 'border-[#34d399]/35 hover:border-[#34d399]/70',
                'badge'     => 'border-[#34d399]/40 bg-[#34d399]/15 text-[#6ee7b7]',
                'hoverText' => 'group-hover:text-[#6ee7b7]',
                'label'     => 'Plan Basic',
            ],
            'free' => [
                'border'    => 'border-[#c32720]/30 hover:border-[#c32720]/70',
                'badge'     => 'border-white/20 bg-white/10 text-[#dcdcdc]',
                'hoverText' => 'group-hover:text-[#ff5b52]',
                'label'     => 'Plan Free',
            ],
        ];
    @endphp

    {{-- Banner de vista previa restringida (solo cuando se visualizan bandas de demostración) --}}
    @if ($isDemo)
        <div class="border-b border-amber-400/30 bg-amber-950/90 px-4 py-2.5 text-center text-xs text-amber-100">
            <strong class="uppercase tracking-wider text-amber-300">Vista previa restringida (Demostración):</strong>
            Estas 8 bandas son ficticias para revisar el diseño y no forman parte del catálogo público de Seven Rock Radio.
        </div>
    @endif

    {{-- ═══════════ CABECERA ROCKERA + BUSCADOR DESTACADO ═══════════ --}}
    <section class="relative overflow-hidden border-b border-white/10 bg-[#0d0d10]">
        <div class="absolute inset-0 bg-cover bg-center opacity-35" style="background-image: url('{{ asset('assets/lucille/headers/muro-del-rock-header.jpg') }}');"></div>
        <div class="absolute inset-0 bg-[radial-gradient(circle_at_25%_40%,rgba(195,39,32,0.28),transparent_55%),linear-gradient(180deg,rgba(10,10,12,0.65)_0%,rgba(12,12,15,0.96)_100%)]"></div>

        <div class="relative z-10 mx-auto max-w-[1220px] px-4 sm:px-6 pt-28 pb-10 md:pt-32 md:pb-12">
            <div class="grid gap-8 lg:grid-cols-[0.95fr_1.25fr] lg:items-center">
                <div>
                    <span class="inline-block font-display text-xs uppercase tracking-[0.26em] text-[#ff5b52]">El Muro del</span>
                    <h1 class="mt-1 font-display text-4xl sm:text-5xl md:text-6xl font-bold uppercase tracking-[0.04em] text-white drop-shadow-[0_4px_24px_rgba(0,0,0,0.8)]">
                        <span class="text-[#c32720]">ROCK</span>
                    </h1>
                    <p class="mt-3 max-w-md text-xs sm:text-sm uppercase tracking-[0.12em] text-gray-300 leading-relaxed">
                        Descubre bandas independientes, escucha adelantos aprobados y conecta con la escena de Seven Rock Radio.
                    </p>
                    <p class="mt-2 text-xs text-gray-400">
                        ¿Buscas dejar saludos en directo? Visita el <a href="{{ route('comunidad.muro') }}" class="text-[#ff5b52] hover:underline font-semibold">Muro de la Comunidad</a>.
                    </p>
                </div>

                <div>
                    <form method="GET" action="{{ $formAction }}" class="flex flex-col sm:flex-row gap-2.5 rounded-lg border border-white/15 bg-black/75 p-2 shadow-[0_20px_50px_rgba(0,0,0,0.75)] backdrop-blur-md">
                        <input type="hidden" name="plan" value="{{ $selectedPlanKey }}">
                        <input type="hidden" name="country" value="{{ $selectedCountryVal }}">
                        @if ($hasAudioFilter)<input type="hidden" name="has_audio" value="1">@endif
                        <input type="hidden" name="sort" value="{{ $currentSort }}">
                        <input type="hidden" name="view" value="{{ $currentView }}">
                        <label for="muro-search-input" class="sr-only">Buscar bandas, país o descripción</label>
                        <div class="relative flex-1 flex items-center">
                            <svg class="pointer-events-none absolute left-3 h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                            </svg>
                            <input
                                id="muro-search-input"
                                type="search"
                                name="search"
                                value="{{ $search ?? '' }}"
                                placeholder="Buscar bandas, país o presentación..."
                                class="h-11 w-full rounded bg-transparent pl-10 pr-3 text-sm text-white placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-[#c32720]"
                            >
                        </div>
                        <button type="submit" class="h-11 shrink-0 rounded bg-[#c32720] hover:bg-[#a9201a] px-6 font-display text-xs font-bold uppercase tracking-[0.16em] text-white transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white">
                            Buscar
                        </button>
                    </form>

                    @if ($countries->isNotEmpty())
                        <div class="mt-3 flex flex-wrap items-center gap-2 text-[11px] text-gray-400">
                            <span class="uppercase tracking-wider">Países disponibles:</span>
                            @foreach ($countries->take(6) as $countryOption)
                                <a
                                    href="{{ $formAction . '?' . http_build_query(array_filter(['country' => $countryOption, 'sort' => $currentSort, 'view' => $currentView])) }}"
                                    class="rounded-full border border-white/15 bg-white/5 px-3 py-1 text-gray-200 hover:border-[#c32720] hover:text-white transition-colors"
                                >
                                    {{ $countryOption }}
                                </a>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </section>

    <div class="relative bg-[#101012] text-[#dcdcdc] font-sans">
        {{-- ═══════════ BARRA DE FILTROS FIABLES ═══════════ --}}
        <section class="border-b border-white/10 bg-[#141418]">
            <div class="mx-auto max-w-[1220px] px-4 sm:px-6 py-3.5">
                <form method="GET" action="{{ $formAction }}" class="flex flex-wrap items-center gap-3">
                    <input type="hidden" name="search" value="{{ $search ?? '' }}">
                    <input type="hidden" name="sort" value="{{ $currentSort }}">
                    <input type="hidden" name="view" value="{{ $currentView }}">

                    <span class="inline-flex items-center gap-1.5 font-display text-xs font-bold uppercase tracking-[0.18em] text-[#ff5b52] mr-1">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                        </svg>
                        Filtrar
                    </span>

                    <div>
                        <label for="muro-country-filter" class="sr-only">País</label>
                        <select id="muro-country-filter" name="country" class="h-9 rounded border border-white/15 bg-[#101012] px-3 text-xs text-gray-200 focus:border-[#c32720] focus:outline-none">
                            <option value="">Todos los países</option>
                            @foreach ($countries as $countryOption)
                                <option value="{{ $countryOption }}" @selected($selectedCountryVal === $countryOption)>{{ $countryOption }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="muro-plan-filter" class="sr-only">Plan</label>
                        <select id="muro-plan-filter" name="plan" class="h-9 rounded border border-white/15 bg-[#101012] px-3 text-xs text-gray-200 focus:border-[#c32720] focus:outline-none">
                            <option value="">Todos los planes</option>
                            @foreach ($availablePlans as $key => $planItem)
                                @php
                                    $itemLabel = $planItem['label'] ?? ('Plan ' . ucfirst($key));
                                    if (! str_starts_with(strtolower($itemLabel), 'plan')) {
                                        $itemLabel = 'Plan ' . $itemLabel;
                                    }
                                @endphp
                                <option value="{{ $key }}" @selected($selectedPlanKey === (string) $key)>{{ $itemLabel }}</option>
                            @endforeach
                        </select>
                    </div>

                    <label class="inline-flex h-9 items-center gap-2 rounded border border-white/15 bg-[#101012] px-3 text-xs text-gray-200 cursor-pointer">
                        <input type="checkbox" name="has_audio" value="1" @checked($hasAudioFilter) class="h-3.5 w-3.5 rounded border-white/20 bg-black accent-[#c32720]">
                        <span>Con audio aprobado</span>
                    </label>

                    <button type="submit" class="h-9 rounded bg-white/10 hover:bg-[#c32720] px-4 font-display text-[11px] font-semibold uppercase tracking-[0.14em] text-white transition-colors">
                        Aplicar
                    </button>

                    @if ($hasActiveFilters)
                        <a href="{{ $formAction }}" class="h-9 inline-flex items-center rounded border border-white/15 px-3 text-xs text-gray-300 hover:bg-white/5 hover:text-white transition-colors">
                            Restablecer
                        </a>
                    @endif
                </form>
            </div>
        </section>

        {{-- ═══════════ FRANJA SUPERIOR: DESTACADAS ═══════════ --}}
        @if ($featuredTalents->isNotEmpty())
            <section class="mx-auto max-w-[1220px] px-4 sm:px-6 pt-8 pb-4" x-data="{ scrollFeatured(dir) { $refs.featuredTrack.scrollBy({ left: dir * 340, behavior: 'smooth' }); } }">
                <div class="flex items-center justify-between gap-4 mb-4">
                    <div class="flex flex-wrap items-baseline gap-2.5">
                        <h2 class="font-display text-lg uppercase tracking-[0.12em] text-white flex items-center gap-2">
                            <span class="text-[#d4af37]" aria-hidden="true">★</span> Destacadas
                        </h2>
                        <span class="text-xs text-gray-400">Bandas destacadas en el Muro del Rock</span>
                    </div>
                    <div class="hidden sm:flex items-center gap-1.5">
                        <button type="button" @click="scrollFeatured(-1)" aria-label="Desplazar destacadas a la izquierda" class="h-8 w-8 rounded-full border border-white/15 bg-white/5 text-white hover:bg-[#c32720] hover:border-[#c32720] transition-colors">&lsaquo;</button>
                        <button type="button" @click="scrollFeatured(1)" aria-label="Desplazar destacadas a la derecha" class="h-8 w-8 rounded-full border border-white/15 bg-white/5 text-white hover:bg-[#c32720] hover:border-[#c32720] transition-colors">&rsaquo;</button>
                    </div>
                </div>

                <div x-ref="featuredTrack" class="flex gap-4 overflow-x-auto snap-x snap-mandatory pb-2">
                    @foreach ($featuredTalents as $feat)
                        @php
                            $featTrack = $feat->media ? $feat->media->where('type', 'mp3')->first() : null;
                        @endphp
                        <article class="sevenrock-card-motion group relative flex w-[84vw] max-w-[380px] shrink-0 snap-start items-center gap-4 rounded-lg border border-white/15 bg-[#151519] p-3.5 shadow-lg hover:border-[#c32720]/60 transition-colors">
                            <div class="sevenrock-card-motion-frame relative h-24 w-24 shrink-0 overflow-hidden rounded border border-white/10 bg-[#0d0d10]">
                                @if ($feat->logoUrl())
                                    <img src="{{ $feat->logoUrl() }}" alt="{{ $feat->band_name }}" class="sevenrock-card-motion-media h-full w-full object-cover" loading="lazy">
                                @else
                                    <div class="flex h-full w-full items-center justify-center text-gray-500 font-display text-lg">7RR</div>
                                @endif
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="rounded bg-[#c32720] px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wider text-white">
                                        {{ $isDemo ? 'Demostración' : 'Destacada' }}
                                    </span>
                                    <span class="text-[10px] text-gray-400" title="Visitas al perfil y reacciones">
                                        {{ $feat->interacts }} interacciones
                                    </span>
                                </div>
                                <h3 class="mt-1 font-display text-base uppercase tracking-wider text-white truncate">{{ $feat->band_name }}</h3>
                                <p class="text-[11px] text-gray-400 truncate">{{ $feat->country ?: 'Escena independiente' }}</p>
                                <div class="mt-2 flex items-center justify-between gap-2">
                                    @if ($featTrack && ! empty($featTrack->url))
                                        <button type="button" data-quick-audio="{{ $featTrack->url }}" class="inline-flex h-7 items-center gap-1 rounded border border-white/15 bg-white/5 px-2 text-[10px] font-semibold uppercase tracking-wider text-gray-200 hover:bg-[#c32720] hover:border-[#c32720] hover:text-white transition-colors">
                                            <span aria-hidden="true">▶</span> Escuchar
                                        </button>
                                    @else
                                        <span class="text-[10px] text-gray-500">{{ $featTrack ? 'Audio demo' : 'Sin audio' }}</span>
                                    @endif

                                    @if ($isDemo)
                                        <span class="rounded border border-white/15 px-2.5 py-1 font-display text-[10px] uppercase tracking-wider text-gray-300">Vista previa</span>
                                    @else
                                        <a href="{{ route('talents.show', ['bandName' => $feat->band_name]) }}" class="rounded border border-white/20 bg-white/5 px-2.5 py-1 font-display text-[10px] uppercase tracking-wider text-white hover:bg-[#c32720] hover:border-[#c32720] transition-colors">
                                            Ver perfil
                                        </a>
                                    @endif
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- ═══════════ CATÁLOGO PRINCIPAL: EL MURO ═══════════ --}}
        <section class="mx-auto max-w-[1220px] px-4 sm:px-6 pt-6 pb-16">
            {{-- Barra de vistas (Recientes / Populares + Grid / Lista) --}}
            <div class="flex flex-wrap items-center justify-between gap-4 border-b border-white/10 pb-3 mb-6">
                <div class="flex flex-wrap items-center gap-4 sm:gap-6">
                    <h2 class="font-display text-xl uppercase tracking-[0.1em] text-white">El Muro</h2>
                    <nav aria-label="Orden del catálogo" class="flex items-center gap-4 text-xs font-display uppercase tracking-[0.14em]">
                        <a href="{{ $formAction . '?' . http_build_query(array_filter(['search' => $search ?? '', 'country' => $selectedCountryVal, 'plan' => $selectedPlanKey, 'has_audio' => $hasAudioFilter ? 1 : null, 'sort' => 'recent', 'view' => $currentView])) }}"
                           class="pb-1 border-b-2 transition-colors {{ $currentSort === 'recent' ? 'border-[#c32720] text-white' : 'border-transparent text-gray-400 hover:text-white' }}">
                            Recientes
                        </a>
                        <a href="{{ $formAction . '?' . http_build_query(array_filter(['search' => $search ?? '', 'country' => $selectedCountryVal, 'plan' => $selectedPlanKey, 'has_audio' => $hasAudioFilter ? 1 : null, 'sort' => 'popular', 'view' => $currentView])) }}"
                           title="Ordenado por interacciones (visitas al perfil y reacciones)"
                           class="pb-1 border-b-2 transition-colors {{ $currentSort === 'popular' ? 'border-[#c32720] text-white' : 'border-transparent text-gray-400 hover:text-white' }}">
                            Populares
                        </a>
                    </nav>
                    <span class="hidden md:inline text-[11px] text-gray-400">Populares ordena por interacciones registradas (visitas y reacciones).</span>
                </div>

                <div class="flex items-center gap-2 text-xs">
                    <span class="text-gray-400 uppercase tracking-wider text-[10px]">Vista:</span>
                    <a href="{{ $formAction . '?' . http_build_query(array_filter(['search' => $search ?? '', 'country' => $selectedCountryVal, 'plan' => $selectedPlanKey, 'has_audio' => $hasAudioFilter ? 1 : null, 'sort' => $currentSort, 'view' => 'grid'])) }}"
                       aria-label="Vista en cuadrícula"
                       class="inline-flex h-8 w-8 items-center justify-center rounded border {{ $currentView === 'grid' ? 'border-[#c32720] bg-[#c32720] text-white' : 'border-white/15 bg-white/5 text-gray-300 hover:text-white' }}">
                        ⊞
                    </a>
                    <a href="{{ $formAction . '?' . http_build_query(array_filter(['search' => $search ?? '', 'country' => $selectedCountryVal, 'plan' => $selectedPlanKey, 'has_audio' => $hasAudioFilter ? 1 : null, 'sort' => $currentSort, 'view' => 'list'])) }}"
                       aria-label="Vista en lista"
                       class="inline-flex h-8 w-8 items-center justify-center rounded border {{ $currentView === 'list' ? 'border-[#c32720] bg-[#c32720] text-white' : 'border-white/15 bg-white/5 text-gray-300 hover:text-white' }}">
                        ☰
                    </a>
                </div>
            </div>

            {{-- Grid o Lista de Tarjetas --}}
            <div class="{{ $currentView === 'list' ? 'space-y-4' : 'grid gap-5 grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 items-stretch' }}">
                @forelse ($talents as $talent)
                    @php
                        $tracks = $talent->media
                            ? $talent->media->where('type', 'mp3')->filter(fn ($m) => ! empty($m->url))->take(3)->values()
                            : collect();
                        $latestTrack = $tracks->first();
                        $hasDemoTrack = $isDemo && $talent->media && $talent->media->where('type', 'mp3')->isNotEmpty();

                        $planKey = strtolower((string) ($talent->plan ?? 'free'));
                        $theme = $planThemes[$planKey] ?? $planThemes['free'];

                        $socials = array_filter([
                            'instagram' => $talent->instagram_url,
                            'spotify'   => $talent->spotify_url,
                            'youtube'   => $talent->youtube_url,
                            'tiktok'    => $talent->tiktok_url,
                            'website'   => $talent->website_url,
                        ]);
                    @endphp

                    <article class="sevenrock-card-motion group relative flex {{ $currentView === 'list' ? 'flex-col sm:flex-row' : 'flex-col' }} overflow-hidden rounded-lg border {{ $theme['border'] }} bg-[#141418] shadow-lg transition-colors duration-200">
                        {{-- Fotografía con efecto de desplazamiento e inclinación --}}
                        <div class="sevenrock-card-motion-frame relative {{ $currentView === 'list' ? 'aspect-[16/10] sm:w-64 sm:shrink-0' : 'aspect-[4/3] w-full' }} bg-[#0d0d10]">
                            @if ($talent->logoUrl())
                                <img
                                    src="{{ $talent->logoUrl() }}"
                                    alt="{{ $talent->band_name }}"
                                    loading="lazy"
                                    decoding="async"
                                    class="sevenrock-card-motion-media h-full w-full object-cover"
                                >
                            @else
                                <div class="flex h-full w-full items-center justify-center bg-[#101012] text-gray-500">
                                    <span class="font-display text-2xl tracking-widest">7RR</span>
                                </div>
                            @endif

                            {{-- Badges sobre la imagen --}}
                            <div class="pointer-events-none absolute top-2.5 left-2.5 right-2.5 z-10 flex items-start justify-between gap-2">
                                <span class="rounded border {{ $theme['badge'] }} px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider backdrop-blur-xs">
                                    {{ $theme['label'] }}
                                </span>
                                @if ($isDemo)
                                    <span class="rounded bg-amber-500 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider text-black shadow">
                                        Demostración
                                    </span>
                                @elseif ($talent->is_featured)
                                    <span class="rounded bg-[#c32720] px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider text-white shadow">
                                        Destacada
                                    </span>
                                @endif
                            </div>

                            {{-- Detalle sutil de papel rasgado en la base de la foto --}}
                            <div class="pointer-events-none absolute inset-x-0 bottom-0 h-3 bg-[#141418]" style="clip-path: polygon(0 100%, 0 35%, 8% 70%, 16% 20%, 27% 75%, 39% 25%, 52% 80%, 64% 30%, 76% 75%, 89% 25%, 100% 65%, 100% 100%);"></div>
                        </div>

                        {{-- Cuerpo de la tarjeta --}}
                        <div class="flex flex-1 flex-col justify-between p-4">
                            <div>
                                <h3 class="font-display text-lg uppercase tracking-[0.06em] text-white {{ $theme['hoverText'] }} transition-colors line-clamp-1">
                                    {{ $talent->band_name }}
                                </h3>
                                <p class="mt-0.5 flex items-center gap-1 text-[11px] text-gray-400">
                                    <span aria-hidden="true">📍</span>
                                    <span>{{ $talent->country ?: 'Escena independiente' }}</span>
                                </p>
                                <p class="mt-2.5 text-xs leading-relaxed text-gray-300 line-clamp-3">
                                    {{ $talent->bio ?: 'Proyecto musical independiente en el catálogo de Seven Rock Radio.' }}
                                </p>
                            </div>

                            <div class="mt-4 space-y-3">
                                {{-- Audio aprobado (independiente, sin anidar en otro enlace) --}}
                                @if ($latestTrack)
                                    <div class="rounded border border-white/10 bg-black/40 p-2.5" data-muro-audio-box>
                                        <div class="flex items-center gap-2.5">
                                            <button type="button" data-muro-play data-src="{{ $latestTrack->url }}" aria-label="Reproducir adelanto de {{ $talent->band_name }}" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-white text-black hover:bg-[#c32720] hover:text-white transition-colors">
                                                <span data-play-icon aria-hidden="true">▶</span>
                                            </button>
                                            <div class="min-w-0 flex-1">
                                                <div class="truncate text-[10px] font-medium text-gray-300">{{ $latestTrack->title ?: $latestTrack->filename }}</div>
                                                <input type="range" min="0" max="100" value="0" data-muro-seek aria-label="Progreso de audio" class="lucille-range-slider mt-1 w-full">
                                            </div>
                                        </div>
                                        <audio preload="none" class="hidden"></audio>
                                    </div>
                                @elseif ($hasDemoTrack)
                                    <div class="rounded border border-white/10 bg-black/40 p-2.5 text-[11px] text-gray-400 flex items-center justify-between">
                                        <span>▶ Adelanto de audio (demostración)</span>
                                        <span class="text-[10px] text-amber-300">Demo</span>
                                    </div>
                                @endif

                                {{-- Métrica fiel + Redes sociales --}}
                                <div class="flex items-center justify-between gap-2 text-[11px] text-gray-400">
                                    <span title="Visitas al perfil y reacciones">{{ $talent->interacts }} interacciones</span>
                                    @if (! empty($socials))
                                        <div class="flex items-center gap-2">
                                            @foreach ($socials as $network => $socialUrl)
                                                <a href="{{ $socialUrl }}" target="_blank" rel="noopener noreferrer" aria-label="{{ ucfirst($network) }} de {{ $talent->band_name }}" class="rounded border border-white/15 bg-white/5 px-1.5 py-0.5 text-[10px] uppercase text-gray-300 hover:border-[#c32720] hover:text-white transition-colors">
                                                    {{ strtoupper(substr($network, 0, 2)) }}
                                                </a>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>

                                {{-- Botón principal --}}
                                @if ($isDemo)
                                    <button type="button" disabled aria-label="Vista previa de demostración para {{ $talent->band_name }}" class="w-full rounded border border-white/15 bg-white/5 py-2 font-display text-xs uppercase tracking-[0.16em] text-gray-300 cursor-not-allowed">
                                        Vista previa (Demo)
                                    </button>
                                @else
                                    <a href="{{ route('talents.show', ['bandName' => $talent->band_name]) }}" aria-label="Ver perfil de {{ $talent->band_name }}" class="block w-full rounded border border-[#c32720]/60 bg-[#c32720]/15 py-2 text-center font-display text-xs font-semibold uppercase tracking-[0.16em] text-white hover:bg-[#c32720] transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white">
                                        Ver perfil
                                    </a>
                                @endif
                            </div>
                        </div>
                    </article>
                @empty
                    <div class="col-span-full rounded-lg border border-white/10 bg-[#141418] p-10 text-center">
                        <h3 class="font-display text-xl uppercase tracking-[0.10em] text-white">
                            {{ $hasActiveFilters ? 'Búsqueda sin resultados' : 'Catálogo del Muro del Rock' }}
                        </h3>
                        <p class="mt-2 text-sm text-gray-400 max-w-md mx-auto">
                            {{ $hasActiveFilters ? 'No se encontraron bandas con los filtros seleccionados.' : 'Todavía no hay bandas visibles en esta vista.' }}
                        </p>
                        <div class="mt-5 flex flex-wrap justify-center gap-3">
                            @if ($hasActiveFilters)
                                <a href="{{ $formAction }}" class="rounded bg-[#c32720] px-5 py-2 text-xs font-display uppercase tracking-wider text-white">Limpiar filtros</a>
                            @endif
                            <a href="{{ route('talents.register') }}" class="rounded border border-white/15 bg-white/5 px-5 py-2 text-xs font-display uppercase tracking-wider text-white hover:bg-white/10">Registrar banda</a>
                        </div>
                    </div>
                @endforelse
            </div>

            {{-- Paginación --}}
            @if ($talents->hasPages())
                <div class="mt-8">
                    {{ $talents->links() }}
                </div>
            @endif
        </section>

        {{-- ═══════════ CIERRE CON INVITACIÓN A REGISTRAR BANDA (BORDE PAPEL RASGADO) ═══════════ --}}
        <section class="relative border-t border-white/10 bg-[#0b0b0e] py-12 overflow-hidden">
            <div class="mx-auto max-w-[1220px] px-4 sm:px-6">
                <div class="relative overflow-hidden rounded-lg border border-[#c32720]/40 bg-[linear-gradient(90deg,rgba(195,39,32,0.22)_0%,rgba(16,16,20,0.96)_45%,rgba(16,16,20,0.98)_100%)] p-6 sm:p-8 shadow-2xl">
                    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-6">
                        <div>
                            <h2 class="font-display text-2xl sm:text-3xl font-bold uppercase tracking-[0.06em] text-white">
                                ¿Tienes una banda?
                            </h2>
                            <p class="mt-1.5 text-xs sm:text-sm uppercase tracking-[0.12em] text-gray-300">
                                Súbela al Muro del Rock, muestra tu música y conecta con la audiencia de Seven Rock Radio.
                            </p>
                        </div>
                        <a href="{{ route('talents.register') }}" class="inline-flex shrink-0 items-center justify-center gap-2 rounded bg-[#c32720] hover:bg-[#a9201a] px-6 py-3 font-display text-xs font-bold uppercase tracking-[0.16em] text-white shadow-lg transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white">
                            Subir mi banda <span aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </div>
            </div>
        </section>
    </div>

    @push('scripts')
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        let activeAudio = null;
        let activeBtn = null;

        document.addEventListener('click', (e) => {
            const playBtn = e.target.closest('[data-muro-play]');
            if (playBtn) {
                const box = playBtn.closest('[data-muro-audio-box]');
                const audio = box?.querySelector('audio');
                const seek = box?.querySelector('[data-muro-seek]');
                const icon = playBtn.querySelector('[data-play-icon]');
                if (!audio || !playBtn.dataset.src) return;

                if (activeAudio && activeAudio !== audio) {
                    activeAudio.pause();
                    if (activeBtn) {
                        const prevIcon = activeBtn.querySelector('[data-play-icon]');
                        if (prevIcon) prevIcon.textContent = '▶';
                    }
                }

                if (!audio.src) {
                    audio.src = playBtn.dataset.src;
                }

                if (audio.paused) {
                    audio.play().then(() => {
                        if (icon) icon.textContent = '❚❚';
                        activeAudio = audio;
                        activeBtn = playBtn;
                    }).catch(() => {});
                } else {
                    audio.pause();
                    if (icon) icon.textContent = '▶';
                }

                if (seek && !audio.dataset.boundSeek) {
                    audio.dataset.boundSeek = '1';
                    audio.addEventListener('timeupdate', () => {
                        if (audio.duration) {
                            seek.value = Math.round((audio.currentTime / audio.duration) * 100);
                        }
                    });
                    audio.addEventListener('ended', () => {
                        if (icon) icon.textContent = '▶';
                        seek.value = 0;
                    });
                    seek.addEventListener('input', () => {
                        if (audio.duration) {
                            audio.currentTime = (seek.value / 100) * audio.duration;
                        }
                    });
                }
            }

            const quickBtn = e.target.closest('[data-quick-audio]');
            if (quickBtn && quickBtn.dataset.quickAudio) {
                if (!activeAudio) {
                    activeAudio = new Audio();
                }
                if (activeAudio.src === quickBtn.dataset.quickAudio && !activeAudio.paused) {
                    activeAudio.pause();
                } else {
                    activeAudio.src = quickBtn.dataset.quickAudio;
                    activeAudio.play().catch(() => {});
                }
            }
        });
    });
    </script>
    @endpush
</x-layouts.site>
