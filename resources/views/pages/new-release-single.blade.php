@php
    $shareUrl = request()->fullUrl();
    $shareTitle = trim((string) ($newRelease->title . ' - ' . $newRelease->artist_name));
    $twitterShareUrl = 'https://twitter.com/intent/tweet?text=' . rawurlencode($shareTitle) . '&url=' . rawurlencode($shareUrl);
    $facebookShareUrl = 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode($shareUrl);
    $isUpcoming = $newRelease->isUpcomingRelease();
    $releaseDateLabel = $newRelease->formattedReleaseDate();
    $announcedDateLabel = $newRelease->formattedAnnouncedDate();
    $publishedDateLabel = $newRelease->formattedPublishedDate();
    $spotifyUrl = $newRelease->spotify_public_url;
    $youtubeUrl = $newRelease->youtube_public_url;
    $officialUrl = $newRelease->official_public_url;
    $reviewEs = $newRelease->publicReviewEs();
    $reviewEn = $newRelease->publicReviewEn();
    $hasEs = $reviewEs !== '';
    $hasEn = $reviewEn !== '';
    $isBilingualReview = $hasEs && $hasEn;
    $hasValidCover = $newRelease->hasValidCoverImage();
    $coverUrl = $hasValidCover ? \App\Support\PublicMediaUrl::normalizePublicUrl($newRelease->cover_image) : null;
    $youtubeEmbedUrl = $newRelease->youtube_embed_url;
    $metaDescription = $newRelease->publicExcerpt(null, 150) ?: 'Nuevo lanzamiento en Seven Rock Radio';
@endphp

<x-layouts.site 
    title="Seven Rock Radio - {{ $newRelease->title }} de {{ $newRelease->artist_name }}"
    :og-image="$newRelease->publicOgImageUrl()"
    :description="$metaDescription"
>
    <section class="lucille-event-single-shell">
        <div class="mx-auto max-w-[1200px] px-6 pt-6">
            <div class="border border-[#2b2b2b] bg-[rgba(16,16,18,.62)] px-6 py-8 text-center md:px-10 md:py-10">
                <div class="mb-4 flex flex-wrap justify-center gap-2 text-[11px] uppercase tracking-[.18em] text-[#7b7b7b]">
                    @if($isUpcoming)
                        <span class="border border-amber-500/40 bg-amber-500/15 px-3 py-1 text-amber-300 font-semibold">Próximo lanzamiento</span>
                    @else
                        <span class="border border-[#2b2b2b] bg-[rgba(255,255,255,.02)] px-3 py-1 text-[#bcbcbc]">Nuevo Lanzamiento</span>
                    @endif
                </div>

                <h1 class="font-display text-4xl uppercase tracking-[.12em] text-[#dcdcdc] md:text-[3.5rem] break-words">{{ $newRelease->title }}</h1>
                <p class="mt-3 text-[11px] uppercase tracking-[.36em] text-[#c32720] font-semibold">{{ $newRelease->artist_name }}</p>
                
                <div class="mt-5 flex flex-wrap justify-center gap-3 text-[12px] uppercase tracking-[.18em] text-[#dcdcdc]">
                    @if($releaseDateLabel)
                        <span class="border border-[#2b2b2b] px-4 py-2">{{ $isUpcoming ? 'Lanzamiento previsto:' : 'Lanzamiento:' }} {{ $releaseDateLabel }}</span>
                    @else
                        <span class="border border-amber-500/40 bg-amber-500/10 px-4 py-2 text-amber-300">Fecha no confirmada</span>
                    @endif
                </div>
                @if($publishedDateLabel)
                    <p class="mt-3 text-[11px] uppercase tracking-[.14em] text-[#7b7b7b]">
                        Publicado en Seven Rock Radio: {{ $publishedDateLabel }}
                    </p>
                @endif
            </div>

            <div class="mt-7 grid gap-8 lg:grid-cols-[minmax(0,.92fr)_minmax(400px,540px)]">
                <!-- Columna Izquierda: Detalles, Audio y Reseña -->
                <div class="border border-[#2b2b2b] bg-[rgba(16,16,18,.7)] p-5 md:p-7 flex flex-col justify-between">
                    <div>
                        <div class="grid gap-4 md:grid-cols-2">
                            <div class="lucille-event-detail-entry mb-0">
                                <span class="text-xs uppercase tracking-wider text-[#555] block">Artista</span>
                                <span class="text-white text-sm font-semibold">{{ $newRelease->artist_name }}</span>
                            </div>
                            
                            @if($newRelease->radioArtist)
                                <div class="lucille-event-detail-entry mb-0">
                                    <span class="text-xs uppercase tracking-wider text-[#555] block">Perfil de Banda</span>
                                    <span class="text-white text-sm font-semibold">{{ $newRelease->radioArtist->name }}</span>
                                </div>
                            @endif
                            
                            @if($newRelease->radioArtist && $newRelease->radioArtist->agency)
                                <div class="lucille-event-detail-entry mb-0">
                                    <span class="text-xs uppercase tracking-wider text-[#555] block">Representante</span>
                                    <span class="text-white text-sm font-semibold">
                                        <a href="{{ route('agency.public-profile', $newRelease->radioArtist->agency->slug) }}" class="hover:text-[var(--lucille-accent)] transition-colors underline">
                                            {{ $newRelease->radioArtist->agency->name }}
                                        </a>
                                    </span>
                                </div>
                            @endif

                            <div class="lucille-event-detail-entry mb-0">
                                <span class="text-xs uppercase tracking-wider text-[#555] block">{{ $isUpcoming ? 'Lanzamiento previsto' : 'Fecha de lanzamiento' }}</span>
                                <span class="text-white text-sm">{{ $releaseDateLabel ?? 'Fecha no confirmada' }}</span>
                            </div>

                            @if($announcedDateLabel)
                                <div class="lucille-event-detail-entry mb-0">
                                    <span class="text-xs uppercase tracking-wider text-[#555] block">Anunciado</span>
                                    <span class="text-white text-sm">{{ $announcedDateLabel }}</span>
                                </div>
                            @endif

                            @if($publishedDateLabel)
                                <div class="lucille-event-detail-entry mb-0">
                                    <span class="text-xs uppercase tracking-wider text-[#555] block">Publicado en Seven Rock Radio</span>
                                    <span class="text-gray-300 text-sm">{{ $publishedDateLabel }}</span>
                                </div>
                            @endif
                        </div>

                        <!-- Audio Player -->
                        @if(filled($newRelease->audio_url))
                            <div class="mt-6 border-t border-[#222] pt-6">
                                <span class="text-xs uppercase tracking-wider text-[#7b7b7b] block mb-2">Escuchar Pista de Audio</span>
                                <audio src="{{ $newRelease->audio_url }}" controls class="w-full h-10 accent-[#c32720] dark-audio" controlsList="nodownload"></audio>
                            </div>
                        @endif

                        <!-- Reseña / Contenido -->
                        <div class="mt-6 border-t border-[#222] pt-6" @if($isBilingualReview) x-data="{ lang: 'es', select(next) { this.lang = next; this.$nextTick(() => this.$refs['tab_' + next]?.focus()); } }" @endif>
                            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                                <span class="text-xs uppercase tracking-wider text-[#7b7b7b] block">Reseña del Lanzamiento</span>

                                @if($isBilingualReview)
                                    <div
                                        role="tablist"
                                        aria-label="Idioma de la reseña"
                                        class="inline-flex items-center gap-1 rounded border border-white/15 bg-black/40 p-0.5"
                                    >
                                        <button
                                            type="button"
                                            id="release-review-tab-es"
                                            x-ref="tab_es"
                                            role="tab"
                                            aria-controls="release-review-panel-es"
                                            :aria-selected="lang === 'es' ? 'true' : 'false'"
                                            :tabindex="lang === 'es' ? 0 : -1"
                                            @click="lang = 'es'"
                                            @keydown.arrow-right.prevent="select('en')"
                                            @keydown.arrow-left.prevent="select('en')"
                                            @keydown.home.prevent="select('es')"
                                            @keydown.end.prevent="select('en')"
                                            :class="lang === 'es' ? 'bg-lucille-accent text-primary-content border-lucille-accent' : 'bg-transparent text-lucille-heading/80 border-transparent hover:text-primary-content hover:bg-white/5'"
                                            class="cursor-pointer rounded-sm border px-2.5 py-1 text-[11px] font-semibold uppercase tracking-[.12em] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-lucille-accent"
                                        >
                                            Español
                                        </button>
                                        <button
                                            type="button"
                                            id="release-review-tab-en"
                                            x-ref="tab_en"
                                            role="tab"
                                            aria-controls="release-review-panel-en"
                                            :aria-selected="lang === 'en' ? 'true' : 'false'"
                                            :tabindex="lang === 'en' ? 0 : -1"
                                            @click="lang = 'en'"
                                            @keydown.arrow-left.prevent="select('es')"
                                            @keydown.arrow-right.prevent="select('es')"
                                            @keydown.home.prevent="select('es')"
                                            @keydown.end.prevent="select('en')"
                                            :class="lang === 'en' ? 'bg-lucille-accent text-primary-content border-lucille-accent' : 'bg-transparent text-lucille-heading/80 border-transparent hover:text-primary-content hover:bg-white/5'"
                                            class="cursor-pointer rounded-sm border px-2.5 py-1 text-[11px] font-semibold uppercase tracking-[.12em] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-lucille-accent"
                                        >
                                            English
                                        </button>
                                    </div>
                                @endif
                            </div>

                            @if($isBilingualReview)
                                <div
                                    id="release-review-panel-es"
                                    role="tabpanel"
                                    aria-labelledby="release-review-tab-es"
                                    lang="es"
                                    x-show="lang === 'es'"
                                    class="space-y-4 text-[14px] leading-6 text-lucille-body whitespace-pre-line"
                                >{{ $reviewEs }}</div>
                                <div
                                    id="release-review-panel-en"
                                    role="tabpanel"
                                    aria-labelledby="release-review-tab-en"
                                    lang="en"
                                    x-show="lang === 'en'"
                                    x-cloak
                                    class="space-y-4 text-[14px] leading-6 text-lucille-body whitespace-pre-line"
                                >{{ $reviewEn }}</div>
                            @elseif($hasEs || $hasEn)
                                <div
                                    lang="{{ $hasEs ? 'es' : 'en' }}"
                                    class="space-y-4 text-[14px] leading-6 text-lucille-body whitespace-pre-line"
                                >{{ $hasEs ? $reviewEs : $reviewEn }}</div>
                            @else
                                <div class="space-y-4 text-[14px] leading-6 text-lucille-body">
                                    <p class="italic text-gray-600">No hay reseña escrita aún para este lanzamiento.</p>
                                </div>
                            @endif
                        </div>
                    </div>

                    <!-- Enlaces y Compartir -->
                    <div class="mt-8 pt-6 border-t border-[#222]">
                        <div class="flex flex-wrap items-center justify-between gap-4">
                            <!-- Plataformas de música -->
                            <div class="flex flex-wrap items-center gap-3">
                                <x-release-social-links :release="$newRelease" />
                                @if($spotifyUrl)
                                    <a href="{{ $spotifyUrl }}" target="_blank" rel="noreferrer" class="lucille-button flex items-center gap-2 text-[#1DB954] border-[#1DB954]/30 hover:bg-[#1DB954]/10">
                                        <svg class="h-4 w-4" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path d="M12 0C5.4 0 0 5.4 0 12s5.4 12 12 12 12-5.4 12-12S18.66 0 12 0zm5.521 17.34c-.24.359-.66.48-1.02.24-2.82-1.74-6.36-2.129-10.56-1.17-.419.09-.81-.179-.9-.6-.09-.42.18-.81.6-.9 4.62-1.051 8.58-.6 11.76 1.348.36.24.48.66.24 1.022zm1.44-3.3c-.3.42-.84.6-1.26.3-3.24-1.98-8.16-2.58-12-1.38-.479.12-.99-.12-1.11-.6-.12-.48.12-.99.6-1.11 4.38-1.32 9.78-.6 13.5 1.68.42.24.6.78.27 1.2zm.12-3.36C15.24 8.4 8.82 8.16 5.16 9.3c-.6.18-1.26-.18-1.44-.78-.18-.6.18-1.26.78-1.44 4.26-1.29 11.34-1.02 15.84 1.65.54.3.72 1.02.42 1.56-.3.48-1.02.72-1.56.42z"/>
                                        </svg>
                                        Spotify
                                    </a>
                                @endif
                                @if($youtubeUrl)
                                    <a href="{{ $youtubeUrl }}" target="_blank" rel="noreferrer" class="lucille-button flex items-center gap-2 text-[#FF0000] border-[#FF0000]/30 hover:bg-[#FF0000]/10">
                                        <svg class="h-4 w-4" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path d="M23.498 6.163a3.003 3.003 0 00-2.11-2.11C19.517 3.545 12 3.545 12 3.545s-7.517 0-9.388.508a3.003 3.003 0 00-2.11 2.11C0 8.033 0 12 0 12s0 3.967.502 5.837a3.003 3.003 0 002.11 2.11c1.871.508 9.388.508 9.388.508s7.517 0 9.388-.508a3.003 3.003 0 002.11-2.11C24 15.967 24 12 24 12s0-3.967-.502-5.837zM9.545 15.568V8.432L15.818 12l-6.273 3.568z"/>
                                        </svg>
                                        YouTube
                                    </a>
                                @endif
                                @if($officialUrl)
                                    <a href="{{ $officialUrl }}" target="_blank" rel="noreferrer" class="lucille-button flex items-center gap-2">
                                        Enlace oficial
                                    </a>
                                @endif
                            </div>

                            <!-- Redes sociales compartir -->
                            <div class="flex items-center gap-3 text-[#757575]">
                                <span class="font-display text-sm uppercase tracking-[.08em] text-[#dcdcdc]">Compartir:</span>
                                <a href="{{ $twitterShareUrl }}" target="_blank" rel="noopener noreferrer" class="transition duration-300 hover:text-[#c32720]">Twitter</a>
                                <a href="{{ $facebookShareUrl }}" target="_blank" rel="noopener noreferrer" class="transition duration-300 hover:text-[#c32720]">Facebook</a>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Columna Derecha: Portada completa sin recorte y/o video único -->
                <div class="space-y-4 lg:-mt-4">
                    @if($hasValidCover && $coverUrl)
                        <div class="border border-[#2b2b2b] bg-black/40 p-2">
                            <div class="release-single-cover-stage">
                                <img
                                    src="{{ $coverUrl }}"
                                    alt="{{ $newRelease->title }} — {{ $newRelease->artist_name }}"
                                    class="release-single-cover-img"
                                    loading="lazy">
                            </div>
                        </div>

                        @if(filled($youtubeEmbedUrl))
                            <div class="border border-[#2b2b2b] bg-[rgba(16,16,18,.7)] p-2">
                                <div class="relative aspect-video overflow-hidden border border-[#2b2b2b] bg-[#111]">
                                    <iframe
                                        src="{{ $youtubeEmbedUrl }}"
                                        title="{{ $newRelease->title }}"
                                        class="absolute inset-0 h-full w-full"
                                        allowfullscreen
                                    ></iframe>
                                </div>
                            </div>
                        @endif
                    @elseif(filled($youtubeEmbedUrl))
                        <div class="border border-[#2b2b2b] bg-[rgba(16,16,18,.7)] p-2">
                            <div class="relative aspect-video overflow-hidden border border-[#2b2b2b] bg-[#111]">
                                <iframe
                                    src="{{ $youtubeEmbedUrl }}"
                                    title="{{ $newRelease->title }}"
                                    class="absolute inset-0 h-full w-full"
                                    allowfullscreen
                                ></iframe>
                            </div>
                        </div>
                    @else
                        <div class="border border-[#2b2b2b] bg-[radial-gradient(circle_at_center,rgba(195,39,32,0.12),rgba(16,16,18,0.98))] px-6 py-10 text-center">
                            <span class="text-[10px] font-semibold uppercase tracking-[.24em] text-gray-400">Sin portada registrada</span>
                            <p class="mt-2 font-display text-lg uppercase tracking-[.12em] text-[#dcdcdc] break-words">{{ $newRelease->title }}</p>
                            <p class="mt-1 text-xs uppercase tracking-[.2em] text-[#c32720]">{{ $newRelease->artist_name }}</p>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </section>
</x-layouts.site>
