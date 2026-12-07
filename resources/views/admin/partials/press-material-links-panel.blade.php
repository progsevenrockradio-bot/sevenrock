@props([
    'links' => collect(),
    'deliveryLabel' => 'esta entrega',
])

@php
    $linksCollection = $links instanceof \Illuminate\Support\Collection ? $links : collect($links);
@endphp

<div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-5 sm:p-6 shadow-xl space-y-4">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-b border-base-300 pb-3">
        <div>
            <div class="flex items-center gap-2">
                <h2 class="font-display text-lg uppercase tracking-wider text-base-content">Material de Prensa Privado</h2>
                <span class="rounded-full border border-base-300 bg-base-300/60 px-2.5 py-0.5 text-[11px] font-semibold text-base-content">
                    {{ $linksCollection->count() }} {{ $linksCollection->count() === 1 ? 'enlace' : 'enlaces' }}
                </span>
            </div>
            <p class="mt-1 text-xs text-base-content/70">
                Inventario privado asociado a {{ $deliveryLabel }}. Nunca expone claves en páginas públicas ni otorga permiso de emisión.
            </p>
        </div>

        <a href="{{ route('admin.press-materials.index') }}" class="inline-flex items-center gap-1.5 rounded-lg border border-base-300 bg-base-100 px-3 py-1.5 text-xs font-medium text-base-content hover:bg-base-300/60 transition-colors shrink-0">
            <span>Matriz de servicios y buzón</span>
        </a>
    </div>

    @if($linksCollection->isEmpty())
        <div class="rounded-lg border border-base-300 bg-base-100 p-4 text-xs text-base-content/70">
            No se detectaron enlaces de descarga privada o plataformas de prensa en {{ $deliveryLabel }}.
        </div>
    @else
        <div class="space-y-3">
            @foreach($linksCollection as $link)
                @php
                    $providerLabel = data_get($link->metadata, 'provider_label', ucfirst(str_replace('_', ' ', (string) $link->provider)));
                    $mailboxes = is_array($link->seen_mailboxes) ? $link->seen_mailboxes : [];
                    $folderItems = is_array($link->folder_inventory) ? $link->folder_inventory : [];
                @endphp
                <div class="rounded-lg border border-base-300 bg-base-100 p-4 space-y-2.5">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="space-y-1 min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-xs font-semibold uppercase tracking-wide text-base-content">{{ $providerLabel }}</span>
                                <span class="rounded border px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wider {{ $link->statusBadgeClasses() }}">
                                    {{ $link->statusLabel() }}
                                </span>
                                <span class="rounded border border-base-300 bg-base-200 px-2 py-0.5 text-[10px] text-base-content/80">
                                    {{ $link->capabilityLabel() }}
                                </span>
                                @if($link->has_sensitive_token)
                                    <span class="rounded border border-warning/30 bg-warning/10 px-2 py-0.5 text-[10px] text-warning">
                                        Clave / token protegido
                                    </span>
                                @endif
                            </div>

                            <div class="text-[11px] font-mono text-base-content/85 break-all">
                                {{ $link->redacted_url }}
                            </div>

                            @if($link->link_label)
                                <div class="text-[11px] text-base-content/70">
                                    Referencia en correo: {{ $link->link_label }}
                                </div>
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center gap-2 shrink-0">
                            @if($link->status === \App\Models\PressMaterialLink::STATUS_DOWNLOADED_VERIFIED && $link->storage_path)
                                <a href="{{ route('admin.press-materials.download', $link) }}" class="inline-flex items-center gap-1.5 rounded-lg bg-primary hover:bg-primary/90 px-3 py-1.5 text-xs font-semibold text-primary-content transition-colors">
                                    Descargar privado ({{ $link->humanFileSize() ?? 'archivo' }})
                                </a>
                            @elseif($link->provider_capability === \App\Models\PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD && ! $link->requires_manual_selection && $link->attempts < $link->max_attempts)
                                <form action="{{ route('admin.press-materials.retry', $link) }}" method="POST" class="inline">
                                    @csrf
                                    <button type="submit" class="inline-flex items-center gap-1.5 rounded-lg border border-info/30 bg-info/10 hover:bg-info/20 px-3 py-1.5 text-xs font-medium text-info transition-colors cursor-pointer">
                                        Comprobar ahora
                                    </button>
                                </form>
                            @endif
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-4 gap-2 text-[11px] text-base-content/70 border-t border-base-300 pt-2">
                        <div>
                            <span class="text-base-content/60 uppercase">Intentos:</span>
                            <span class="text-base-content">{{ $link->attempts }}/{{ $link->max_attempts }}</span>
                        </div>
                        <div>
                            <span class="text-base-content/60 uppercase">Detección:</span>
                            <span class="text-base-content">{{ $link->first_seen_at?->format('d/m/Y H:i') ?? $link->created_at?->format('d/m/Y H:i') }}</span>
                            @if($link->seen_count > 1)
                                <span class="text-base-content/70">({{ $link->seen_count }}× en {{ count($mailboxes) }} buzones)</span>
                            @endif
                        </div>
                        <div>
                            <span class="text-base-content/60 uppercase">Caducidad / reintento:</span>
                            <span class="text-base-content">
                                @if($link->next_retry_at)
                                    Reintento {{ $link->next_retry_at->format('d/m H:i') }}
                                @elseif($link->expires_at)
                                    Caduca {{ $link->expires_at->format('d/m/Y') }}
                                @else
                                    —
                                @endif
                            </span>
                        </div>
                        <div>
                            <span class="text-base-content/60 uppercase">Archivo comprobado:</span>
                            <span class="text-base-content">
                                {{ $link->detected_mime ? $link->detected_mime . ($link->original_filename ? ' · ' . $link->original_filename : '') : 'Sin descarga local' }}
                            </span>
                        </div>
                    </div>

                    @if($link->last_result_reason)
                        <div class="text-xs text-base-content/85 bg-base-200 border border-base-300 rounded px-3 py-2">
                            <span class="text-base-content/60">Último resultado:</span> {{ $link->last_result_reason }}
                        </div>
                    @endif

                    @if($link->requires_manual_selection)
                        <div class="text-xs text-warning bg-warning/10 border border-warning/25 rounded px-3 py-2 space-y-1">
                            <div class="font-semibold">Carpeta múltiple o sin selección automática</div>
                            <div>No se ha seleccionado ningún disco ni archivo de forma arbitraria; requiere elección manual en el origen.</div>
                            @if($folderItems !== [])
                                <ul class="list-disc pl-5 text-[11px] text-warning">
                                    @foreach($folderItems as $folderItem)
                                        <li>{{ $folderItem }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
