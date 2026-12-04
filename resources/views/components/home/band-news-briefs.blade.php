@props(['briefs'])

@php
    $items = $briefs instanceof \Illuminate\Support\Collection ? $briefs->values() : collect($briefs)->values();
    $count = $items->count();
    $shouldAnimate = $count > 1;
@endphp

@if ($count > 0)
<section id="novedades-de-bandas"
    class="band-briefs-band bg-base-200 text-base-content py-3"
    x-data="{
        paused: false,
        togglePause() {
            this.paused = !this.paused;
        }
    }"
    aria-labelledby="band-briefs-heading">
    <div class="mx-auto max-w-[1200px] px-4 sm:px-6">
        <div class="band-briefs-shell flex flex-col gap-2 md:flex-row md:items-center md:gap-4 rounded-[var(--radius-box)] border border-base-300 bg-base-100/90 px-3 py-2">
            <div class="flex shrink-0 items-center justify-between gap-2 md:border-r md:border-base-300 md:pr-3">
                <div class="flex items-center gap-2">
                    <span class="inline-block h-2 w-2 rounded-full bg-primary" aria-hidden="true"></span>
                    <h2 id="band-briefs-heading" class="font-display text-xs uppercase tracking-[0.16em] text-base-content">
                        Novedades de bandas
                    </h2>
                </div>

                @if ($shouldAnimate)
                    <x-button type="button"
                        appearance="ghost"
                        size="xs"
                        @click="togglePause()"
                        ::aria-pressed="paused.toString()"
                        ::aria-label="paused ? 'Reanudar movimiento de novedades de bandas' : 'Pausar movimiento de novedades de bandas'">
                        <span x-text="paused ? 'Reanudar' : 'Pausar'">Pausar</span>
                    </x-button>
                @endif
            </div>

            <div class="band-briefs-viewport flex-1 min-w-0" tabindex="0" aria-label="Avisos breves de bandas">
                <div class="band-briefs-track {{ $shouldAnimate ? 'band-briefs-track--animate' : '' }}"
                     :class="paused ? 'band-briefs-track--paused' : ''">
                    @foreach ($items as $brief)
                        <div class="band-briefs-item flex items-center gap-2.5 pr-4 {{ !$loop->last || $shouldAnimate ? 'border-r border-base-300/70' : '' }}">
                            <div class="band-briefs-thumb overflow-hidden rounded-[var(--radius-box)] border border-base-300 bg-base-200 flex items-center justify-center">
                                @if (! empty($brief->thumbnail_url))
                                    <img src="{{ $brief->thumbnail_url }}"
                                         alt="{{ $brief->artist_name }}"
                                         width="46"
                                         height="46"
                                         loading="lazy"
                                         decoding="async"
                                         class="h-full w-full object-cover">
                                @else
                                    <div class="flex h-full w-full flex-col items-center justify-center bg-base-300 text-center" aria-hidden="true">
                                        <span class="font-display text-[10px] font-bold uppercase tracking-[0.16em] text-primary leading-none">SRR</span>
                                        <span class="mt-0.5 text-[8px] uppercase tracking-[0.1em] text-base-content/70 leading-none">Nota</span>
                                    </div>
                                @endif
                            </div>

                            <p class="max-w-[320px] sm:max-w-[380px] truncate text-xs text-base-content/90" title="{{ $brief->headline }}">
                                {{ $brief->headline }}
                            </p>

                            <a href="{{ $brief->link_url }}"
                               target="_blank"
                               rel="noopener noreferrer"
                               class="band-briefs-link inline-flex items-center gap-1 text-[11px] font-semibold uppercase tracking-[0.12em] text-primary hover:underline focus-visible:outline-2 focus-visible:outline-primary"
                               aria-label="{{ $brief->headline }} — {{ $brief->link_label }}">
                                <span>{{ $brief->link_label }}</span>
                                <span aria-hidden="true">&#8599;</span>
                            </a>
                        </div>
                    @endforeach

                    @if ($shouldAnimate)
                        @foreach ($items as $brief)
                            <div class="band-briefs-item band-briefs-clone flex items-center gap-2.5 pr-4 border-r border-base-300/70" aria-hidden="true">
                                <div class="band-briefs-thumb overflow-hidden rounded-[var(--radius-box)] border border-base-300 bg-base-200 flex items-center justify-center">
                                    @if (! empty($brief->thumbnail_url))
                                        <img src="{{ $brief->thumbnail_url }}"
                                             alt=""
                                             width="46"
                                             height="46"
                                             loading="lazy"
                                             decoding="async"
                                             class="h-full w-full object-cover">
                                    @else
                                        <div class="flex h-full w-full flex-col items-center justify-center bg-base-300 text-center">
                                            <span class="font-display text-[10px] font-bold uppercase tracking-[0.16em] text-primary leading-none">SRR</span>
                                            <span class="mt-0.5 text-[8px] uppercase tracking-[0.1em] text-base-content/70 leading-none">Nota</span>
                                        </div>
                                    @endif
                                </div>

                                <p class="max-w-[320px] sm:max-w-[380px] truncate text-xs text-base-content/90">
                                    {{ $brief->headline }}
                                </p>

                                <a href="{{ $brief->link_url }}"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   tabindex="-1"
                                   class="band-briefs-link inline-flex items-center gap-1 text-[11px] font-semibold uppercase tracking-[0.12em] text-primary hover:underline">
                                    <span>{{ $brief->link_label }}</span>
                                    <span>&#8599;</span>
                                </a>
                            </div>
                        @endforeach
                    @endif
                </div>
            </div>
        </div>
    </div>
</section>
@endif

