@props(['item'])
@php
    $canShare = $item instanceof \App\Models\NewRelease
        ? $item->isPubliclyAccessible()
        : (!$item->trashed() && $item->is_published && !in_array($item->status, ['draft','rejected'], true) && (!$item->published_at || !$item->published_at->isFuture()));
    $publicUrl = $canShare ? $item->url : null;
@endphp
@if($publicUrl)
    <span class="inline-flex items-center gap-2" x-data="{
        url: @js($publicUrl),
        copied: false,
        async copyLink() {
            try {
                if (!navigator.clipboard || !navigator.clipboard.writeText) throw new Error('unavailable');
                await navigator.clipboard.writeText(this.url);
                this.copied = true;
                setTimeout(() => this.copied = false, 2000);
            } catch (_) {
                window.prompt('Selecciona y copia el enlace público:', this.url);
            }
        }
    }">
        <x-button type="button" size="sm" appearance="ghost" color="neutral" @click="copyLink()" aria-label="Copiar enlace público de {{ $item->title }}" title="Copiar enlace público">
            <span x-text="copied ? 'Copiado' : 'Copiar enlace'">Copiar enlace</span>
        </x-button>
        <span class="sr-only" role="status" x-text="copied ? 'Enlace público copiado' : ''"></span>
    </span>
@endif
