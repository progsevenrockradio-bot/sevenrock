@php
    $ui = $themeAppearance['ui_texts'];
    $shareBaseUrl = request()->url();
    $updatedAt = data_get($post, 'updated_at');
    if (is_string($updatedAt) && $updatedAt !== '') {
        $updatedAt = \Illuminate\Support\Carbon::parse($updatedAt);
    }
    $shareVersion = $updatedAt instanceof \Illuminate\Support\Carbon ? $updatedAt->timestamp : now()->timestamp;
    $shareUrl = $shareBaseUrl . '?v=' . $shareVersion;
    $shareTitle = trim((string) ($post['title'] ?? ''));
    $shareTitleEncoded = urlencode($shareTitle);
    $shareUrlEncoded = urlencode($shareUrl);
    $shareImage = trim((string) ($post['featured_image_url'] ?? $post['image'] ?? ''));
    $shareImage = $shareImage !== '' ? (str_starts_with($shareImage, 'http') ? $shareImage : asset($shareImage)) : '';
    $twitterShareUrl = 'https://twitter.com/intent/tweet?text=' . $shareTitleEncoded . '&url=' . $shareUrlEncoded;
    $facebookShareUrl = 'https://www.facebook.com/sharer/sharer.php?u=' . $shareUrlEncoded;
    $whatsappShareUrl = 'https://api.whatsapp.com/send?text=' . $shareTitleEncoded . '%20' . $shareUrlEncoded;
    $telegramShareUrl = 'https://t.me/share/url?url=' . $shareUrlEncoded . '&text=' . $shareTitleEncoded;
    $linkedinShareUrl = 'https://www.linkedin.com/sharing/share-offsite/?url=' . $shareUrlEncoded;
    $pinterestShareUrl = 'https://pinterest.com/pin/create/button/?url=' . $shareUrlEncoded
        . ($shareImage !== '' ? '&media=' . urlencode($shareImage) : '')
        . '&description=' . $shareTitleEncoded;
    $postLikeUrl = filled(data_get($post, 'id')) ? route('posts.like', ['post' => data_get($post, 'id')]) : '';
    $postDescription = \Illuminate\Support\Str::limit(\App\Models\Post::sanitizeExcerpt(data_get($post, 'excerpt'), data_get($post, 'content')) ?: 'Artículo en Seven Rock Radio', 150);

    $authorName = trim((string) data_get($post, 'author', ''));
    $pubDate = data_get($post, 'published_at');
    if ($pubDate instanceof \Carbon\CarbonInterface) {
        $pubDate = $pubDate->toIso8601String();
    } elseif (is_string($pubDate) && $pubDate !== '') {
        try {
            $pubDate = \Illuminate\Support\Carbon::parse($pubDate)->toIso8601String();
        } catch (\Throwable) {
            $pubDate = now()->toIso8601String();
        }
    } else {
        $pubDate = now()->toIso8601String();
    }

    $modDate = data_get($post, 'updated_at');
    if ($modDate instanceof \Carbon\CarbonInterface) {
        $modDate = $modDate->toIso8601String();
    } elseif (is_string($modDate) && $modDate !== '') {
        try {
            $modDate = \Illuminate\Support\Carbon::parse($modDate)->toIso8601String();
        } catch (\Throwable) {
            $modDate = $pubDate;
        }
    } else {
        $modDate = $pubDate;
    }

    $articleSchema = [
        '@context' => 'https://schema.org',
        '@type' => 'NewsArticle',
        'headline' => $shareTitle,
        'image' => array_values(array_filter([$shareImage])),
        'datePublished' => $pubDate,
        'dateModified' => $modDate,
        'description' => $postDescription,
        'mainEntityOfPage' => [
            '@type' => 'WebPage',
            '@id' => $shareBaseUrl,
        ],
        'publisher' => [
            '@type' => 'Organization',
            'name' => 'Seven Rock Radio',
            'url' => config('app.url'),
        ],
        'author' => [
            [
                '@type' => $authorName !== '' ? 'Person' : 'Organization',
                'name' => $authorName !== '' ? $authorName : 'Seven Rock Radio',
            ],
        ],
    ];
@endphp

<x-layouts.site 
    title="Seven Rock Radio - {{ $post['title'] }}"
    og-title="{{ $post['title'] }}"
    og-type="article"
    :og-image="$shareImage"
    :description="$postDescription"
    :og-article-published-time="$pubDate"
    :og-article-author="$authorName ?: 'Seven Rock Radio'"
>
    @push('jsonld')
    <script type="application/ld+json">
    {!! json_encode($articleSchema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) !!}
    </script>
    @endpush

@once
<style>
    .radio-player-share-panel {
        flex-direction: row !important;
        flex-wrap: wrap !important;
        align-items: center !important;
        justify-content: flex-start !important;
        gap: 8px !important;
        width: 100% !important;
        margin-top: 12px !important;
        padding: 8px 0 !important;
    }
    .radio-player-share-panel-label {
        width: 100% !important;
        margin-bottom: 6px !important;
    }
    .radio-player-share-link {
        width: 40px !important;
        height: 40px !important;
        padding: 0 !important;
        border-radius: 50% !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        min-height: unset !important;
    }
    .radio-player-share-link svg {
        width: 18px !important;
        height: 18px !important;
        display: block !important;
    }
    .radio-player-share-link-code,
    .radio-player-share-link-text {
        display: none !important;
    }
</style>
@endonce
    <x-sections.page-heading :title="$post['title']" overlay="rgba(0,0,0,0)">
        <span>{{ $post['date'] }}</span>
        <span class="mx-1">por</span>
        <a href="#" class="transition hover:text-lucille-accent">{{ $post['author'] ?: 'Redacción Seven Rock Radio' }}</a>
        @if (!empty($post['categories']))
            <span class="mx-1">en&nbsp;</span>
            @foreach ($post['categories'] as $category)
                <a href="{{ route('blog.category', ['slug' => \Illuminate\Support\Str::slug($category)]) }}" class="transition hover:text-lucille-accent">{{ $category }}</a>@if (! $loop->last)<span class="mx-1">·</span>@endif
            @endforeach
        @endif
    </x-sections.page-heading>

    <section>
        <div class="lucille-blog-standard-wrap max-w-[1200px] mx-auto px-4 sm:px-6 pb-12">
            <div class="flex flex-col lg:flex-row gap-8">
                <main class="lucille-blog-standard-main flex-1 w-full lg:w-3/4 pr-0 lg:pr-4">
                    <article>
                        @if (!empty($post['image']))
                            <figure class="mb-6">
                                <div class="relative embedded-wall-socket overflow-hidden rounded-xl border border-white/5 bg-[#0c0c0c]">
                                    <img
                                        src="{{ str_starts_with($post['image'], 'http') ? $post['image'] : asset($post['image']) }}"
                                        alt="{{ data_get($post, 'image_alt') ?: $post['title'] }}"
                                        class="mb-0 block w-full h-auto mx-auto"
                                        style="max-height: 75vh; object-fit: contain; object-position: {{ \App\Models\Post::resolveObjectPosition($post) }};"
                                        loading="eager"
                                        decoding="async"
                                    >
                                    @if (data_get($post, 'en_memoria'))
                                        <x-luto :nombre="data_get($post, 'en_memoria_nombre')" />
                                    @endif
                                </div>
                                @if (!empty($post['image_source']))
                                    <figcaption class="mt-2 text-xs text-gray-400 italic font-sans flex items-center gap-1.5">
                                        <span class="inline-block w-1.5 h-1.5 rounded-full bg-[#c32720]" aria-hidden="true"></span>
                                        <span>{{ $post['image_source'] }}</span>
                                    </figcaption>
                                @endif
                            </figure>
                        @endif

                        @php
                            $isBilingualPost = !empty($post['has_bilingual']) && !empty($post['content_en']);
                            $readiness = $post['editorial_readiness'] ?? null;
                        @endphp

                        @if (!empty($post['is_preview']) && is_array($readiness))
                            <div class="mb-6 rounded border border-base-300 bg-base-200 p-4 text-sm text-base-content">
                                <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                                    <span class="font-semibold uppercase tracking-wider text-xs">Vista previa editorial (borrador)</span>
                                    <span class="text-xs font-semibold {{ !empty($readiness['ready_to_publish']) ? 'text-success' : 'text-warning' }}">
                                        {{ !empty($readiness['ready_to_publish']) ? 'Listo para publicar' : 'Pendiente de revisión' }}
                                    </span>
                                </div>
                                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 text-xs">
                                    <div>ES: <strong>{{ data_get($readiness, 'es.ok') ? 'OK' : 'Incompleto' }}</strong></div>
                                    <div>EN: <strong>{{ data_get($readiness, 'en.ok') ? 'OK' : 'Falta traducción' }}</strong></div>
                                    <div>Hechos/fechas: <strong>{{ data_get($readiness, 'facts_dates.ok') ? 'OK' : 'Revisar' }}</strong></div>
                                    <div>Portada: <strong>{{ data_get($readiness, 'cover.ok') ? 'OK' : 'Falta' }}</strong></div>
                                    <div>Enlaces: <strong>{{ data_get($readiness, 'links.ok') ? 'OK' : 'Revisar' }}</strong></div>
                                    <div>Duplicados: <strong>{{ data_get($readiness, 'duplicates.ok') ? 'OK' : 'Revisar' }}</strong></div>
                                </div>
                                @if (!empty($readiness['blocking_reasons']))
                                    <ul class="mt-2 list-disc pl-5 text-xs text-warning space-y-0.5">
                                        @foreach ($readiness['blocking_reasons'] as $reason)
                                            <li>{{ $reason }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        @endif

                        <div
                            class="lucille-single-post-body mt-0"
                            @if ($isBilingualPost)
                                x-data="{ lang: 'es', select(next) { this.lang = next; this.$nextTick(() => this.$refs['tab_' + next]?.focus()); } }"
                            @endif
                        >
                            @if ($isBilingualPost)
                                <div class="mb-5 flex flex-wrap items-center justify-between gap-3 border-b border-white/10 pb-3">
                                    <span class="text-xs uppercase tracking-[.16em] text-base-content/70">Idioma del artículo</span>
                                    <div
                                        role="tablist"
                                        aria-label="Idioma de la noticia"
                                        class="inline-flex items-center gap-1 rounded border border-white/15 bg-black/40 p-0.5"
                                    >
                                        <button
                                            type="button"
                                            id="post-lang-tab-es"
                                            x-ref="tab_es"
                                            role="tab"
                                            aria-controls="post-lang-panel-es"
                                            :aria-selected="lang === 'es' ? 'true' : 'false'"
                                            :tabindex="lang === 'es' ? 0 : -1"
                                            @click="lang = 'es'"
                                            @keydown.arrow-right.prevent="select('en')"
                                            @keydown.arrow-left.prevent="select('en')"
                                            @keydown.home.prevent="select('es')"
                                            @keydown.end.prevent="select('en')"
                                            :class="lang === 'es' ? 'bg-lucille-accent text-primary-content border-lucille-accent' : 'bg-transparent text-lucille-heading/80 border-transparent hover:text-primary-content hover:bg-white/5'"
                                            class="cursor-pointer rounded-sm border px-3 py-1 text-[11px] font-semibold uppercase tracking-[.12em] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-lucille-accent"
                                        >
                                            Español
                                        </button>
                                        <button
                                            type="button"
                                            id="post-lang-tab-en"
                                            x-ref="tab_en"
                                            role="tab"
                                            aria-controls="post-lang-panel-en"
                                            :aria-selected="lang === 'en' ? 'true' : 'false'"
                                            :tabindex="lang === 'en' ? 0 : -1"
                                            @click="lang = 'en'"
                                            @keydown.arrow-left.prevent="select('es')"
                                            @keydown.arrow-right.prevent="select('es')"
                                            @keydown.home.prevent="select('es')"
                                            @keydown.end.prevent="select('en')"
                                            :class="lang === 'en' ? 'bg-lucille-accent text-primary-content border-lucille-accent' : 'bg-transparent text-lucille-heading/80 border-transparent hover:text-primary-content hover:bg-white/5'"
                                            class="cursor-pointer rounded-sm border px-3 py-1 text-[11px] font-semibold uppercase tracking-[.12em] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-lucille-accent"
                                        >
                                            English
                                        </button>
                                    </div>
                                </div>

                                <div
                                    id="post-lang-panel-es"
                                    role="tabpanel"
                                    aria-labelledby="post-lang-tab-es"
                                    lang="es"
                                    x-show="lang === 'es'"
                                    class="space-y-5 text-lucille-body font-sans leading-relaxed text-base md:text-lg"
                                >
                                    @foreach ($post['content'] as $block)
                                        {!! $block !!}
                                    @endforeach
                                    @if (! empty($post['quote']))
                                        <blockquote class="lucille-single-blockquote border-l-2 border-lucille-accent pl-4 py-2 italic text-base-content/70 bg-white/[0.02]">
                                            <p>{{ $post['quote'] }}</p>
                                        </blockquote>
                                    @endif
                                </div>

                                <div
                                    id="post-lang-panel-en"
                                    role="tabpanel"
                                    aria-labelledby="post-lang-tab-en"
                                    lang="en"
                                    x-show="lang === 'en'"
                                    x-cloak
                                    class="space-y-5 text-lucille-body font-sans leading-relaxed text-base md:text-lg"
                                >
                                    @if (! empty($post['title_en']))
                                        <h2 class="text-xl md:text-2xl font-display uppercase tracking-wide text-lucille-heading mb-3">{{ $post['title_en'] }}</h2>
                                    @endif
                                    @foreach ($post['content_en'] as $block)
                                        {!! $block !!}
                                    @endforeach
                                </div>
                            @else
                                <div class="space-y-5 text-lucille-body font-sans leading-relaxed text-base md:text-lg">
                                    @foreach ($post['content'] as $block)
                                        {!! $block !!}
                                    @endforeach
                                    @if (! empty($post['quote']))
                                        <blockquote class="lucille-single-blockquote border-l-2 border-lucille-accent pl-4 py-2 italic text-base-content/70 bg-white/[0.02]">
                                            <p>{{ $post['quote'] }}</p>
                                        </blockquote>
                                    @endif
                                </div>
                            @endif
                        </div>

                        @php
                            $socialLinks = array_filter([
                                ['label' => 'Facebook', 'url' => $post['facebook_url'] ?? ''],
                                ['label' => 'Instagram', 'url' => $post['instagram_url'] ?? ''],
                                ['label' => 'Twitter', 'url' => $post['twitter_url'] ?? ''],
                                ['label' => 'YouTube', 'url' => $post['youtube_url'] ?? ''],
                            ], static fn (array $item): bool => trim((string) ($item['url'] ?? '')) !== '');
                            $externalLinkUrl = trim((string) ($post['external_link_url'] ?? ''));
                            $externalLinkLabel = trim((string) ($post['external_link_label'] ?? '')) ?: 'Abrir enlace externo';
                            $sourceName = trim((string) ($post['source_name'] ?? ''));
                            $sourceUrl = trim((string) ($post['source_url'] ?? ''));
                        @endphp

                        @if ($socialLinks !== [])
                            <div class="mt-8">
                                <h3 class="lucille-sidebar-title mb-4">Sigue al artista</h3>
                                <div class="flex flex-wrap gap-3">
                                    @foreach ($socialLinks as $socialLink)
                                        <a href="{{ $socialLink['url'] }}" target="_blank" rel="noreferrer" class="lucille-button">{{ $socialLink['label'] }}</a>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @if ($externalLinkUrl !== '')
                            <div class="mt-6">
                                <a href="{{ $externalLinkUrl }}" target="_blank" rel="noreferrer" class="lucille-button-solid">{{ $externalLinkLabel }}</a>
                            </div>
                        @endif

                        @if ($sourceName !== '')
                            <div class="mt-6 text-sm text-[#dcdcdc]">
                                <span class="uppercase tracking-[.18em] text-[#7b7b7b]">Fuente:</span>
                                @if ($sourceUrl !== '')
                                    <a href="{{ $sourceUrl }}" target="_blank" rel="noreferrer" class="transition hover:text-lucille-accent">{{ $sourceName }}</a>
                                @else
                                    <span>{{ $sourceName }}</span>
                                @endif
                            </div>
                        @endif


                        @if ($prevPost || $nextPost)
                            <nav class="mt-14 flex min-h-[84px] items-center justify-between gap-5 border border-white/10 bg-[#050505f5] px-4 py-6 shadow-[0_28px_70px_rgba(0,0,0,.58)] md:px-8 md:py-7">
                                <div class="min-w-0 flex-1 self-center">
                                    @if ($prevPost)
                                        @php
                                            $prevUrl = route('posts.single', [
                                                'year' => $prevPost->published_at?->format('Y') ?? now()->format('Y'),
                                                'month' => $prevPost->published_at?->format('m') ?? now()->format('m'),
                                                'day' => $prevPost->published_at?->format('d') ?? now()->format('d'),
                                                'slug' => $prevPost->slug,
                                            ]);
                                        @endphp
                                        <a href="{{ $prevUrl }}" class="group inline-flex max-w-full items-center gap-3 text-[#7b7b7b] transition hover:text-lucille-accent">
                                            <span class="text-2xl font-bold leading-none text-lucille-accent md:text-3xl">←</span>
                                            <span class="min-w-0 truncate font-display text-sm uppercase tracking-[.18em] md:max-w-[32vw] md:whitespace-normal md:overflow-visible md:text-clip md:text-base">{{ $prevPost->title }}</span>
                                        </a>
                                    @endif
                                </div>
                                <div class="min-w-0 flex-1 self-center text-right">
                                    @if ($nextPost)
                                        @php
                                            $nextUrl = route('posts.single', [
                                                'year' => $nextPost->published_at?->format('Y') ?? now()->format('Y'),
                                                'month' => $nextPost->published_at?->format('m') ?? now()->format('m'),
                                                'day' => $nextPost->published_at?->format('d') ?? now()->format('d'),
                                                'slug' => $nextPost->slug,
                                            ]);
                                        @endphp
                                        <a href="{{ $nextUrl }}" class="group inline-flex max-w-full items-center justify-end gap-3 text-[#7b7b7b] transition hover:text-lucille-accent">
                                            <span class="min-w-0 truncate text-right font-display text-sm uppercase tracking-[.18em] md:max-w-[32vw] md:whitespace-normal md:overflow-visible md:text-clip md:text-base">{{ $nextPost->title }}</span>
                                            <span class="text-2xl font-bold leading-none text-lucille-accent md:text-3xl">→</span>
                                        </a>
                                    @endif
                                </div>
                            </nav>
                        @endif

                        <div class="mt-8"></div>

                        <div
                            x-data="{
                                shareOpen: false,
                                likeCount: {{ Js::from((int) data_get($post, 'likes_count', 0)) }},
                                liked: {{ Js::from((bool) data_get($post, 'liked', false)) }},
                                likeBusy: false,
                                likeUrl: {{ Js::from($postLikeUrl) }},
                                shareTitle: {{ Js::from($shareTitle) }},
                                shareUrl: {{ Js::from($shareUrl) }},
                                shareImage: {{ Js::from($shareImage) }},
                                async nativeShare() {
                                    const text = `Estoy leyendo '${this.shareTitle}' en Seven Rock Radio.`;
                                    try {
                                        if (navigator.share) {
                                            await navigator.share({ title: this.shareTitle || 'Seven Rock Radio', text, url: this.shareUrl });
                                        } else {
                                            await navigator.clipboard.writeText(`${text} ${this.shareUrl}`.trim());
                                        }
                                    } catch (error) {
                                        try {
                                            await navigator.clipboard.writeText(`${text} ${this.shareUrl}`.trim());
                                        } catch (clipboardError) {
                                            console.warn(clipboardError);
                                        }
                                    }
                                },
                                async toggleLike() {
                                    if (!this.likeUrl) {
                                        return;
                                    }

                                    if (this.likeBusy) {
                                        return;
                                    }

                                    this.likeBusy = true;
                                    try {
                                        const response = await fetch(this.likeUrl, {
                                            method: 'POST',
                                            headers: {
                                                'Accept': 'application/json',
                                                'Content-Type': 'application/json',
                                                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                                                'X-Requested-With': 'XMLHttpRequest',
                                            },
                                            body: JSON.stringify({
                                                post_id: {{ Js::from(data_get($post, 'id')) }},
                                            }),
                                        });
                                        const payload = await response.json();

                                        if (!payload?.success) {
                                            throw new Error('Invalid like payload');
                                        }

                                        const data = payload.data || {};
                                        this.liked = Boolean(data.liked);
                                        this.likeCount = Number(data.likes_count ?? this.likeCount);
                                    } catch (error) {
                                        console.warn(error);
                                    } finally {
                                        this.likeBusy = false;
                                    }
                                }
                            }"
                            class="space-y-3"
                        >
                            <div class="content-reactions-wrapper">
                                <button type="button" class="btn-like content-reaction-button" :class="{ 'is-active': liked }" @click="toggleLike()" :aria-pressed="liked" :disabled="likeBusy">
                                    <span>Me gusta</span>
                                    <span class="content-reaction-switch">
                                        <span class="content-reaction-switch-knob"></span>
                                    </span>
                                    <span class="like-count content-reaction-count" x-text="likeCount">0</span>
                                </button>
                                <button type="button" class="content-share-button" :class="{ 'is-active': shareOpen }" @click="shareOpen = !shareOpen" :aria-expanded="shareOpen">
                                    <span>{{ str_replace(':', '', $ui['share'] ?? 'Compartir') }}</span>
                                    <span class="content-share-icon">
                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.684 10.742l5.26 2.868m0 0a3 3 0 110 4.924m-5.26-2.868a3 3 0 110-4.924m5.26-2.868A3 3 0 1114 8.684z"></path></svg>
                                    </span>
                                </button>
                                <span class="text-xs uppercase tracking-[.18em] text-[#7b7b7b]">Redes</span>
                            </div>

                            <div x-show="shareOpen" x-cloak @click.outside="shareOpen = false" class="radio-player-share-panel radio-player-share-panel--post" aria-label="Compartir artículo">
                                <span class="radio-player-share-panel-label">Compartir</span>
                                <a href="{{ $facebookShareUrl }}" target="_blank" rel="noopener noreferrer" class="radio-player-share-link" aria-label="Share on Facebook" title="Facebook">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"></path>
                                    </svg>
                                    <span class="radio-player-share-link-code">FB</span>
                                    <span class="radio-player-share-link-text">Facebook</span>
                                </a>
                                <a href="{{ $whatsappShareUrl }}" target="_blank" rel="noopener noreferrer" class="radio-player-share-link" aria-label="Share on WhatsApp" title="WhatsApp">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M17 14.25c-.25-.13-1.5-.74-1.73-.82-.23-.08-.4-.12-.57.14-.17.26-.67.84-.82 1.01-.15.17-.3.19-.55.06A7.4 7.4 0 0 1 10.3 12.3a8.13 8.13 0 0 1-1.39-1.73c-.15-.26 0-.4.12-.52.1-.1.25-.3.37-.44.13-.15.17-.25.26-.42.08-.17.04-.32 0-.45C9.6 8.63 9 7.37 8.78 6.85c-.22-.5-.45-.43-.6-.44l-.52-.01c-.18 0-.47.07-.72.34C6.7 7.01 6 7.7 6 9.1s1 2.76 1.14 2.95c.14.19 1.96 3 4.75 4.2.66.29 1.18.46 1.59.59.66.21 1.27.18 1.75.11.53-.08 1.63-.67 1.86-1.31.23-.65.23-1.2.16-1.31-.07-.11-.25-.18-.5-.3z"></path>
                                        <path d="M3 21l1.9-5.7a8.5 8.5 0 1 1 3.8 3.8z"></path>
                                    </svg>
                                    <span class="radio-player-share-link-code">WA</span>
                                    <span class="radio-player-share-link-text">WhatsApp</span>
                                </a>
                                <a href="{{ $telegramShareUrl }}" target="_blank" rel="noopener noreferrer" class="radio-player-share-link" aria-label="Share on Telegram" title="Telegram">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <line x1="22" y1="2" x2="11" y2="13"></line>
                                        <polygon points="22 2 15 22 11 13 2 9 22 2"></polygon>
                                    </svg>
                                    <span class="radio-player-share-link-code">TG</span>
                                    <span class="radio-player-share-link-text">Telegram</span>
                                </a>
                                <a href="{{ $twitterShareUrl }}" target="_blank" rel="noopener noreferrer" class="radio-player-share-link" aria-label="Share on X" title="X">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M4 4l11.733 16h4.267l-11.733 -16z"></path>
                                        <path d="M4 20l6.768 -6.768m2.46 -2.46l6.772 -6.772"></path>
                                    </svg>
                                    <span class="radio-player-share-link-code">X</span>
                                    <span class="radio-player-share-link-text">X</span>
                                </a>
                                <button type="button" class="radio-player-share-link radio-player-share-link--native" @click="nativeShare()" aria-label="Share nativo" title="Compartir">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="18" cy="5" r="3"></circle>
                                        <circle cx="6" cy="12" r="3"></circle>
                                        <circle cx="18" cy="19" r="3"></circle>
                                        <line x1="8.59" y1="13.51" x2="15.42" y2="17.49"></line>
                                        <line x1="15.41" y1="6.51" x2="8.59" y2="10.49"></line>
                                    </svg>
                                    <span class="radio-player-share-link-code">N</span>
                                    <span class="radio-player-share-link-text">Nativo</span>
                                </button>
                            </div>
                        </div>

                        <div class="mt-8"></div>

                        <div id="comments">
                        @if (session("status"))
                            <div class="mb-4 rounded-lg bg-green-900/30 px-4 py-3 text-sm text-green-300">{{ session("status") }}</div>
                        @endif

                            {{-- Comentarios aprobados --}}
                            @if (count($comments) > 0)
                                <div class="mb-8">
                                    <h3 class="lucille-comment-title mb-6">{{ count($comments) }} {{ count($comments) === 1 ? 'comentario' : 'comentarios' }}</h3>
                                    <div class="space-y-5">
                                        @foreach ($comments as $comment)
                                            <div class="border border-white/8 bg-[#080808f5] px-5 py-5">
                                                <div class="mb-3 flex items-center justify-between gap-3">
                                                    <div class="flex items-center gap-3">
                                                        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-lucille-accent/15 font-display text-sm uppercase text-lucille-accent">
                                                            {{ strtoupper(substr(trim((string)($comment['author_name'] ?? 'A')), 0, 1)) }}
                                                        </div>
                                                        <div>
                                                            <p class="font-display text-xs uppercase tracking-[.14em] text-[#dcdcdc]">
                                                                {{ $comment['author_name'] ?: 'Anónimo' }}
                                                            </p>
                                                            @if (!empty($comment['created_at']))
                                                                <p class="text-xs text-[#5b5b5b]">
                                                                    {{ \Illuminate\Support\Carbon::parse($comment['created_at'])->diffForHumans() }}
                                                                </p>
                                                            @endif
                                                        </div>
                                                    </div>
                                                </div>
                                                <p class="text-sm leading-relaxed text-[#c0c0c0]">{{ $comment['content'] }}</p>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            @if(data_get($post, 'id'))
                                <div id="respond" class="comment-respond">
                                    <h3 class="lucille-comment-title">{{ $ui['leave_a_reply'] }}</h3>
                                    <form method="POST" action="{{ route('posts.comments.store', data_get($post, 'id')) }}" class="mt-5 space-y-5">
                                        @csrf
                                        <div class="hidden" style="display:none !important" aria-hidden="true">
                                            <input type="text" name="user_website" tabindex="-1" autocomplete="off">
                                        </div>
                                        <div class="lucille-comment-inputs">
                                            <input type="text" name="author_name" placeholder="{{ $ui['your_name'] }}" class="lucille-comment-input">
                                            <input type="email" name="author_email" placeholder="{{ $ui['email_address'] }}" class="lucille-comment-input">
                                            <input type="url" name="author_website" placeholder="{{ $ui['website'] }}" class="lucille-comment-input">
                                        </div>
                                        <textarea name="content" placeholder="{{ $ui['write_comment'] }}" rows="8" class="lucille-comment-textarea" required minlength="5"></textarea>
                                        <button type="submit" class="lucille-button">{{ $ui['post_comment'] }}</button>
                                    </form>
                                </div>
                            @endif
                        </div>
                    </article>
                </main>

                <aside class="lucille-blog-sidebar lucille-sidebar">
                    <div class="lucille-sidebar-widget">
                        <form method="GET" action="{{ route('search') }}" class="lucille-sidebar-search">
                            <input type="search" name="q" placeholder="{{ $ui['search_placeholder'] }}" aria-label="{{ $ui['search_button_label'] }}">
                            <button type="submit" aria-label="{{ $ui['search_button_label'] }}">⌕</button>
                        </form>
                    </div>

                            <div class="lucille-sidebar-widget">
                        <h3 class="lucille-sidebar-title">{{ $ui['recent_posts'] }}</h3>
                        <ul class="lucille-sidebar-list">
                            @foreach ($recentPosts as $recent)
                                @php
                                    $recentPublished = data_get($recent, 'published_at');
                                    if (is_string($recentPublished) && $recentPublished !== '') {
                                        $recentPublished = \Illuminate\Support\Carbon::parse($recentPublished);
                                    }
                                    $recentUrl = route('posts.single', [
                                        'year' => $recentPublished?->format('Y') ?? now()->format('Y'),
                                        'month' => $recentPublished?->format('m') ?? now()->format('m'),
                                        'day' => $recentPublished?->format('d') ?? now()->format('d'),
                                        'slug' => data_get($recent, 'slug', 'inspiration'),
                                    ]);
                                @endphp
                                <li><a href="{{ $recentUrl }}">{{ data_get($recent, 'title') }}</a></li>
                            @endforeach
                        </ul>
                    </div>

                    <div class="lucille-sidebar-widget">
                        <h3 class="lucille-sidebar-title">{{ $ui['recent_comments'] }}</h3>
                        @if (count($comments) > 0)
                            <ul class="lucille-sidebar-list">
                                @foreach ($comments as $comment)
                                    <li>
                                        <a href="#comments" class="block">
                                            <span class="font-semibold text-[#dcdcdc]">{{ $comment['author_name'] ?: 'Anónimo' }}</span>
                                            <span class="ml-1 text-[#7b7b7b]">en {{ $post['title'] }}</span>
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="text-sm text-[#5b5b5b]">Aún no hay comentarios.</p>
                        @endif
                    </div>

                    <div class="lucille-sidebar-widget">
                        <h3 class="lucille-sidebar-title">{{ $ui['archives'] }}</h3>
                        <div class="space-y-4">
                            @foreach ($archives as $archiveYear)
                                @php
                                    $isActiveYear = (string) data_get($archiveYear, 'year') === (string) ($archiveActiveYear ?? '');
                                @endphp
                                <div class="space-y-2">
                                    <a
                                        href="{{ data_get($archiveYear, 'url', '#') }}"
                                        class="flex items-center gap-2 font-display text-sm uppercase tracking-[.16em] transition {{ $isActiveYear ? 'pl-1 text-lucille-accent' : 'text-[#ece4d8] hover:text-lucille-accent' }}"
                                    >
                                        @if ($isActiveYear)
                                            <span class="inline-flex h-2.5 w-2.5 shrink-0 rounded-full bg-lucille-accent shadow-[0_0_0_3px_rgba(195,39,32,.14)]" aria-hidden="true"></span>
                                        @endif
                                        <span>{{ data_get($archiveYear, 'label', data_get($archiveYear, 'year')) }}</span>
                                    </a>

                                    @if (! empty(data_get($archiveYear, 'months', [])))
                                        <ul class="space-y-1 border-l border-white/10 pl-4">
                                            @foreach (data_get($archiveYear, 'months', []) as $archiveMonth)
                                                @php
                                                    $isActiveMonth = $isActiveYear
                                                        && (string) data_get($archiveMonth, 'month') === (string) ($archiveActiveMonth ?? '');
                                                @endphp
                                                <li>
                                                    <a
                                                        href="{{ data_get($archiveMonth, 'url', '#') }}"
                                                        class="block text-sm transition {{ $isActiveMonth ? 'font-semibold text-lucille-accent' : 'text-[#8f8a82] hover:text-lucille-accent' }}"
                                                    >
                                                        {{ data_get($archiveMonth, 'label', data_get($archiveMonth, 'month')) }}
                                                    </a>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="lucille-sidebar-widget">
                        <h3 class="lucille-sidebar-title">{{ $ui['categories'] }}</h3>
                        <ul class="lucille-sidebar-list">
                            @foreach ($blogCategories as $blogCategory)
                                <li><a href="{{ route('blog.category', ['slug' => \Illuminate\Support\Str::slug($blogCategory)]) }}">{{ $blogCategory }}</a></li>
                            @endforeach
                        </ul>
                    </div>

                    <div class="lucille-sidebar-widget">
                        <h3 class="lucille-sidebar-title">{{ $ui['tags'] }}</h3>
                        <div class="flex flex-wrap gap-2">
                            @foreach (collect($blogTags)->take(10) as $blogTag)
                                <a href="{{ route('blog.tag', ['slug' => \Illuminate\Support\Str::slug($blogTag)]) }}" class="lucille-tag">{{ $blogTag }}</a>
                            @endforeach
                        </div>
                    </div>

                    <div class="lucille-sidebar-widget">
                        <h3 class="lucille-sidebar-title">Artículos relacionados</h3>
                        @php
                            $relatedPosts = !empty($recentPosts) ? collect($recentPosts)->where('id', '!=', data_get($post, 'id'))->take(4) : collect();
                        @endphp
                        @if ($relatedPosts->isNotEmpty())
                            <ul class="lucille-sidebar-list space-y-3">
                                @foreach ($relatedPosts as $related)
                                    @php
                                        $relPub = data_get($related, 'published_at');
                                        if (is_string($relPub) && $relPub !== '') {
                                            $relPub = \Illuminate\Support\Carbon::parse($relPub);
                                        }
                                        $relUrl = route('posts.single', [
                                            'year' => $relPub?->format('Y') ?? now()->format('Y'),
                                            'month' => $relPub?->format('m') ?? now()->format('m'),
                                            'day' => $relPub?->format('d') ?? now()->format('d'),
                                            'slug' => data_get($related, 'slug', ''),
                                        ]);
                                    @endphp
                                    <li class="border-b border-white/5 pb-2">
                                        <a href="{{ $relUrl }}" class="group block">
                                            <span class="block text-sm font-medium text-[#dcdcdc] group-hover:text-lucille-accent transition-colors leading-snug">
                                                {{ data_get($related, 'title') }}
                                            </span>
                                            @if ($relPub)
                                                <span class="block text-[11px] text-[#777] font-mono mt-1">
                                                    {{ $relPub->locale('es')->translatedFormat('d M, Y') }}
                                                </span>
                                            @endif
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="text-sm text-[#5b5b5b]">No hay artículos relacionados por el momento.</p>
                        @endif
                    </div>
                </aside>
            </div>
        </div>
    </section>
</x-layouts.site>
