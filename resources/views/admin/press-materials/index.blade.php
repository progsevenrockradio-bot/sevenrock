<x-layouts.admin :title="'Material de Prensa Privado - ' . $themeSettings->site_name">
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="font-display text-2xl sm:text-3xl uppercase tracking-wider text-base-content">Material de Prensa Privado</h1>
                <p class="mt-1 text-sm text-base-content/70">
                    Registro completo e independiente de enlaces detectados en noticias y lanzamientos, sin descargas históricas masivas ni IA.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="rounded-lg border px-3 py-1.5 {{ ! empty($storageStatus['ready']) ? 'border-success/30 bg-success/10 text-success' : 'border-warning/30 bg-warning/10 text-warning' }}">
                    R2 privado ({{ $storageStatus['prefix'] ?? 'prensa/materiales' }}/): {{ ! empty($storageStatus['ready']) ? 'Verificado' : 'Pendiente verificación Cloudflare' }}
                </span>
                <span class="rounded-lg border px-3 py-1.5 {{ config('services.press_materials.enabled') ? 'border-success/30 bg-success/10 text-success' : 'border-warning/30 bg-warning/10 text-warning' }}">
                    Descarga programada: {{ config('services.press_materials.enabled') ? 'Activa' : 'Desactivada por defecto' }}
                </span>
            </div>
        </div>

        @if(session('success'))
            <div class="rounded-[var(--radius-box)] border border-success/30 bg-success/10 px-4 py-3 text-xs text-success">
                {{ session('success') }}
            </div>
        @endif

        {{-- Resumen numérico --}}
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
            <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4">
                <div class="text-[10px] uppercase tracking-wider text-base-content/70">Total registrados</div>
                <div class="font-display text-2xl font-bold text-base-content mt-1">{{ $counts['total'] }}</div>
            </div>
            <div class="rounded-[var(--radius-box)] border border-success/30 bg-base-200 p-4">
                <div class="text-[10px] uppercase tracking-wider text-success">Descargados y comprobados</div>
                <div class="font-display text-2xl font-bold text-success mt-1">{{ $counts['downloaded'] }}</div>
            </div>
            <div class="rounded-[var(--radius-box)] border border-info/30 bg-base-200 p-4">
                <div class="text-[10px] uppercase tracking-wider text-info">Pendientes</div>
                <div class="font-display text-2xl font-bold text-info mt-1">{{ $counts['pending'] }}</div>
            </div>
            <div class="rounded-[var(--radius-box)] border border-warning/30 bg-base-200 p-4">
                <div class="text-[10px] uppercase tracking-wider text-warning">Requieren atención</div>
                <div class="font-display text-2xl font-bold text-warning mt-1">{{ $counts['attention'] }}</div>
            </div>
        </div>

        {{-- Matriz oficial declarada de servicios reconocidos vs descarga automática --}}
        <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-5 shadow-xl space-y-4">
            <div>
                <h2 class="font-display text-lg uppercase tracking-wider text-base-content">Matriz Declarada de Servicios y Capacidades</h2>
                <p class="mt-1 text-xs text-base-content/70">
                    Se distingue explícitamente entre detección de servicio, descarga automática comprobada y servicios que requieren autorización o intervención manual.
                </p>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-base-300 text-[10px] uppercase tracking-wider text-base-content/70">
                        <tr>
                            <th class="py-2 pr-4">Proveedor</th>
                            <th class="py-2 pr-4">Clasificación</th>
                            <th class="py-2 pr-4">Descarga automática</th>
                            <th class="py-2">Alcance documentado</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-base-300/60 text-base-content/85">
                        @foreach($matrix as $row)
                            <tr>
                                <td class="py-2 pr-4 font-semibold text-base-content whitespace-nowrap">{{ $row['label'] }}</td>
                                <td class="py-2 pr-4 text-base-content/70 whitespace-nowrap">{{ $row['category'] }}</td>
                                <td class="py-2 pr-4 whitespace-nowrap">
                                    @if($row['auto_download_supported'])
                                        <span class="rounded border border-success/30 bg-success/10 px-2 py-0.5 text-[10px] font-semibold text-success">Implementada (archivos indiv.)</span>
                                    @elseif($row['capability'] === \App\Models\PressMaterialLink::CAPABILITY_REVIEW_UNKNOWN)
                                        <span class="rounded border border-info/30 bg-info/10 px-2 py-0.5 text-[10px] font-semibold text-info">Inventariado para revisión</span>
                                    @else
                                        <span class="rounded border border-warning/30 bg-warning/10 px-2 py-0.5 text-[10px] font-semibold text-warning">Manual / autorización</span>
                                    @endif
                                </td>
                                <td class="py-2 text-base-content/85">{{ $row['scope_note'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Tabla de enlaces registrados --}}
        <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-5 shadow-xl space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="font-display text-lg uppercase tracking-wider text-base-content">Enlaces Registrados</h2>
                <form method="GET" action="{{ route('admin.press-materials.index') }}" class="flex flex-wrap items-center gap-2 text-xs">
                    <select name="status" class="rounded-lg border border-base-300 bg-base-100 px-2.5 py-1.5 text-base-content focus:border-primary focus:outline-none">
                        <option value="">Todos los estados</option>
                        <option value="pending" @selected($activeStatus === 'pending')>Pendiente</option>
                        <option value="downloaded_verified" @selected($activeStatus === 'downloaded_verified')>Descargado y comprobado</option>
                        <option value="auth_or_password_required" @selected($activeStatus === 'auth_or_password_required')>Requiere permiso o contraseña</option>
                        <option value="expired" @selected($activeStatus === 'expired')>Caducado</option>
                        <option value="temporary_failure" @selected($activeStatus === 'temporary_failure')>Fallo temporal</option>
                        <option value="integration_pending" @selected($activeStatus === 'integration_pending')>Pendiente integración</option>
                        <option value="rejected_format_or_size" @selected($activeStatus === 'rejected_format_or_size')>Rechazado formato/tamaño</option>
                    </select>
                    <button type="submit" class="rounded-lg border border-base-300 bg-base-300 hover:bg-base-100 px-3 py-1.5 text-base-content cursor-pointer transition-colors">Filtrar</button>
                </form>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-base-300 text-[10px] uppercase tracking-wider text-base-content/70">
                        <tr>
                            <th class="py-2 pr-4">Entrega</th>
                            <th class="py-2 pr-4">Proveedor</th>
                            <th class="py-2 pr-4">Enlace enmascarado</th>
                            <th class="py-2 pr-4">Estado</th>
                            <th class="py-2 pr-4">Motivo / Comprobación</th>
                            <th class="py-2 text-right">Acción</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-base-300/60 text-base-content/85">
                        @forelse($links as $link)
                            <tr>
                                <td class="py-3 pr-4 align-top">
                                    <a href="{{ $link->adminDeliveryUrl() }}" class="font-semibold text-base-content hover:text-primary transition-colors">
                                        {{ $link->deliveryTitle() }}
                                    </a>
                                    <div class="text-[10px] text-base-content/60 mt-0.5">
                                        Buzón: {{ $link->source_mailbox ?? '—' }} · {{ $link->seen_count }}×
                                    </div>
                                </td>
                                <td class="py-3 pr-4 align-top whitespace-nowrap">
                                    <div class="font-medium text-base-content">{{ data_get($link->metadata, 'provider_label', $link->provider) }}</div>
                                    <div class="text-[10px] text-base-content/70">{{ $link->capabilityLabel() }}</div>
                                </td>
                                <td class="py-3 pr-4 align-top max-w-xs xl:max-w-md font-mono text-[11px] break-all text-base-content/85">
                                    {{ $link->redacted_url }}
                                </td>
                                <td class="py-3 pr-4 align-top whitespace-nowrap">
                                    <span class="rounded border px-2 py-0.5 text-[10px] font-semibold {{ $link->statusBadgeClasses() }}">
                                        {{ $link->statusLabel() }}
                                    </span>
                                    <div class="text-[10px] text-base-content/60 mt-1">
                                        Intentos: {{ $link->attempts }}/{{ $link->max_attempts }}
                                    </div>
                                </td>
                                <td class="py-3 pr-4 align-top max-w-sm xl:max-w-lg text-[11px] text-base-content/85">
                                    {{ $link->last_result_reason }}
                                    @if($link->detected_mime)
                                        <div class="text-[10px] text-success mt-1">
                                            {{ $link->detected_mime }} · {{ $link->humanFileSize() }}
                                        </div>
                                    @endif
                                </td>
                                <td class="py-3 align-top text-right whitespace-nowrap">
                                    @if($link->status === \App\Models\PressMaterialLink::STATUS_DOWNLOADED_VERIFIED && $link->storage_path)
                                        <a href="{{ route('admin.press-materials.download', $link) }}" class="inline-flex items-center rounded-lg bg-primary hover:bg-primary/90 px-2.5 py-1 text-[11px] font-semibold text-primary-content transition-colors">
                                            Descargar
                                        </a>
                                    @elseif($link->provider_capability === \App\Models\PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD && ! $link->requires_manual_selection && $link->attempts < $link->max_attempts)
                                        <form action="{{ route('admin.press-materials.retry', $link) }}" method="POST" class="inline">
                                            @csrf
                                            <button type="submit" class="inline-flex items-center rounded-lg border border-info/30 bg-info/10 hover:bg-info/20 px-2.5 py-1 text-[11px] font-medium text-info cursor-pointer transition-colors">
                                                Reintentar
                                            </button>
                                        </form>
                                    @else
                                        <span class="text-[11px] text-base-content/60">Revisión</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="py-8 text-center text-base-content/60">
                                    Todavía no hay enlaces de material de prensa registrados.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if($links->hasPages())
                <div class="pt-2">{{ $links->links() }}</div>
            @endif
        </div>
    </div>
</x-layouts.admin>
