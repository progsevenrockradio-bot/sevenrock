@props(['posts' => []])

@php
    $carouselItems = collect($posts)
        ->filter(fn ($item) => trim((string) data_get($item, 'title', '')) !== '')
        ->take(12)
        ->values();
@endphp

@if ($carouselItems->isNotEmpty())
<div
    id="latest-news-carousel"
    class="latest-news-carousel mx-auto max-w-[1200px] px-4 sm:px-6"
    x-data="{
        hasOverflow: false,
        canPrev: false,
        canNext: false,
        resizeObserver: null,
        init() {
            this.$nextTick(() => this.updateState());
            if (typeof ResizeObserver !== 'undefined' && this.$refs.track) {
                this.resizeObserver = new ResizeObserver(() => this.updateState());
                this.resizeObserver.observe(this.$refs.track);
            }
        },
        destroy() {
            if (this.resizeObserver) {
                this.resizeObserver.disconnect();
            }
        },
        motionBehavior() {
            return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches
                ? 'auto'
                : 'smooth';
        },
        updateState() {
            const track = this.$refs.track;
            if (!track) return;
            const maxScroll = Math.max(0, track.scrollWidth - track.clientWidth);
            this.hasOverflow = maxScroll > 4;
            this.canPrev = this.hasOverflow && track.scrollLeft > 4;
            this.canNext = this.hasOverflow && track.scrollLeft < maxScroll - 4;
        },
        step(direction) {
            const track = this.$refs.track;
            if (!track) return;
            const firstCard = track.querySelector('[data-carousel-card]');
            const cardWidth = firstCard ? (firstCard.getBoundingClientRect().width + 16) : 260;
            const amount = Math.max(cardWidth, Math.round(track.clientWidth * 0.78));
            track.scrollBy({ left: direction * amount, behavior: this.motionBehavior() });
        }
    }"
    @resize.window="updateState()"
    aria-label="Más noticias promocionales publicadas"
>
    <div class="latest-news-carousel-head">
        <p class="latest-news-carousel-eyebrow">Más noticias recientes</p>

        <div class="latest-news-carousel-controls" x-show="hasOverflow" x-cloak>
            <button
                type="button"
                class="latest-news-carousel-btn"
                aria-label="Noticias anteriores"
                aria-controls="latest-news-carousel-track"
                :disabled="!canPrev"
                @click="step(-1)"
            >
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                </svg>
            </button>
            <button
                type="button"
                class="latest-news-carousel-btn"
                aria-label="Más noticias"
                aria-controls="latest-news-carousel-track"
                :disabled="!canNext"
                @click="step(1)"
            >
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                </svg>
            </button>
        </div>
    </div>

    <div
        id="latest-news-carousel-track"
        x-ref="track"
        class="latest-news-carousel-track"
        role="region"
        aria-roledescription="carrusel"
        aria-label="Archivo reciente de últimas noticias"
        tabindex="0"
        @scroll.passive="updateState()"
        @keydown.left.prevent="step(-1)"
        @keydown.right.prevent="step(1)"
        @keydown.home.prevent="$refs.track.scrollTo({ left: 0, behavior: motionBehavior() })"
        @keydown.end.prevent="$refs.track.scrollTo({ left: $refs.track.scrollWidth, behavior: motionBehavior() })"
    >
        @foreach ($carouselItems as $item)
            @php
                $title = trim((string) data_get($item, 'title', ''));
                $date = trim((string) (data_get($item, 'date_compact') ?: data_get($item, 'date', '')));
                $excerpt = data_get($item, 'excerpt');
                $compactExcerpt = \App\Models\Post::sanitizeExcerpt(
                    is_string($excerpt) ? $excerpt : null,
                    is_array($excerpt) ? $excerpt : null,
                    145
                );
                $rawImage = trim((string) data_get($item, 'image', ''));
                $hasImage = (bool) data_get($item, 'has_image', $rawImage !== '');
                $imageAlt = trim((string) data_get($item, 'image_alt', $title));
                $url = trim((string) data_get($item, 'url', '#'));
                $imageUrl = $hasImage && $rawImage !== ''
                    ? (\App\Support\PublicMediaUrl::normalizePublicUrl($rawImage) ?: $rawImage)
                    : null;
                $hasReveal = (bool) ($hasImage && $imageUrl && $compactExcerpt !== '');
            @endphp
            <a
                href="{{ $url }}"
                data-carousel-card
                class="latest-news-carousel-card sevenrock-card-motion {{ $hasReveal ? 'latest-news-carousel-card--has-reveal' : '' }}"
                aria-label="{{ $title }}"
            >
                <div class="latest-news-carousel-thumb {{ $hasReveal ? 'sevenrock-card-motion-frame' : '' }}">
                    @if ($hasImage && $imageUrl)
                        @if ($compactExcerpt !== '')
                            <div class="sevenrock-card-motion-reveal sevenrock-card-motion-reveal--compact-news latest-news-carousel-reveal" aria-hidden="true">
                                <p class="sevenrock-card-motion-reveal-text latest-news-carousel-reveal-text">{{ $compactExcerpt }}</p>
                            </div>
                        @endif
                        <img
                            src="{{ $imageUrl }}"
                            alt="{{ $imageAlt }}"
                            class="{{ $hasReveal ? 'sevenrock-card-motion-media' : '' }}"
                            style="object-position: {{ \App\Models\Post::resolveObjectPosition($item) }};"
                            loading="lazy"
                            decoding="async"
                            onerror="this.style.display='none'; this.nextElementSibling.style.display='flex'; const card = this.closest('[data-carousel-card]'); if (card) card.classList.remove('latest-news-carousel-card--has-reveal');"
                        >
                        <div class="latest-news-carousel-fallback" style="display: none;" aria-hidden="true">
                            Seven Rock Radio
                        </div>
                    @else
                        <div class="latest-news-carousel-fallback" aria-hidden="true">
                            Seven Rock Radio
                        </div>
                    @endif
                </div>
                <div class="latest-news-carousel-body">
                    <span class="latest-news-carousel-title">{{ $title }}</span>
                    @if ($date !== '')
                        <span class="latest-news-carousel-date">{{ $date }}</span>
                    @endif
                </div>
            </a>
        @endforeach
    </div>
</div>
@endif

