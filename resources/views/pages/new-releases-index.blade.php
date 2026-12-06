<x-layouts.site 
    title="Seven Rock Radio - Lanzamientos de Rock" 
    description="Explora todos los nuevos lanzamientos y canciones destacadas de bandas independientes y emergentes en la señal de Seven Rock Radio."
>
    <x-sections.page-heading
        title="Nuevos Lanzamientos"
        subtitle="Música fresca de la escena independiente"
        image="assets/lucille/guitar-1758005_1920.jpg"
        overlay="rgba(16,16,18,.85)"
    />

    @php
        $upcomingReleases = $upcomingReleases ?? collect();
        $unconfirmedReleases = $unconfirmedReleases ?? collect();
        $isFirstCatalogPage = ! method_exists($newReleases, 'onFirstPage') || $newReleases->onFirstPage();

        $catalogSections = [];
        if ($newReleases->isNotEmpty()) {
            $catalogSections[] = [
                'id' => 'catalogo-disponibles',
                'heading' => 'Lanzamientos recientes',
                'subtitle' => 'Ordenados por fecha real de lanzamiento',
                'items' => $newReleases,
                'paginated' => true,
            ];
        }
        if ($isFirstCatalogPage && $upcomingReleases->isNotEmpty()) {
            $catalogSections[] = [
                'id' => 'catalogo-proximos',
                'heading' => 'Próximos lanzamientos',
                'subtitle' => 'Estrenos anunciados pendientes de fecha de lanzamiento',
                'items' => $upcomingReleases,
                'paginated' => false,
            ];
        }
        if ($isFirstCatalogPage && $unconfirmedReleases->isNotEmpty()) {
            $catalogSections[] = [
                'id' => 'catalogo-sin-fecha',
                'heading' => 'Catálogo con fecha no confirmada',
                'subtitle' => 'Fichas publicadas pendientes de confirmación de fecha musical',
                'items' => $unconfirmedReleases,
                'paginated' => false,
            ];
        }
    @endphp

    <section class="py-16 bg-[#0c0c0e]">
        <div class="mx-auto max-w-[1200px] px-4 sm:px-6">
            @if (empty($catalogSections))
                <div class="border border-dashed border-white/10 rounded-[16px] py-16 text-center text-[#7b7b7b]">
                    <p class="text-sm">No hay lanzamientos publicados todavía. ¡Vuelve pronto!</p>
                </div>
            @else
                <div class="space-y-14">
                    @foreach ($catalogSections as $section)
                        <div id="{{ $section['id'] }}">
                            <div class="mb-6 flex flex-wrap items-baseline justify-between gap-2 border-b border-white/10 pb-3">
                                <h2 class="font-display text-xl sm:text-2xl uppercase tracking-[.1em] text-lucille-heading">{{ $section['heading'] }}</h2>
                                <p class="text-[11px] uppercase tracking-[.16em] text-gray-400">{{ $section['subtitle'] }}</p>
                            </div>

                            <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 items-stretch">
                                @foreach($section['items'] as $release)
                                    @php
                                        $releaseRevealText = \App\Models\Post::sanitizeExcerpt($release->description, null, 240);
                                        $cleanExcerptText = \App\Models\Post::sanitizeExcerpt($release->description, null, 150);
                                        $hasCover = filled($release->cover_image);
                                        $coverUrl = $hasCover ? \App\Support\PublicMediaUrl::normalizePublicUrl($release->cover_image) : null;
                                        $hasReleaseReveal = (bool) ($hasCover && $coverUrl && $releaseRevealText !== '');
                                        $isFutureMusicalRelease = $release->isUpcomingRelease();
                                        $releaseDateLabel = $release->formattedReleaseDate();
                                        $publishedDateLabel = $release->formattedPublishedDate();
                                        $spotifyUrl = $release->spotify_public_url;
                                        $youtubeUrl = $release->youtube_public_url;
                                        $officialUrl = $release->official_public_url;
                                    @endphp
                                    <article class="home-news-card {{ $hasReleaseReveal ? 'home-news-card--has-reveal' : '' }} sevenrock-card-motion border border-[#2b2b2b] bg-[rgba(16,16,18,.8)] p-4 flex min-w-0 flex-col justify-between transition-colors duration-300 hover:border-[#c32720]/40 group rounded-[12px] shadow-lg">
                                        <div class="min-w-0">
                                            <!-- Portada -->
                                            <div class="sevenrock-card-motion-frame relative aspect-square overflow-hidden border border-[#2b2b2b] bg-[#111] rounded-[8px]">
                                                @if ($hasCover && $coverUrl)
                                                    <div class="sevenrock-card-motion-reveal" aria-hidden="true">
                                                        <span class="sevenrock-card-motion-reveal-label">{{ $release->artist_name }}</span>
                                                        <p class="sevenrock-card-motion-reveal-text">{{ $releaseRevealText !== '' ? $releaseRevealText : ($release->title . ' — Nuevo lanzamiento en Seven Rock Radio.') }}</p>
                                                    </div>
                                                    <a href="{{ route('new-releases.single', $release->slug) }}" class="relative z-[2] block h-full w-full" aria-label="Ver detalles de {{ $release->title }} de {{ $release->artist_name }}">
                                                        <img src="{{ $coverUrl }}" alt="{{ $release->title }} — {{ $release->artist_name }}" class="sevenrock-card-motion-media h-full w-full object-cover" loading="lazy" decoding="async"
                                                             onerror="this.style.display='none'; this.nextElementSibling.classList.remove('hidden'); this.nextElementSibling.classList.add('flex');">
                                                        <div class="hidden h-full w-full flex-col items-center justify-center p-4 bg-[#121215] text-center">
                                                            <span class="text-[9px] font-semibold uppercase tracking-[.22em] text-amber-400">Imagen no disponible</span>
                                                            <span class="mt-2 font-display text-sm uppercase tracking-wider text-lucille-heading line-clamp-2 break-words">{{ $release->title }}</span>
                                                        </div>
                                                    </a>
                                                @else
                                                    <a href="{{ route('new-releases.single', $release->slug) }}" class="relative z-[2] flex h-full w-full flex-col items-center justify-center p-4 bg-[radial-gradient(circle_at_center,rgba(195,39,32,0.14),rgba(16,16,18,0.98))] text-center" aria-label="Ver detalles de {{ $release->title }} de {{ $release->artist_name }}">
                                                        <span class="text-[9px] font-semibold uppercase tracking-[.22em] text-gray-400">Sin portada registrada</span>
                                                        <span class="mt-1.5 font-display text-sm uppercase tracking-wider text-lucille-heading line-clamp-2 break-words">{{ $release->title }}</span>
                                                        <span class="mt-1 text-[10px] uppercase tracking-[.16em] text-gray-400 line-clamp-1">{{ $release->artist_name }}</span>
                                                    </a>
                                                @endif

                                                @if($youtubeUrl)
                                                    <a href="{{ $youtubeUrl }}" target="_blank" rel="noreferrer" aria-label="Ver {{ $release->title }} en YouTube" class="absolute right-2.5 bottom-2.5 z-20 inline-flex items-center gap-1 rounded-full border border-white/15 bg-black/80 px-2.5 py-1 text-[10px] font-display uppercase tracking-wider text-white hover:border-[#c32720] hover:bg-[#c32720] transition-colors">
                                                        <svg class="h-3.5 w-3.5 text-[#ff3b30] group-hover:text-white" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path d="M23.498 6.163a3.003 3.003 0 00-2.11-2.11C19.517 3.545 12 3.545 12 3.545s-7.517 0-9.388.508a3.003 3.003 0 00-2.11 2.11C0 8.033 0 12 0 12s0 3.967.502 5.837a3.003 3.003 0 002.11 2.11c1.871.508 9.388.508 9.388.508s7.517 0 9.388-.508a3.003 3.003 0 002.11-2.11C24 15.967 24 12 24 12s0-3.967-.502-5.837zM9.545 15.568V8.432L15.818 12l-6.273 3.568z"/>
                                                        </svg>
                                                        <span>Video</span>
                                                    </a>
                                                @endif
                                            </div>

                                            <!-- Meta -->
                                            <h3 class="mt-4 font-display text-[16px] uppercase tracking-[.08em] text-[#dcdcdc] line-clamp-2 min-h-[2.7rem] break-words group-hover:text-[#c32720] transition-colors">
                                                <a href="{{ route('new-releases.single', $release->slug) }}" class="hover:underline focus:outline-none">{{ $release->title }}</a>
                                            </h3>
                                            <p class="text-[12px] uppercase tracking-[.18em] text-[#c32720] line-clamp-1 mt-1 break-words">{{ $release->artist_name }}</p>

                                            <div class="mt-2 space-y-0.5 text-[10px] uppercase tracking-[.08em]">
                                                @if ($isFutureMusicalRelease)
                                                    <span class="mb-1 inline-flex items-center rounded border border-amber-500/40 bg-amber-500/15 px-1.5 py-0.5 text-[9px] font-semibold text-amber-300">
                                                        Próximo lanzamiento
                                                    </span>
                                                @endif
                                                @if($releaseDateLabel)
                                                    <p class="text-lucille-heading font-semibold">
                                                        <span class="text-gray-400 font-normal">{{ $isFutureMusicalRelease ? 'Lanzamiento previsto:' : 'Lanzamiento:' }}</span>
                                                        {{ $releaseDateLabel }}
                                                    </p>
                                                @else
                                                    <p class="text-amber-300 font-semibold">Fecha no confirmada</p>
                                                @endif
                                                @if($publishedDateLabel)
                                                    <p class="text-gray-400"><span class="text-gray-500">Publicado en Seven Rock Radio:</span> {{ $publishedDateLabel }}</p>
                                                @endif
                                            </div>

                                            @if($cleanExcerptText !== '')
                                                <p class="home-news-card-excerpt-static mt-3 text-xs leading-5 text-[#7b7b7b] line-clamp-3 select-text break-words">{{ $cleanExcerptText }}</p>
                                            @endif
                                        </div>

                                        <div class="mt-auto pt-4">
                                            <!-- Audio Player -->
                                            @if(filled($release->audio_url))
                                                <div class="mb-3 border-t border-[#222] pt-3">
                                                    <audio src="{{ $release->audio_url }}" controls class="w-full h-8 accent-[#c32720] dark-audio" controlsList="nodownload"></audio>
                                                </div>
                                            @endif

                                            <!-- Action Links -->
                                            <div class="flex items-center justify-between gap-2 border-t border-[#222] pt-3">
                                                <div class="flex items-center gap-3">
                                                    <x-release-social-links :release="$release" />
                                                    @if($spotifyUrl)
                                                        <a href="{{ $spotifyUrl }}" target="_blank" rel="noreferrer" class="text-[#1DB954] hover:scale-110 transition-transform" title="Escuchar en Spotify" aria-label="Escuchar {{ $release->title }} en Spotify">
                                                            <svg class="h-5 w-5" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                                <path d="M12 0C5.4 0 0 5.4 0 12s5.4 12 12 12 12-5.4 12-12S18.66 0 12 0zm5.521 17.34c-.24.359-.66.48-1.02.24-2.82-1.74-6.36-2.129-10.56-1.17-.419.09-.81-.179-.9-.6-.09-.42.18-.81.6-.9 4.62-1.051 8.58-.6 11.76 1.348.36.24.48.66.24 1.022zm1.44-3.3c-.3.42-.84.6-1.26.3-3.24-1.98-8.16-2.58-12-1.38-.479.12-.99-.12-1.11-.6-.12-.48.12-.99.6-1.11 4.38-1.32 9.78-.6 13.5 1.68.42.24.6.78.27 1.2zm.12-3.36C15.24 8.4 8.82 8.16 5.16 9.3c-.6.18-1.26-.18-1.44-.78-.18-.6.18-1.26.78-1.44 4.26-1.29 11.34-1.02 15.84 1.65.54.3.72 1.02.42 1.56-.3.48-1.02.72-1.56.42z"/>
                                                            </svg>
                                                        </a>
                                                    @endif
                                                    @if($youtubeUrl)
                                                        <a href="{{ $youtubeUrl }}" target="_blank" rel="noreferrer" class="text-[#FF0000] hover:scale-110 transition-transform" title="Ver en YouTube" aria-label="Ver {{ $release->title }} en YouTube">
                                                            <svg class="h-5 w-5" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                                <path d="M23.498 6.163a3.003 3.003 0 00-2.11-2.11C19.517 3.545 12 3.545 12 3.545s-7.517 0-9.388.508a3.003 3.003 0 00-2.11 2.11C0 8.033 0 12 0 12s0 3.967.502 5.837a3.003 3.003 0 002.11 2.11c1.871.508 9.388.508 9.388.508s7.517 0 9.388-.508a3.003 3.003 0 002.11-2.11C24 15.967 24 12 24 12s0-3.967-.502-5.837zM9.545 15.568V8.432L15.818 12l-6.273 3.568z"/>
                                                            </svg>
                                                        </a>
                                                    @endif
                                                    @if($officialUrl)
                                                        <a href="{{ $officialUrl }}" target="_blank" rel="noreferrer" class="text-lucille-heading hover:text-lucille-accent transition-colors" title="Enlace oficial" aria-label="Enlace oficial de {{ $release->title }}">
                                                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1" />
                                                            </svg>
                                                        </a>
                                                    @endif
                                                </div>
                                                <a href="{{ route('new-releases.single', $release->slug) }}" class="text-[11px] uppercase tracking-[.18em] text-[#dcdcdc] hover:text-[#c32720] transition-colors">Ver Detalles &rarr;</a>
                                            </div>
                                        </div>
                                    </article>
                                @endforeach
                            </div>

                            @if($section['paginated'] && method_exists($newReleases, 'links'))
                                <div class="mt-10 font-mono text-xs text-[#7b7b7b]">
                                    {{ $newReleases->links() }}
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </section>
</x-layouts.site>
