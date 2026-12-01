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
        $showPopularSort = (bool) ($hasPopularData ?? false);
        $currentSort = ($showPopularSort && ($sort ?? 'recent') === 'popular') ? 'popular' : 'recent';
        $currentView = ($viewMode ?? 'grid') === 'list' ? 'list' : 'grid';
        $hasActiveFilters = filled($search ?? '') || filled($selectedPlanKey) || filled($selectedCountryVal) || $hasAudioFilter;

        $planThemes = [
            'premium' => [
                'border'    => 'border-[#d4af37]/35 hover:border-[#d4af37]/75',
                'badge'     => 'border-[#d4af37]/45 bg-black/75 text-[#f3d36b]',
                'btn'       => 'border-[#d4af37]/60 bg-[#d4af37]/10 text-[#f3d36b] hover:bg-[#d4af37] hover:text-black',
                'hoverText' => 'group-hover:text-[#f3d36b]',
                'label'     => 'Plan Premium',
            ],
            'pro' => [
                'border'    => 'border-[#60a5fa]/35 hover:border-[#60a5fa]/75',
                'badge'     => 'border-[#60a5fa]/45 bg-black/75 text-[#93c5fd]',
                'btn'       => 'border-[#60a5fa]/60 bg-[#60a5fa]/10 text-[#93c5fd] hover:bg-[#60a5fa] hover:text-black',
                'hoverText' => 'group-hover:text-[#93c5fd]',
                'label'     => 'Plan Pro',
            ],
            'basic' => [
                'border'    => 'border-[#34d399]/35 hover:border-[#34d399]/75',
                'badge'     => 'border-[#34d399]/45 bg-black/75 text-[#6ee7b7]',
                'btn'       => 'border-[#34d399]/60 bg-[#34d399]/10 text-[#6ee7b7] hover:bg-[#34d399] hover:text-black',
                'hoverText' => 'group-hover:text-[#6ee7b7]',
                'label'     => 'Plan Basic',
            ],
            'free' => [
                'border'    => 'border-[#c32720]/35 hover:border-[#c32720]/80',
                'badge'     => 'border-white/25 bg-black/75 text-[#e5e5e5]',
                'btn'       => 'border-[#c32720]/65 bg-[#c32720]/15 text-white hover:bg-[#c32720]',
                'hoverText' => 'group-hover:text-[#ff5b52]',
                'label'     => 'Plan Free',
            ],
        ];

        $socialMeta = [
            'instagram' => ['label' => 'Instagram', 'color' => 'hover:border-[#E4405F] hover:text-[#E4405F]'],
            'spotify'   => ['label' => 'Spotify',   'color' => 'hover:border-[#1DB954] hover:text-[#1DB954]'],
            'youtube'   => ['label' => 'YouTube',   'color' => 'hover:border-[#FF0000] hover:text-[#FF0000]'],
            'tiktok'    => ['label' => 'TikTok',    'color' => 'hover:border-[#25F4EE] hover:text-[#25F4EE]'],
            'website'   => ['label' => 'Web',       'color' => 'hover:border-[#ff5b52] hover:text-[#ff5b52]'],
        ];
        $muroBannerUrl = \App\Models\ThemeSetting::current()->talents_banner_url;
        $usesDefaultMuroBanner = str_ends_with((string) $muroBannerUrl, 'assets/lucille/muro-del-rock-banner.png');
    @endphp

    {{-- ═══════════ CABECERA ROCKERA CON IMAGEN ORIGINAL DE JOSÉ + BUSCADOR DESTACADO ═══════════ --}}
    <section class="relative overflow-hidden border-b border-white/10 bg-[#09090c]">
        {{-- Fondo ambiental derivado exclusivamente de la imagen original del Muro --}}
        <div class="pointer-events-none absolute inset-0 bg-cover bg-center opacity-25 blur-md scale-105" style="background-image: url('{{ $muroBannerUrl }}');"></div>
        <div class="pointer-events-none absolute inset-0 bg-[linear-gradient(180deg,rgba(9,9,12,0.82)_0%,rgba(9,9,12,0.72)_45%,rgba(14,14,18,0.98)_100%)]"></div>

        <div class="relative z-10 mx-auto max-w-[1220px] px-4 sm:px-6 pt-24 pb-8 md:pt-28 md:pb-10">
            <h1 class="sr-only">El Muro del Rock — Catálogo de bandas y artistas independientes de Seven Rock Radio</h1>

            {{-- Banner de vista previa restringida (solo cuando se visualizan bandas de demostración) --}}
            @if ($isDemo)
                <div class="mb-5 rounded-lg border border-amber-400/40 bg-amber-950/95 px-4 py-2.5 text-center text-xs text-amber-100 shadow-lg backdrop-blur-xs">
                    <strong class="uppercase tracking-wider text-amber-300">Vista previa restringida (Demostración):</strong>
                    Estas 8 bandas, sus redes de ejemplo y el audio local son ficticios para revisar el diseño. No crean registros ni aparecen en el catálogo público.
                </div>
            @endif

            {{-- Arte original de cabecera diseñado por José (muro-del-rock-banner.png / .webp) --}}
            <div class="relative overflow-hidden rounded-xl border border-white/10 bg-[#08080a] shadow-[0_24px_60px_rgba(0,0,0,0.82)]">
                <picture class="block w-full">
                    @if ($usesDefaultMuroBanner)
                        <source srcset="{{ asset('assets/lucille/muro-del-rock-banner.webp') }}" type="image/webp">
                    @endif
                    <img
                        src="{{ $muroBannerUrl }}"
                        alt="Muro del Rock - Talentos de la Comunidad - Seven Rock Radio"
                        width="1024"
                        height="361"
                        style="aspect-ratio: 1024 / 361;"
                        class="block w-full h-auto max-w-full object-cover"
                        loading="eager"
                        fetchpriority="high"
                        decoding="async"
                    >
                </picture>
                <div class="pointer-events-none absolute inset-x-0 bottom-0 h-16 bg-gradient-to-t from-[#0b0b0f] via-[#0b0b0f]/55 to-transparent"></div>
            </div>

            {{-- Franja integrada del buscador destacado + países disponibles + enlace a Comunidad --}}
            <div class="relative z-20 -mt-5 sm:-mt-7 mx-auto max-w-[980px] px-2 sm:px-4">
                <form method="GET" action="{{ $formAction }}" class="flex flex-col sm:flex-row gap-2.5 rounded-xl border border-white/15 bg-[#0b0b0f]/95 p-2.5 shadow-[0_22px_54px_rgba(0,0,0,0.88)] backdrop-blur-md">
                    <input type="hidden" name="plan" value="{{ $selectedPlanKey }}">
                    <input type="hidden" name="country" value="{{ $selectedCountryVal }}">
                    @if ($hasAudioFilter)<input type="hidden" name="has_audio" value="1">@endif
                    <input type="hidden" name="sort" value="{{ $currentSort }}">
                    <input type="hidden" name="view" value="{{ $currentView }}">
                    <label for="muro-search-input" class="sr-only">Buscar bandas, país o presentación</label>
                    <div class="relative flex-1 flex items-center">
                        <svg class="pointer-events-none absolute left-3.5 h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                        </svg>
                        <input
                            id="muro-search-input"
                            type="search"
                            name="search"
                            value="{{ $search ?? '' }}"
                            placeholder="Buscar bandas, país o presentación..."
                            class="h-11 w-full rounded-lg bg-transparent pl-10 pr-3 text-sm text-white placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-[#c32720]"
                        >
                    </div>
                    <button type="submit" class="h-11 shrink-0 rounded-lg bg-[#c32720] hover:bg-[#a9201a] px-7 font-display text-xs font-bold uppercase tracking-[0.18em] text-white shadow-lg shadow-[#c32720]/20 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white">
                        Buscar
                    </button>
                </form>

                <div class="mt-3.5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2.5 text-[11px] text-gray-400">
                    @if ($countries->isNotEmpty())
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="uppercase tracking-wider text-gray-400">Países disponibles:</span>
                            @foreach ($countries->take(6) as $countryOption)
                                <a
                                    href="{{ $formAction . '?' . http_build_query(array_filter(['country' => $countryOption, 'sort' => $currentSort, 'view' => $currentView])) }}"
                                    class="rounded-full border {{ $selectedCountryVal === $countryOption ? 'border-[#c32720] bg-[#c32720]/20 text-white' : 'border-white/15 bg-black/50 text-gray-200 hover:border-[#c32720] hover:text-white' }} px-3 py-1 transition-colors"
                                >
                                    {{ $countryOption }}
                                </a>
                            @endforeach
                        </div>
                    @endif
                    <p class="text-xs text-gray-400 sm:text-right">
                        ¿Buscas dejar saludos en directo? <a href="{{ route('comunidad.muro') }}" class="text-[#ff5b52] hover:underline font-semibold">Muro de la Comunidad</a>.
                    </p>
                </div>
            </div>
        </div>
    </section>

    {{-- Cuerpo con textura carbón original Lucille (dark-background.webp / .jpg) --}}
    <div class="relative overflow-x-clip bg-[#121215] text-[#dcdcdc] font-sans">
        <div class="pointer-events-none absolute inset-0 z-0 bg-cover bg-center bg-no-repeat opacity-25 mix-blend-luminosity" style="background-image: -webkit-image-set(url('{{ asset('assets/lucille/dark-background.webp') }}') 1x, url('{{ asset('assets/lucille/dark-background.jpg') }}') 1x); background-image: image-set(url('{{ asset('assets/lucille/dark-background.webp') }}') type('image/webp'), url('{{ asset('assets/lucille/dark-background.jpg') }}') type('image/jpeg'));"></div>
        <div class="pointer-events-none absolute inset-0 z-0 bg-gradient-to-b from-[#121215]/75 via-[#121215]/88 to-[#121215]"></div>
        <div class="relative z-10">
        {{-- ═══════════ BARRA DE FILTROS FIABLES ═══════════ --}}
        <section class="border-b border-white/10 bg-[#141419]/95">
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
                        <select id="muro-country-filter" name="country" class="h-9 rounded-md border border-white/15 bg-[#0e0e12] px-3 text-xs text-gray-200 focus:border-[#c32720] focus:outline-none">
                            <option value="">Todos los países</option>
                            @foreach ($countries as $countryOption)
                                <option value="{{ $countryOption }}" @selected($selectedCountryVal === $countryOption)>{{ $countryOption }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="muro-plan-filter" class="sr-only">Plan</label>
                        <select id="muro-plan-filter" name="plan" class="h-9 rounded-md border border-white/15 bg-[#0e0e12] px-3 text-xs text-gray-200 focus:border-[#c32720] focus:outline-none">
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

                    <label class="inline-flex h-9 items-center gap-2 rounded-md border border-white/15 bg-[#0e0e12] px-3 text-xs text-gray-200 cursor-pointer hover:border-white/30 transition-colors">
                        <input type="checkbox" name="has_audio" value="1" @checked($hasAudioFilter) class="h-3.5 w-3.5 rounded border-white/20 bg-black accent-[#c32720]">
                        <span>Con audio aprobado</span>
                    </label>

                    <button type="submit" class="h-9 rounded-md bg-white/10 hover:bg-[#c32720] px-4 font-display text-[11px] font-semibold uppercase tracking-[0.14em] text-white transition-colors">
                        Aplicar
                    </button>

                    @if ($hasActiveFilters)
                        <a href="{{ $formAction }}" class="h-9 inline-flex items-center rounded-md border border-white/15 px-3 text-xs text-gray-300 hover:bg-white/5 hover:text-white transition-colors">
                            Restablecer
                        </a>
                    @endif
                </form>
            </div>
        </section>

        {{-- ═══════════ FRANJA SUPERIOR: DESTACADAS ═══════════ --}}
        @if ($featuredTalents->isNotEmpty())
            <section class="mx-auto max-w-[1220px] px-4 sm:px-6 pt-8 pb-4" x-data="{ scrollFeatured(dir) { $refs.featuredTrack.scrollBy({ left: dir * 380, behavior: 'smooth' }); } }">
                <div class="flex items-center justify-between gap-4 mb-4">
                    <div class="flex flex-wrap items-baseline gap-2.5">
                        <h2 class="font-display text-lg uppercase tracking-[0.12em] text-white flex items-center gap-2">
                            <span class="text-[#d4af37]" aria-hidden="true">★</span> Destacadas
                        </h2>
                        <span class="text-xs text-gray-400">No te pierdas estas bandas en Seven Rock Radio</span>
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
                        <article class="sevenrock-card-motion sevenrock-card-motion--compact group relative flex w-[86vw] sm:w-[375px] shrink-0 snap-start overflow-hidden rounded-xl border border-white/15 bg-[#15151a] shadow-lg hover:border-[#c32720]/65 transition-colors">
                            <div class="sevenrock-card-motion-frame relative w-32 sm:w-36 shrink-0 bg-[#0d0d10]">
                                <div class="sevenrock-card-motion-reveal sevenrock-card-motion-reveal--compact" aria-hidden="true">
                                    <span class="sevenrock-card-motion-reveal-label">Destacada</span>
                                    <p class="text-[11px] leading-snug text-gray-200 line-clamp-3">{{ $feat->bio ?: $feat->band_name }}</p>
                                </div>
                                @if ($feat->logoUrl())
                                    <img src="{{ $feat->logoUrl() }}" alt="{{ $feat->band_name }}" class="sevenrock-card-motion-media h-full w-full object-cover" loading="lazy">
                                @else
                                    <div class="flex h-full w-full items-center justify-center text-gray-500 font-display text-lg">7RR</div>
                                @endif
                                <div class="pointer-events-none absolute inset-y-0 right-0 z-10 w-10 bg-gradient-to-l from-[#15151a] to-transparent"></div>
                            </div>

                            <div class="min-w-0 flex-1 p-3.5 flex flex-col justify-between">
                                <div>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="rounded bg-[#c32720] px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wider text-white">
                                            {{ $isDemo ? 'Demostración' : 'Destacada' }}
                                        </span>
                                        <span class="text-[10px] text-gray-400" title="Visitas al perfil y reacciones">
                                            {{ $feat->interacts }} interacciones
                                        </span>
                                    </div>
                                    <h3 class="mt-1.5 font-display text-base font-semibold uppercase tracking-wider text-white truncate">{{ $feat->band_name }}</h3>
                                    <p class="mt-0.5 flex items-center gap-1 text-[11px] text-gray-400 truncate">
                                        <svg class="h-3 w-3 shrink-0 text-[#c32720]" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a2 2 0 01-2.828 0l-4.243-4.243a8 8 0 1111.314 0z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                                        </svg>
                                        <span class="truncate">{{ $feat->country ?: 'Escena independiente' }}</span>
                                    </p>
                                    <p class="mt-1 text-[11px] text-gray-300/90 line-clamp-1">{{ $feat->bio ?: 'Proyecto independiente en Seven Rock Radio.' }}</p>
                                </div>

                                <div class="mt-2.5 flex items-center justify-between gap-2">
                                    @if ($featTrack && ! empty($featTrack->url))
                                        <button type="button" data-quick-audio="{{ $featTrack->url }}" aria-label="Escuchar adelanto de {{ $feat->band_name }}" class="inline-flex h-7 items-center gap-1.5 rounded-full border border-white/20 bg-white/10 px-2.5 text-[10px] font-semibold uppercase tracking-wider text-white hover:bg-[#c32720] hover:border-[#c32720] transition-colors">
                                            <span data-quick-icon aria-hidden="true">▶</span>
                                            <span>{{ $isDemo ? 'Audio demo' : 'Escuchar' }}</span>
                                        </button>
                                    @else
                                        <span class="text-[10px] text-gray-500">Sin adelanto</span>
                                    @endif

                                    @if ($isDemo)
                                        <span class="rounded border border-white/15 bg-black/30 px-2.5 py-1 font-display text-[10px] uppercase tracking-wider text-gray-300">Demo</span>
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
            {{-- Barra de vistas (Recientes / Populares si hay datos + Grid / Lista) --}}
            <div class="flex flex-wrap items-center justify-between gap-4 border-b border-white/10 pb-3 mb-6">
                <div class="flex flex-wrap items-center gap-4 sm:gap-6">
                    <h2 class="font-display text-xl font-bold uppercase tracking-[0.1em] text-white">El Muro</h2>
                    <nav aria-label="Orden del catálogo" class="flex items-center gap-5 text-xs font-display uppercase tracking-[0.14em]">
                        <a href="{{ $formAction . '?' . http_build_query(array_filter(['search' => $search ?? '', 'country' => $selectedCountryVal, 'plan' => $selectedPlanKey, 'has_audio' => $hasAudioFilter ? 1 : null, 'sort' => 'recent', 'view' => $currentView])) }}"
                           class="pb-1 border-b-2 transition-colors {{ $currentSort === 'recent' ? 'border-[#c32720] text-white' : 'border-transparent text-gray-400 hover:text-white' }}">
                            Recientes
                        </a>
                        @if ($showPopularSort)
                            <a href="{{ $formAction . '?' . http_build_query(array_filter(['search' => $search ?? '', 'country' => $selectedCountryVal, 'plan' => $selectedPlanKey, 'has_audio' => $hasAudioFilter ? 1 : null, 'sort' => 'popular', 'view' => $currentView])) }}"
                               title="Ordenado por interacciones registradas (visitas al perfil y reacciones)"
                               class="pb-1 border-b-2 transition-colors {{ $currentSort === 'popular' ? 'border-[#c32720] text-white' : 'border-transparent text-gray-400 hover:text-white' }}">
                                Populares
                            </a>
                        @endif
                    </nav>
                    @if ($showPopularSort)
                        <span class="hidden md:inline text-[11px] text-gray-400">Populares refleja visitas al perfil y reacciones registradas.</span>
                    @endif
                </div>

                <div class="flex items-center gap-2 text-xs">
                    <span class="text-gray-400 uppercase tracking-wider text-[10px]">Vista:</span>
                    <a href="{{ $formAction . '?' . http_build_query(array_filter(['search' => $search ?? '', 'country' => $selectedCountryVal, 'plan' => $selectedPlanKey, 'has_audio' => $hasAudioFilter ? 1 : null, 'sort' => $currentSort, 'view' => 'grid'])) }}"
                       aria-label="Vista en cuadrícula"
                       class="inline-flex h-8 w-8 items-center justify-center rounded border transition-colors {{ $currentView === 'grid' ? 'border-[#c32720] bg-[#c32720] text-white' : 'border-white/15 bg-white/5 text-gray-300 hover:text-white' }}">
                        <svg class="h-4 w-4" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true">
                            <path d="M1 2.5A1.5 1.5 0 012.5 1h3A1.5 1.5 0 017 2.5v3A1.5 1.5 0 015.5 7h-3A1.5 1.5 0 011 5.5v-3zm8 0A1.5 1.5 0 0110.5 1h3A1.5 1.5 0 0115 2.5v3A1.5 1.5 0 0113.5 7h-3A1.5 1.5 0 019 5.5v-3zm-8 8A1.5 1.5 0 012.5 9h3A1.5 1.5 0 017 10.5v3A1.5 1.5 0 015.5 15h-3A1.5 1.5 0 011 13.5v-3zm8 0A1.5 1.5 0 0110.5 9h3a1.5 1.5 0 011.5 1.5v3a1.5 1.5 0 01-1.5 1.5h-3A1.5 1.5 0 019 13.5v-3z"/>
                        </svg>
                    </a>
                    <a href="{{ $formAction . '?' . http_build_query(array_filter(['search' => $search ?? '', 'country' => $selectedCountryVal, 'plan' => $selectedPlanKey, 'has_audio' => $hasAudioFilter ? 1 : null, 'sort' => $currentSort, 'view' => 'list'])) }}"
                       aria-label="Vista en lista"
                       class="inline-flex h-8 w-8 items-center justify-center rounded border transition-colors {{ $currentView === 'list' ? 'border-[#c32720] bg-[#c32720] text-white' : 'border-white/15 bg-white/5 text-gray-300 hover:text-white' }}">
                        <svg class="h-4 w-4" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true">
                            <path fill-rule="evenodd" d="M2.5 3.5a.5.5 0 010-1h11a.5.5 0 010 1h-11zm0 5a.5.5 0 010-1h11a.5.5 0 010 1h-11zm0 5a.5.5 0 010-1h11a.5.5 0 010 1h-11z"/>
                        </svg>
                    </a>
                </div>
            </div>

            {{-- Mosaico por columnas (4 de igual ancho en escritorio, alturas naturales) o Vista de Lista --}}
            <div @if ($currentView === 'grid') data-muro-mosaic @endif class="{{ $currentView === 'list' ? 'space-y-4' : 'muro-mosaic-grid grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-x-5 items-start' }}">
                @forelse ($talents as $talent)
                    @php
                        $tracks = $talent->media
                            ? $talent->media->where('type', 'mp3')->filter(fn ($m) => ! empty($m->url))->take(3)->values()
                            : collect();
                        $latestTrack = $tracks->first();
                        $hasDemoTrackWithoutUrl = $isDemo && ! $latestTrack && $talent->media && $talent->media->where('type', 'mp3')->isNotEmpty();

                        $planKey = strtolower((string) ($talent->plan ?? 'free'));
                        $theme = $planThemes[$planKey] ?? $planThemes['free'];

                        $socials = array_filter([
                            'instagram' => $talent->instagram_url,
                            'spotify'   => $talent->spotify_url,
                            'youtube'   => $talent->youtube_url,
                            'tiktok'    => $talent->tiktok_url,
                            'website'   => $talent->website_url,
                        ]);

                        $cardBio = trim((string) ($talent->bio ?? ''));
                        $cardCountry = trim((string) ($talent->country ?? ''));
                    @endphp

                    <article
                        @if ($currentView === 'grid') tabindex="0" aria-labelledby="muro-card-title-{{ $loop->index }}" @endif
                        class="{{ $currentView === 'grid' ? 'muro-mosaic-item muro-card focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#c32720] ' : '' }}sevenrock-card-motion group relative flex {{ $currentView === 'list' ? 'flex-col sm:flex-row' : 'flex-col' }} overflow-hidden rounded-xl border {{ $theme['border'] }} bg-[#121216] shadow-xl transition-colors duration-200">
                        {{-- Fotografía con altura natural en mosaico y efecto de desplazamiento/inclinación interno --}}
                        <div class="sevenrock-card-motion-frame relative {{ $currentView === 'list' ? 'aspect-[16/10] sm:w-64 sm:shrink-0' : 'w-full' }} bg-[#0d0d10]">
                            {{-- Reseña revelada al desplazarse la imagen (sin repetir el país, que siempre está visible abajo) --}}
                            @if ($cardBio !== '')
                                <div class="sevenrock-card-motion-reveal {{ $currentView === 'grid' ? 'muro-card-reveal' : 'sevenrock-card-motion-reveal--has-badge' }}" aria-hidden="true">
                                    <p class="{{ $currentView === 'grid' ? 'muro-card-reveal-text' : 'sevenrock-card-motion-reveal-text' }}">{{ $cardBio }}</p>
                                </div>
                            @endif

                            @if ($talent->logoUrl())
                                <img
                                    src="{{ $talent->logoUrl() }}"
                                    alt="{{ $talent->band_name }}"
                                    loading="lazy"
                                    decoding="async"
                                    class="sevenrock-card-motion-media block w-full {{ $currentView === 'list' ? 'h-full object-cover' : 'h-auto max-h-[340px] object-cover' }}"
                                >
                            @else
                                <div class="sevenrock-card-motion-media flex {{ $currentView === 'list' ? 'h-full' : 'h-36' }} w-full items-center justify-center bg-[#101012] text-gray-500">
                                    <span class="font-display text-2xl tracking-widest">7RR</span>
                                </div>
                            @endif

                            {{-- Badges superiores --}}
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

                            {{-- Integración degradada entre la foto y el cuerpo oscuro de la tarjeta --}}
                            <div class="pointer-events-none absolute inset-x-0 bottom-0 z-10 h-14 bg-gradient-to-t from-[#121216] via-[#121216]/55 to-transparent"></div>
                        </div>

                        {{-- Cuerpo de la tarjeta (altura natural ajustada a su contenido real, sin huecos artificiales) --}}
                        <div class="relative z-10 flex min-w-0 {{ $currentView === 'list' ? 'flex-1 justify-between py-3.5 px-4' : 'flex-col gap-3 px-4 pb-4 pt-2' }}">
                            <div>
                                <h3 id="muro-card-title-{{ $loop->index }}" class="font-display text-[17px] leading-snug font-bold uppercase tracking-[0.04em] text-white {{ $theme['hoverText'] }} transition-colors line-clamp-2">
                                    {{ $talent->band_name }}
                                </h3>
                                @if ($cardCountry !== '')
                                    <p class="mt-0.5 flex items-center gap-1.5 text-[11px] text-gray-400">
                                        <svg class="h-3.5 w-3.5 shrink-0 text-[#c32720]" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a2 2 0 01-2.828 0l-4.243-4.243a8 8 0 1111.314 0z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                                        </svg>
                                        <span>{{ $cardCountry }}</span>
                                    </p>
                                @endif
                                @if ($cardBio !== '')
                                    {{-- Reseña estática: visible en móvil, sin hover o con movimiento reducido; en escritorio con ratón queda solo para lectores de pantalla --}}
                                    <p class="muro-card-bio-static mt-2 text-xs leading-relaxed text-gray-300 line-clamp-4">
                                        {{ $cardBio }}
                                    </p>
                                @endif
                            </div>

                            <div class="{{ $currentView === 'list' ? 'mt-4' : '' }} space-y-2.5">
                                {{-- Reproductor compacto independiente (sin anidar en otro enlace) --}}
                                @if ($latestTrack)
                                    <div class="rounded-lg border border-white/10 bg-black/50 p-2.5" data-muro-audio-box>
                                        <div class="flex items-center gap-2.5">
                                            <button type="button" data-muro-play data-src="{{ $latestTrack->url }}" aria-label="Reproducir adelanto de {{ $talent->band_name }}" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-white text-black hover:bg-[#c32720] hover:text-white transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#c32720]">
                                                <span data-play-icon aria-hidden="true" class="text-[11px] leading-none">▶</span>
                                            </button>
                                            <div class="min-w-0 flex-1">
                                                <div class="flex items-center justify-between gap-1.5">
                                                    <span class="truncate text-[10px] font-medium text-gray-300">{{ $latestTrack->title ?: $latestTrack->filename }}</span>
                                                    @if ($isDemo)
                                                        <span class="shrink-0 text-[9px] uppercase tracking-wider text-amber-300">Demo</span>
                                                    @endif
                                                </div>
                                                <input type="range" min="0" max="100" value="0" data-muro-seek aria-label="Progreso de audio de {{ $talent->band_name }}" class="lucille-range-slider mt-1.5 w-full">
                                                <div class="mt-1 flex items-center justify-between font-mono text-[9px] text-gray-400">
                                                    <span data-muro-current>0:00</span>
                                                    <span data-muro-duration>--:--</span>
                                                </div>
                                            </div>
                                        </div>
                                        <audio preload="metadata" class="hidden"></audio>
                                    </div>
                                @elseif ($hasDemoTrackWithoutUrl)
                                    <div class="rounded-lg border border-white/10 bg-black/45 p-2.5 text-[11px] text-gray-400 flex items-center justify-between">
                                        <span>▶ Adelanto de demostración</span>
                                        <span class="text-[10px] text-amber-300">Demo</span>
                                    </div>
                                @endif

                                {{-- Métrica fiel + Iconos reconocibles de redes sociales --}}
                                <div class="flex items-center justify-between gap-2 text-[11px] text-gray-400">
                                    <span title="Visitas al perfil y reacciones">{{ $talent->interacts }} interacciones</span>

                                    @if (! empty($socials))
                                        <div class="flex items-center gap-1.5">
                                            @foreach ($socials as $network => $socialUrl)
                                                @php
                                                    $meta = $socialMeta[$network] ?? ['label' => ucfirst($network), 'color' => 'hover:border-[#c32720] hover:text-white'];
                                                    $isDemoLink = $isDemo || str_starts_with((string) $socialUrl, '#demo');
                                                @endphp
                                                @if ($isDemoLink)
                                                    <button
                                                        type="button"
                                                        disabled
                                                        title="{{ $meta['label'] }} de demostración (enlace no activo)"
                                                        aria-label="{{ $meta['label'] }} de demostración de {{ $talent->band_name }}"
                                                        class="inline-flex h-7 w-7 items-center justify-center rounded-md border border-white/15 bg-white/5 text-gray-300 opacity-85 cursor-default"
                                                    >
                                                        @include('talentos.public.partials.social-icon', ['network' => $network])
                                                    </button>
                                                @else
                                                    <a
                                                        href="{{ $socialUrl }}"
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        title="{{ $meta['label'] }} de {{ $talent->band_name }}"
                                                        aria-label="{{ $meta['label'] }} de {{ $talent->band_name }}"
                                                        class="inline-flex h-7 w-7 items-center justify-center rounded-md border border-white/15 bg-white/5 text-gray-300 {{ $meta['color'] }} transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white"
                                                    >
                                                        @include('talentos.public.partials.social-icon', ['network' => $network])
                                                    </a>
                                                @endif
                                            @endforeach
                                        </div>
                                    @endif
                                </div>

                                {{-- Botón principal --}}
                                @if ($isDemo)
                                    <button type="button" disabled aria-label="Vista previa de demostración para {{ $talent->band_name }}" class="w-full rounded-md border border-white/15 bg-white/5 py-2 font-display text-xs uppercase tracking-[0.16em] text-gray-300 cursor-not-allowed">
                                        Vista previa (Demo)
                                    </button>
                                @else
                                    <a href="{{ route('talents.show', ['bandName' => $talent->band_name]) }}" aria-label="Ver perfil de {{ $talent->band_name }}" class="block w-full rounded-md border {{ $theme['btn'] }} py-2 text-center font-display text-xs font-semibold uppercase tracking-[0.16em] transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white">
                                        Ver perfil
                                    </a>
                                @endif
                            </div>
                        </div>
                    </article>
                @empty
                    <div class="col-span-full rounded-xl border border-white/10 bg-[#141418] p-10 text-center">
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

            {{-- Paginación / Cargar más bandas --}}
            @if ($talents->hasPages())
                <div class="mt-10 flex flex-col items-center gap-5">
                    @if ($talents->hasMorePages())
                        <a href="{{ $talents->nextPageUrl() }}" class="inline-flex items-center gap-2 rounded-lg border border-white/20 bg-[#15151a] hover:border-[#c32720] hover:bg-[#c32720] px-8 py-3 font-display text-xs font-bold uppercase tracking-[0.18em] text-white transition-colors">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                            </svg>
                            Cargar más bandas
                        </a>
                    @endif
                    <div class="w-full">
                        {{ $talents->links() }}
                    </div>
                </div>
            @elseif ($isDemo)
                <div class="mt-10 flex justify-center">
                    <span class="inline-flex items-center gap-2 rounded-lg border border-white/15 bg-[#15151a] px-6 py-2.5 font-display text-[11px] uppercase tracking-[0.16em] text-gray-400">
                        Mostrando {{ $talents->count() }} bandas de demostración
                    </span>
                </div>
            @endif
        </section>

        {{-- ═══════════ CIERRE CON BORDE DE PAPEL RASGADO + INVITACIÓN A REGISTRAR BANDA ═══════════ --}}
        <section class="relative bg-[#09090c] pt-10 pb-14 overflow-hidden">
            {{-- Borde superior de papel rasgado (transición orgánica desde #121215 hacia #09090c) --}}
            <div class="pointer-events-none absolute inset-x-0 top-0 -translate-y-[1px] z-20 leading-none" aria-hidden="true">
                <svg class="block w-full h-8 sm:h-10" viewBox="0 0 1440 48" preserveAspectRatio="none">
                    <path d="M0,0 L1440,0 L1440,14 L1404,24 L1370,12 L1334,34 L1292,16 L1254,30 L1212,11 L1168,36 L1124,18 L1082,29 L1038,12 L994,35 L950,15 L908,28 L864,13 L820,37 L776,17 L732,31 L688,12 L644,34 L600,15 L556,29 L512,11 L468,36 L424,18 L380,30 L336,13 L292,35 L248,16 L204,29 L160,12 L116,34 L72,17 L34,28 L0,15 Z" fill="#121215"/>
                    <path d="M0,16 L34,29 L72,18 L116,35 L160,13 L204,30 L248,17 L292,36 L336,14 L380,31 L424,19 L468,37 L512,12 L556,30 L600,16 L644,35 L688,13 L732,32 L776,18 L820,38 L864,14 L908,29 L950,16 L994,36 L1038,13 L1082,30 L1124,19 L1168,37 L1212,12 L1254,31 L1292,17 L1334,35 L1370,13 L1404,25 L1440,15" fill="none" stroke="rgba(235,230,224,0.22)" stroke-width="2.2"/>
                    <path d="M0,18 L34,31 L72,20 L116,37 L160,15 L204,32 L248,19 L292,38 L336,16 L380,33 L424,21 L468,39 L512,14 L556,32 L600,18 L644,37 L688,15 L732,34 L776,20 L820,40 L864,16 L908,31 L950,18 L994,38 L1038,15 L1082,32 L1124,21 L1168,39 L1212,14 L1254,33 L1292,19 L1334,37 L1370,15 L1404,27 L1440,17" fill="none" stroke="rgba(195,39,32,0.52)" stroke-width="1.4"/>
                </svg>
            </div>

            {{-- Fondo coherente con la textura carbón original de Lucille y acento rojo rock --}}
            <div class="pointer-events-none absolute inset-0 bg-cover bg-center opacity-25 mix-blend-luminosity" style="background-image: -webkit-image-set(url('{{ asset('assets/lucille/dark-background.webp') }}') 1x, url('{{ asset('assets/lucille/dark-background.jpg') }}') 1x); background-image: image-set(url('{{ asset('assets/lucille/dark-background.webp') }}') type('image/webp'), url('{{ asset('assets/lucille/dark-background.jpg') }}') type('image/jpeg'));"></div>
            <div class="pointer-events-none absolute inset-0 bg-[linear-gradient(90deg,rgba(9,9,12,0.88)_0%,rgba(14,10,12,0.94)_52%,rgba(28,8,10,0.95)_100%)]"></div>
            <div class="pointer-events-none absolute inset-0 bg-[radial-gradient(circle_at_82%_55%,rgba(195,39,32,0.24),transparent_48%)]"></div>

            <div class="relative z-10 mx-auto max-w-[1220px] px-4 sm:px-6 pt-6">
                <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-6 rounded-xl border border-white/10 bg-black/45 p-6 sm:p-9 backdrop-blur-xs shadow-2xl">
                    <div class="max-w-xl">
                        <span class="font-display text-[11px] font-bold uppercase tracking-[0.24em] text-[#ff5b52]">
                            Seven Rock Radio · Escena Independiente
                        </span>
                        <h2 class="mt-1 font-display text-3xl sm:text-4xl font-bold uppercase tracking-[0.05em] text-white">
                            ¿Tienes una banda?
                        </h2>
                        <p class="mt-2 text-xs sm:text-sm uppercase tracking-[0.11em] text-gray-300 leading-relaxed">
                            Súbela al Muro del Rock, muestra tu música aprobada y llega a más oyentes de Seven Rock Radio.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-3 shrink-0">
                        <a href="{{ route('talents.register') }}" class="inline-flex items-center justify-center gap-2 rounded-lg bg-[#c32720] hover:bg-[#a9201a] px-7 py-3.5 font-display text-xs font-bold uppercase tracking-[0.18em] text-white shadow-xl shadow-[#c32720]/25 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white">
                            Subir mi banda <span aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </div>
            </div>
        </section>
        </div>
    </div>

    @push('scripts')
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        @if ($currentView === 'grid')
        // Mosaico por columnas con alturas naturales (exclusivo de #el-muro en vista cuadrícula)
        const mosaic = document.querySelector('[data-muro-mosaic]');
        if (mosaic) {
            const GAP_PX = 20;
            let lastWidth = window.innerWidth;

            const applyMosaicSpans = () => {
                const items = mosaic.querySelectorAll(':scope > .muro-mosaic-item');
                if (!items.length) return;

                mosaic.classList.remove('is-mosaic-ready');
                items.forEach((item) => { item.style.gridRowEnd = ''; });

                if (window.innerWidth < 640) {
                    return;
                }

                const spans = Array.from(items).map((item) => {
                    const naturalHeight = item.getBoundingClientRect().height;
                    return Math.ceil(naturalHeight + GAP_PX);
                });

                items.forEach((item, idx) => {
                    item.style.gridRowEnd = `span ${spans[idx]}`;
                });
                mosaic.classList.add('is-mosaic-ready');
            };

            applyMosaicSpans();

            mosaic.querySelectorAll('img').forEach((img) => {
                if (!img.complete) {
                    img.addEventListener('load', applyMosaicSpans, { once: true });
                    img.addEventListener('error', applyMosaicSpans, { once: true });
                }
            });

            window.addEventListener('load', applyMosaicSpans, { once: true });
            window.addEventListener('resize', () => {
                if (window.innerWidth !== lastWidth) {
                    lastWidth = window.innerWidth;
                    applyMosaicSpans();
                }
            });
        }
        @endif

        let activeAudio = null;
        let activeBtn = null;

        const formatTime = (sec) => {
            if (!Number.isFinite(sec) || sec < 0) return '0:00';
            const m = Math.floor(sec / 60);
            const s = Math.floor(sec % 60);
            return `${m}:${String(s).padStart(2, '0')}`;
        };

        const resetActiveButton = () => {
            if (!activeBtn) return;
            const icon = activeBtn.querySelector('[data-play-icon], [data-quick-icon]');
            if (icon) icon.textContent = '▶';
        };

        document.addEventListener('click', (e) => {
            const playBtn = e.target.closest('[data-muro-play]');
            if (playBtn) {
                const box = playBtn.closest('[data-muro-audio-box]');
                const audio = box?.querySelector('audio');
                const seek = box?.querySelector('[data-muro-seek]');
                const icon = playBtn.querySelector('[data-play-icon]');
                const currentEl = box?.querySelector('[data-muro-current]');
                const durationEl = box?.querySelector('[data-muro-duration]');
                if (!audio || !playBtn.dataset.src) return;

                if (activeAudio && activeAudio !== audio) {
                    activeAudio.pause();
                    resetActiveButton();
                }

                if (!audio.src) {
                    audio.src = playBtn.dataset.src;
                }

                if (!audio.dataset.boundSeek) {
                    audio.dataset.boundSeek = '1';
                    audio.addEventListener('loadedmetadata', () => {
                        if (durationEl && audio.duration) {
                            durationEl.textContent = formatTime(audio.duration);
                        }
                    });
                    audio.addEventListener('timeupdate', () => {
                        if (currentEl) currentEl.textContent = formatTime(audio.currentTime);
                        if (seek && audio.duration) {
                            seek.value = Math.round((audio.currentTime / audio.duration) * 100);
                        }
                    });
                    audio.addEventListener('ended', () => {
                        if (icon) icon.textContent = '▶';
                        if (seek) seek.value = 0;
                        if (currentEl) currentEl.textContent = '0:00';
                    });
                    if (seek) {
                        seek.addEventListener('input', () => {
                            if (audio.duration) {
                                audio.currentTime = (seek.value / 100) * audio.duration;
                            }
                        });
                    }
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
                return;
            }

            const quickBtn = e.target.closest('[data-quick-audio]');
            if (quickBtn && quickBtn.dataset.quickAudio) {
                const icon = quickBtn.querySelector('[data-quick-icon]');
                if (activeAudio && activeBtn === quickBtn && !activeAudio.paused) {
                    activeAudio.pause();
                    if (icon) icon.textContent = '▶';
                    return;
                }
                if (activeAudio) {
                    activeAudio.pause();
                    resetActiveButton();
                }
                const quickAudio = new Audio(quickBtn.dataset.quickAudio);
                quickAudio.addEventListener('ended', () => {
                    if (icon) icon.textContent = '▶';
                });
                quickAudio.play().then(() => {
                    if (icon) icon.textContent = '❚❚';
                    activeAudio = quickAudio;
                    activeBtn = quickBtn;
                }).catch(() => {});
            }
        });
    });
    </script>
    @endpush
</x-layouts.site>
