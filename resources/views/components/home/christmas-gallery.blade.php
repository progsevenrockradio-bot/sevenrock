@props(['snapshot'])

<section id="navidad-con-actitud" class="christmas-gallery christmas-hero-stage__rail border-y border-base-300 bg-base-200 text-base-content xl:border-y-0 xl:border-r"
    x-data="christmasGallery(@js($snapshot), @js(route('christmas.state')))"
    x-show="items.length > 0" @if(empty($snapshot['items'])) style="display: none" @endif
    @keydown.escape.window="hidePreview(true)"
    aria-labelledby="christmas-gallery-title">
    <div class="christmas-gallery-inner mx-auto max-w-[1200px] px-4 sm:px-6 py-3 xl:flex xl:h-full xl:max-w-none xl:flex-col xl:items-center xl:justify-center xl:px-2.5 xl:py-4">
        <div class="relative mb-2 flex flex-wrap items-center justify-center gap-2 xl:mb-3 xl:w-full xl:flex-col">
            <h2 id="christmas-gallery-title" class="font-display text-base uppercase tracking-[0.08em] text-center xl:text-xs xl:leading-snug xl:tracking-[0.14em]">Navidad con actitud</h2>
            <div class="flex items-center gap-1.5 sm:absolute sm:right-0 xl:static xl:mt-1" x-show="items.length + upcoming.length > 1 && hasOverflow" x-cloak>
                <x-button type="button" appearance="ghost" size="xs" @click="scroll(-1)" aria-label="Ver homenajes anteriores">Anterior</x-button>
                <x-button type="button" appearance="ghost" size="xs" @click="scroll(1)" aria-label="Ver siguientes homenajes">Siguiente</x-button>
            </div>
        </div>

        <div class="christmas-gallery-strip overflow-x-auto pb-1 xl:w-full xl:overflow-x-hidden xl:overflow-y-auto xl:pb-0" x-ref="strip" @scroll.passive="hidePreview(true)">
            <div class="christmas-gallery-track flex w-max min-w-full items-start justify-center gap-3 xl:w-full xl:min-w-0 xl:flex-col xl:items-center xl:gap-3">
                <template x-for="item in items" :key="item.id">
                    <a :href="item.url"
                        @click.prevent="show(item, $event.currentTarget)"
                        @mouseenter="openPreview(item, $event.currentTarget)"
                        @mouseleave="scheduleHidePreview()"
                        @focus="openPreview(item, $event.currentTarget)"
                        @blur="scheduleHidePreview()"
                        class="christmas-gallery-item group block w-[108px] shrink-0 rounded-[var(--radius-box)] text-center focus-visible:outline-2 focus-visible:outline-primary"
                        :aria-label="'Ampliar homenaje a ' + item.artist + ', ' + item.date_label">
                        <span class="mx-auto block w-[104px] overflow-hidden rounded-[var(--radius-box)] border border-base-300 bg-base-300 transition-colors group-hover:border-primary/70 group-focus-visible:border-primary">
                            <img :src="item.thumbnail" :alt="item.artist" width="104" height="59" loading="lazy" decoding="async"
                                class="block aspect-video w-[104px] object-contain">
                        </span>
                        <span class="mt-1 block text-xs font-semibold leading-tight" x-text="item.artist"></span>
                        <span class="block text-[10px] leading-tight text-base-content/75" x-text="item.date_label + (item.is_today ? ' · Hoy' : '')"></span>
                    </a>
                </template>
                <template x-for="teaser in upcoming" :key="'upcoming-' + teaser.date">
                    <div class="christmas-gallery-item christmas-gallery-upcoming block w-[108px] shrink-0 text-center"
                        :aria-label="'Homenaje sorpresa disponible el ' + teaser.date_label">
                        <div class="christmas-mystery-art relative mx-auto flex aspect-video w-[104px] items-center justify-center overflow-hidden rounded-[var(--radius-box)] border border-base-300 bg-base-300" aria-hidden="true">
                            <span class="christmas-mystery-lights absolute inset-0"></span>
                            <span class="relative font-display text-3xl font-bold text-base-content">?</span>
                        </div>
                        <span class="mt-1 block text-xs font-semibold leading-tight">Próximamente</span>
                        <span class="block text-[10px] leading-tight text-base-content/75" x-text="teaser.date_label"></span>
                    </div>
                </template>
            </div>
        </div>

        <noscript>
            <div class="flex flex-wrap justify-center gap-4 text-center">
                @foreach ($snapshot['items'] as $item)
                    <a href="{{ $item['url'] }}" class="text-primary underline">{{ $item['artist'] }} · {{ $item['date_label'] }}</a>
                @endforeach
                @foreach ($snapshot['upcoming'] ?? [] as $teaser)
                    <span>Homenaje sorpresa · {{ $teaser['date_label'] }}</span>
                @endforeach
            </div>
        </noscript>
    </div>

    {{-- Previsualización flotante en escritorio (hover / foco), fuera del contenedor deslizable para evitar recortes --}}
    <div x-ref="preview"
        x-show="previewItem !== null"
        x-cloak
        @mouseenter="cancelHidePreview()"
        @mouseleave="scheduleHidePreview()"
        :class="previewVisible ? 'is-visible' : ''"
        :style="`left: ${previewX}px; top: ${previewY}px;`"
        class="christmas-preview-popover fixed z-50 w-[340px] max-w-[calc(100vw-24px)] rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-2 text-base-content"
        role="tooltip"
        aria-live="polite">
        <template x-if="previewItem">
            <div class="text-center">
                <div class="overflow-hidden rounded-[var(--radius-box)] bg-base-300">
                    <img :src="previewItem.image" :alt="'Vista previa ilustrada de ' + previewItem.artist" width="340" height="191" decoding="async"
                        class="block aspect-video w-full object-contain">
                </div>
                <p class="mt-1.5 text-xs font-semibold leading-tight" x-text="previewItem.artist"></p>
                <p class="text-[11px] leading-tight text-base-content/75" x-text="previewItem.date_label + (previewItem.is_today ? ' · Hoy' : '')"></p>
            </div>
        </template>
    </div>

    <dialog x-ref="dialog" @close="closed()" @click="if ($event.target === $refs.dialog) close()"
        @keydown.right.prevent="step(1)" @keydown.left.prevent="step(-1)"
        class="christmas-tribute-dialog rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-4 text-base-content"
        aria-labelledby="christmas-dialog-title" aria-describedby="christmas-dialog-credit">
        <div class="mb-3 flex items-center justify-between gap-4">
            <h3 id="christmas-dialog-title" class="font-display text-xl" x-text="selected?.artist"></h3>
            <x-button type="button" appearance="ghost" size="sm" @click="close()" autofocus>Cerrar</x-button>
        </div>
        <template x-if="selected">
            <div>
                <img :src="selected.image" :alt="'Homenaje navideño ilustrado a ' + selected.artist" width="1672" height="941"
                    class="christmas-tribute-full h-auto w-full object-contain">
                <p class="mt-3 text-sm" x-text="selected.date_label + ' · Homenaje ilustrado'"></p>
                <p class="mt-2" x-text="selected.dedication"></p>
                <p id="christmas-dialog-credit" class="mt-2 text-sm" x-text="selected.credit"></p>
                <a :href="selected.source" target="_blank" rel="noopener noreferrer" class="mt-2 inline-block text-base-content underline">Fuente de la frase</a>
                <div class="mt-3 flex justify-between gap-3" x-show="items.length > 1">
                    <x-button type="button" appearance="ghost" size="sm" @click="step(-1)">Anterior</x-button>
                    <x-button type="button" appearance="ghost" size="sm" @click="step(1)">Siguiente</x-button>
                </div>
            </div>
        </template>
    </dialog>
</section>
