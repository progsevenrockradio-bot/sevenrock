@props(['videos' => collect(), 'image' => null])

@if ($videos->isNotEmpty())
    @php
        $ui = $themeAppearance['ui_texts'];
    @endphp
    <section id="featured-video-section" class="relative bg-cover bg-center bg-no-repeat overflow-hidden">
        <!-- Contenedores de Fondo Dinámicos -->
        <div id="video-bg-container" class="absolute inset-0 z-0">
            @foreach ($videos as $index => $video)
                @php
                    $videoImage = $video->resolvedThumbnailUrl($image);
                    $videoObjectPosition = $video->thumbnailObjectPosition();
                @endphp
                <div 
                    id="video-bg-{{ $index }}" 
                    class="absolute inset-0 bg-cover bg-no-repeat lg:bg-fixed transition-opacity duration-700 ease-in-out {{ $index === 0 ? 'opacity-100' : 'opacity-0' }}" 
                    style="background-image: url('{{ $videoImage }}'); background-position: {{ $videoObjectPosition }};"
                ></div>
            @endforeach
        </div>

        <!-- Capa de oscurecimiento global -->
        <div class="absolute inset-0 bg-[rgba(21,21,21,.90)] z-10 pointer-events-none"></div>

        <!-- Contenido principal -->
        <div class="relative mx-auto px-6 py-[90px] text-center lg:px-8 z-20 {{ $videos->count() === 1 ? 'max-w-[898px]' : 'max-w-[1200px]' }}">
            <x-ui.section-heading :title="$ui['featured_video']" :subtitle="$videos->count() === 1 ? data_get($videos->first(), 'title', '') : ''" />

            <div class="mt-[60px] grid gap-8 {{ $videos->count() === 1 ? 'max-w-[700px] mx-auto grid-cols-1' : ($videos->count() === 2 ? 'max-w-[960px] mx-auto grid-cols-1 md:grid-cols-2' : 'grid-cols-1 md:grid-cols-3') }}">
                @foreach ($videos as $index => $video)
                    @php
                        $videoImage = $video->resolvedThumbnailUrl($image);
                        $videoObjectPosition = $video->thumbnailObjectPosition();
                        $videoTitle = trim((string) data_get($video, 'title', ''));
                    @endphp
                    <div class="flex flex-col">
                        <a 
                            href="{{ data_get($video, 'youtube_url', '#') }}" 
                            target="_blank" 
                            rel="noreferrer" 
                            aria-label="Ver vídeo: {{ $videoTitle }}"
                            class="lucille-video-card group block overflow-hidden focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#c32720] focus-visible:ring-offset-2 focus-visible:ring-offset-[#151515]"
                            onmouseenter="switchVideoBackground({{ $index }}, {{ $videos->count() }})"
                            onfocus="switchVideoBackground({{ $index }}, {{ $videos->count() }})"
                        >
                            <div class="lucille-video-thumb relative aspect-video overflow-hidden bg-[#0e0e11] border border-[#2b2b2b]/40">
                                @if ($videoImage)
                                    <img
                                        src="{{ $videoImage }}"
                                        alt="{{ $videoTitle }}"
                                        onerror="this.style.display='none'; this.nextElementSibling.classList.remove('hidden'); this.nextElementSibling.classList.add('flex');"
                                        class="h-full w-full object-cover"
                                        style="object-position: {{ $videoObjectPosition }};"
                                        loading="lazy"
                                        decoding="async"
                                    >
                                @endif
                                <div class="{{ $videoImage ? 'hidden' : 'flex' }} h-full w-full flex-col items-center justify-center p-4 bg-[#121215] text-center">
                                    <span class="text-[10px] font-semibold uppercase tracking-[.22em] text-amber-400">Miniatura no disponible</span>
                                    <span class="mt-2 font-display text-xs uppercase tracking-wider text-[#dcdcdc] line-clamp-2 break-words">{{ $videoTitle }}</span>
                                </div>
                                @if ($index === 0)
                                    <div class="absolute top-3 right-3 z-20">
                                        <span class="rounded bg-[#c32720] px-2 py-1 text-[10px] font-bold uppercase tracking-wider text-white shadow-lg">Nuevo</span>
                                    </div>
                                @endif
                                <div class="absolute inset-0 z-10 flex items-center justify-center pointer-events-none">
                                    <span aria-hidden="true" class="lucille-video-play flex items-center justify-center pl-1 {{ $videos->count() === 1 ? 'h-[84px] w-[84px] text-3xl' : 'h-[64px] w-[64px] text-2xl' }}">
                                        ▶
                                    </span>
                                </div>
                            </div>
                            @if ($videos->count() > 1)
                                <h3 class="mt-4 font-display text-[15px] uppercase tracking-[.08em] text-[#dcdcdc] line-clamp-2 transition-colors text-center">{!! formatear_titulo_hover($video->title) !!}</h3>
                            @endif
                        </a>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    @if ($videos->count() > 1)
        <script>
            function switchVideoBackground(activeIndex, totalCount) {
                for (let i = 0; i < totalCount; i++) {
                    const bgEl = document.getElementById('video-bg-' + i);
                    if (bgEl) {
                        if (i === activeIndex) {
                            bgEl.classList.remove('opacity-0');
                            bgEl.classList.add('opacity-100');
                        } else {
                            bgEl.classList.remove('opacity-100');
                            bgEl.classList.add('opacity-0');
                        }
                    }
                }
            }
        </script>
    @endif
@endif
