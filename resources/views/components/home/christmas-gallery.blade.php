@props(['snapshot'])

<section id="navidad-con-actitud" class="christmas-gallery border-y border-base-300 bg-base-200 text-base-content"
    x-data="christmasGallery(@js($snapshot), @js(route('christmas.state')))"
    x-show="items.length > 0" @if(empty($snapshot['items'])) style="display: none" @endif
    aria-labelledby="christmas-gallery-title">
    <div class="mx-auto max-w-[1200px] px-6 py-5">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            <h2 id="christmas-gallery-title" class="font-display text-lg">Navidad con actitud</h2>
            <div class="flex items-center gap-2" x-show="items.length > 1" x-cloak>
                <x-button type="button" appearance="ghost" size="xs" @click="scroll(-1)" aria-label="Ver homenajes anteriores">Anterior</x-button>
                <x-button type="button" appearance="ghost" size="xs" @click="scroll(1)" aria-label="Ver siguientes homenajes">Siguiente</x-button>
            </div>
        </div>
        <div class="christmas-gallery-strip flex gap-3 overflow-x-auto pb-2" x-ref="strip">
            <template x-for="item in items" :key="item.id">
                <a :href="item.url" @click.prevent="show(item, $event.currentTarget)"
                    class="christmas-gallery-item block shrink-0 rounded-[var(--radius-box)] focus-visible:outline-2 focus-visible:outline-primary"
                    :aria-label="'Ampliar homenaje a ' + item.artist + ', ' + item.date_label">
                    <img :src="item.thumbnail" :alt="item.artist" width="224" height="126" loading="lazy" decoding="async"
                        class="aspect-video w-40 rounded-[var(--radius-box)] object-contain bg-base-300">
                    <span class="mt-2 block text-sm font-semibold" x-text="item.artist"></span>
                    <span class="block text-xs" x-text="item.date_label + (item.is_today ? ' · Hoy' : '')"></span>
                </a>
            </template>
        </div>
        <noscript>
            <div class="flex flex-wrap gap-4">
                @foreach ($snapshot['items'] as $item)
                    <a href="{{ $item['url'] }}" class="text-primary underline">{{ $item['artist'] }} · {{ $item['date_label'] }}</a>
                @endforeach
            </div>
        </noscript>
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
