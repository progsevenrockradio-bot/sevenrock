<x-layouts.site :title="$brief->headline . ' — Novedades de bandas | Seven Rock Radio'" :description="$brief->headline">
    <section class="py-12 md:py-16 bg-base-100 text-base-content">
        <div class="mx-auto max-w-[820px] px-4 sm:px-6">
            <div class="mb-4">
                <a href="{{ route('home') }}#novedades-de-bandas" class="text-xs uppercase tracking-[0.16em] text-base-content/75 hover:text-primary transition-colors">
                    &larr; Volver a Novedades de bandas
                </a>
            </div>

            <article class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-6 sm:p-8">
                <p class="text-[11px] font-semibold uppercase tracking-[0.2em] text-primary">
                    Novedades de bandas · Aviso breve
                </p>

                <h1 class="mt-2 font-display text-2xl sm:text-3xl uppercase tracking-[0.04em] text-base-content">
                    {{ $brief->headline }}
                </h1>

                @if ($brief->published_at)
                    <p class="mt-2 text-xs uppercase tracking-[0.14em] text-base-content/70">
                        Publicado el {{ $brief->published_at->locale('es')->translatedFormat('j \d\e F \d\e Y') }}
                    </p>
                @endif

                <div class="mt-6 flex flex-col sm:flex-row sm:items-center gap-5">
                    @if ($brief->thumbnail_url)
                        <div class="w-28 h-28 shrink-0 overflow-hidden rounded-[var(--radius-box)] border border-base-300 bg-base-300">
                            <img src="{{ $brief->thumbnail_url }}" alt="{{ $brief->artist_name }}" class="h-full w-full object-cover" loading="lazy" decoding="async">
                        </div>
                    @else
                        <div class="w-28 h-28 shrink-0 flex flex-col items-center justify-center rounded-[var(--radius-box)] border border-base-300 bg-base-300 text-center" aria-hidden="true">
                            <span class="font-display text-xs uppercase tracking-[0.2em] text-primary font-bold">SRR</span>
                            <span class="mt-1 text-[10px] uppercase tracking-[0.14em] text-base-content/70">Aviso breve</span>
                        </div>
                    @endif

                    <div class="space-y-3">
                        <p class="text-sm text-base-content/90">
                            <strong class="font-semibold">{{ $brief->artist_name }}</strong>
                            @if ($brief->source_name)
                                <span class="text-base-content/70">· Fuente: {{ $brief->source_name }}</span>
                            @endif
                        </p>

                        <div>
                            <a href="{{ $brief->link_url }}" target="_blank" rel="noopener noreferrer"
                               class="inline-flex items-center gap-2 rounded-[var(--radius-box)] bg-primary px-4 py-2 text-xs font-semibold uppercase tracking-[0.14em] text-primary-content hover:opacity-90 transition-opacity">
                                <span>{{ $brief->link_label }}</span>
                                <span aria-hidden="true">&#8599;</span>
                            </a>
                        </div>
                    </div>
                </div>
            </article>
        </div>
    </section>
</x-layouts.site>

