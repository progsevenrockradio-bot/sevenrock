@php
    $visibleReleaseIds = $newReleases->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    $activeReleaseFiltersCount = ($filters['artist'] !== '' ? 1 : 0)
        + ($filters['sender'] !== '' ? 1 : 0)
        + ($filters['release_type'] !== '' ? 1 : 0)
        + (! empty($filters['date_from']) ? 1 : 0)
        + (! empty($filters['date_to']) ? 1 : 0);
@endphp
<x-layouts.admin :title="'Nuevos Lanzamientos - '.$themeSettings->site_name">
    <div
        x-data="{
            intakeOpen: @js((bool) request()->boolean('intake_panel')),
            pageIds: @js($visibleReleaseIds),
            selectedReleases: [],
            bulkTrashConfirmOpen: false,
            isSubmitting: false,
            rejectModalOpen: false,
            rejectAction: '',
            rejectTitle: '',
            manualApproveModalOpen: false,
            manualApproveAction: '',
            manualApproveTitle: '',
            manualApproveArtist: '',
            manualApproveWarnings: [],

            get allPageSelected() {
                return this.pageIds.length > 0 && this.pageIds.every(id => this.selectedReleases.includes(id));
            },

            togglePageSelection() {
                if (this.allPageSelected) {
                    this.selectedReleases = [];
                } else {
                    this.selectedReleases = [...this.pageIds];
                }
            },

            toggleRelease(releaseId) {
                const id = Number(releaseId);
                if (this.selectedReleases.includes(id)) {
                    this.selectedReleases = this.selectedReleases.filter(item => item !== id);
                } else {
                    this.selectedReleases.push(id);
                }
            },

            clearSelection() {
                this.selectedReleases = [];
            }
        }"
        class="space-y-5 min-w-0"
    >
        @if ((session('status') || session('success')) && !session('trash_bulk_results'))
            <div class="flex items-center justify-between gap-3 rounded-[var(--radius-box)] border border-success/35 bg-success/10 px-4 py-3 text-sm text-success">
                <span>{{ session('status') ?? session('success') }}</span>
                <button type="button" @click="$el.parentElement.remove()" class="text-success hover:opacity-80 text-xs cursor-pointer" aria-label="Cerrar aviso">✕</button>
            </div>
        @endif

        @if ((session('error') && !session('trash_bulk_results')) || $errors->any())
            <div class="rounded-[var(--radius-box)] border border-error/35 bg-error/10 px-4 py-3 text-sm text-error space-y-1">
                @if (session('error') && !session('trash_bulk_results'))
                    <div>{{ session('error') }}</div>
                @endif
                @foreach ($errors->all() as $err)
                    <div>{{ $err }}</div>
                @endforeach
            </div>
        @endif

        {{-- Reporte de envío masivo a la papelera --}}
        @if (session('trash_bulk_results'))
            @php
                $trashReport = session('trash_bulk_results');
                $movedTrashCount = (int) ($trashReport['moved_count'] ?? 0);
                $failedTrashItems = (array) ($trashReport['failed'] ?? []);
                $failedTrashCount = count($failedTrashItems);
            @endphp
            <section class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-4 sm:p-5 shadow-xl space-y-3" role="status">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-base-300 pb-3">
                    <div class="flex items-center gap-2.5">
                        <span class="h-2.5 w-2.5 rounded-full {{ $failedTrashCount > 0 ? 'bg-warning' : 'bg-success' }}"></span>
                        <h2 class="font-display text-sm font-semibold uppercase tracking-wider text-base-content">
                            Resultado del envío a la papelera
                        </h2>
                    </div>
                    <div class="flex items-center gap-2">
                        <x-button size="xs" appearance="outline" color="primary" :href="route('admin.content-trash.index', ['kind' => 'releases'])">
                            Abrir papelera ({{ $movedTrashCount }})
                        </x-button>
                        <button type="button" @click="$el.closest('section').remove()" class="text-xs text-base-content/70 hover:text-base-content px-2 py-1 cursor-pointer">✕ Cerrar</button>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                    <div class="rounded-[var(--radius-field)] border {{ $movedTrashCount > 0 ? 'border-success/35 bg-success/10 text-success' : 'border-base-300 bg-base-200 text-base-content/70' }} p-3">
                        <div class="text-[10px] font-bold uppercase tracking-wider">Movidos a la papelera</div>
                        <div class="mt-1 font-display text-2xl font-bold">{{ $movedTrashCount }}</div>
                        <div class="mt-0.5 text-[11px] opacity-85">Retirados como borrador reversible, sin publicar ni enviar avisos.</div>
                    </div>
                    <div class="rounded-[var(--radius-field)] border {{ $failedTrashCount > 0 ? 'border-warning/35 bg-warning/10 text-warning' : 'border-base-300 bg-base-200 text-base-content/70' }} p-3">
                        <div class="text-[10px] font-bold uppercase tracking-wider">No pudieron moverse</div>
                        <div class="mt-1 font-display text-2xl font-bold">{{ $failedTrashCount }}</div>
                        <div class="mt-0.5 text-[11px] opacity-85">{{ $failedTrashCount > 0 ? 'Revisa el detalle inferior.' : 'Sin incidencias en la selección.' }}</div>
                    </div>
                </div>

                @if ($failedTrashCount > 0)
                    <div class="rounded-[var(--radius-field)] border border-warning/30 bg-base-200 p-3 space-y-1.5 text-xs">
                        <div class="font-semibold text-warning">Lanzamientos que no pudieron moverse:</div>
                        <ul class="space-y-1 text-base-content/85">
                            @foreach ($failedTrashItems as $fItem)
                                <li class="flex flex-wrap items-baseline gap-2">
                                    <span class="font-mono text-[11px] px-1.5 py-0.5 rounded-[var(--radius-field)] bg-base-100 border border-base-300">#{{ $fItem['id'] }}</span>
                                    <span class="font-medium text-base-content">{{ $fItem['title'] ?? 'Lanzamiento' }}</span>
                                    <span class="text-base-content/70">— {{ $fItem['reason'] ?? 'No procesado' }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </section>
        @endif

        {{-- 1. Cabecera Principal: Título, descripción y acción primaria --}}
        <header class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0 space-y-1">
                <h1 class="font-display text-2xl sm:text-3xl uppercase tracking-wider text-base-content">
                    Bandeja de Nuevos Lanzamientos
                </h1>
                <p class="text-sm text-base-content/70 max-w-3xl">
                    Revisión unificada de propuestas por correo, maquetas de /submissions y altas manuales.
                </p>
            </div>

            <div class="flex items-center gap-2.5 shrink-0">
                <x-button size="sm" color="primary" :href="route('admin.new-releases.create')">
                    + Nuevo Lanzamiento
                </x-button>
            </div>
        </header>

        {{-- 2. Barra Secundaria Ordenada: Estado de recepción por correo y Papelera de lanzamientos --}}
        <nav aria-label="Herramientas de lanzamientos" class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-3 shadow-lg flex flex-wrap items-center justify-between gap-2.5 text-xs">
            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    @click="intakeOpen = !intakeOpen"
                    :aria-expanded="intakeOpen ? 'true' : 'false'"
                    class="inline-flex items-center gap-2 h-8 px-3 rounded-[var(--radius-field)] border {{ $intakeSettings['enabled'] ? 'border-success/40 bg-success/15 text-success' : 'border-base-300 bg-base-200 text-base-content/85 hover:text-base-content' }} text-xs font-semibold transition-colors cursor-pointer"
                >
                    <span class="h-2 w-2 rounded-full {{ $intakeSettings['enabled'] ? 'bg-success' : 'bg-base-content/40' }}"></span>
                    <span>Recepción por correo ({{ $intakeSettings['enabled'] ? 'Activa' : 'Desactivada' }})</span>
                    <span class="text-[10px] opacity-75">· {{ $intakeSenders->count() }} remitentes</span>
                </button>

                <x-button size="sm" appearance="outline" color="primary" :href="route('admin.content-trash.index', ['kind' => 'releases'])">
                    Papelera de lanzamientos
                </x-button>
            </div>

            <div class="text-[11px] text-base-content/65">
                {{ $newReleases->total() }} {{ $newReleases->total() === 1 ? 'registro' : 'registros' }} en la pestaña actual
            </div>
        </nav>

        {{-- Panel plegable: Configuración independiente de recepción por correo (Piloto) --}}
        <section x-show="intakeOpen" x-cloak class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-4 sm:p-5 space-y-5 shadow-xl">
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-base-300 pb-3">
                <div>
                    <h2 class="font-display text-lg uppercase tracking-wider text-base-content">Recepción por correo de lanzamientos (Piloto independiente)</h2>
                    <p class="text-xs text-base-content/70 mt-0.5">Modo estrictamente solo lectura (FT_PEEK). No modifica banderas, no descarga adjuntos ni publica automáticamente. Separado de DV-1 y de programas externos.</p>
                </div>
                <button type="button" @click="intakeOpen = false" class="text-xs text-base-content/70 hover:text-base-content cursor-pointer">Cerrar ✕</button>
            </div>

            <form action="{{ route('admin.new-releases.intake.settings') }}" method="POST" class="grid gap-4 md:grid-cols-4 items-end">
                @csrf
                <div>
                    <label class="block text-[11px] uppercase tracking-wider text-base-content/70 mb-1">Buzón receptor</label>
                    <input type="email" name="mailbox_email" value="{{ old('mailbox_email', $intakeSettings['mailbox_email']) }}" placeholder="lanzamientos@ejemplo.com" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-3 text-xs text-base-content">
                </div>
                <div>
                    <label class="block text-[11px] uppercase tracking-wider text-base-content/70 mb-1">Fecha inicio de consulta</label>
                    <input type="date" name="since_date" value="{{ old('since_date', $intakeSettings['since_date']) }}" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-3 text-xs text-base-content">
                </div>
                <div class="space-y-1.5 text-xs text-base-content/85">
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" name="enabled" value="1" @checked($intakeSettings['enabled']) class="rounded border-base-300 bg-base-200 accent-primary">
                        <span>Activar recepción piloto</span>
                    </label>
                    <x-checkbox name="promoter_email_enabled" value="1" label="Avisar al promotor después de publicar" :checked="old('promoter_email_enabled', $intakeSettings['promoter_email_enabled'])" description="Solo al remitente autenticado y autorizado del correo original. Una vez por lanzamiento." />
                    <x-checkbox name="telegram_enabled" value="1" label="Resúmenes de lanzamientos por Telegram" :checked="old('telegram_enabled', $intakeSettings['telegram_enabled'])" description="Avisa de propuestas pendientes y resultados de publicación. No publica automáticamente." />
                    <label class="flex items-center gap-2 cursor-pointer text-base-content/70">
                        <input type="checkbox" name="use_external_ai" value="1" @checked($intakeSettings['use_external_ai']) class="rounded border-base-300 bg-base-200 accent-primary">
                        <span>Usar IA externa (desactivado por defecto)</span>
                    </label>
                </div>
                <div>
                    <x-button type="submit" size="sm" color="primary" class="w-full h-9">Guardar configuración</x-button>
                </div>
            </form>

            {{-- Remitentes autorizados --}}
            <div class="border-t border-base-300 pt-4 space-y-3">
                <h3 class="text-xs font-semibold uppercase tracking-wider text-base-content/80">Remitentes autorizados ({{ $intakeSenders->count() }})</h3>
                <form action="{{ route('admin.new-releases.intake.senders.store') }}" method="POST" class="grid gap-3 md:grid-cols-5 items-end">
                    @csrf
                    <div>
                        <label class="block text-[10px] uppercase text-base-content/70 mb-1">Correo remitente</label>
                        <input type="email" name="email" required placeholder="prensa@sello.com" class="w-full h-8 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2.5 text-xs text-base-content">
                    </div>
                    <div>
                        <label class="block text-[10px] uppercase text-base-content/70 mb-1">Artista, sello o agencia</label>
                        <input type="text" name="entity_name" required placeholder="Ej. Ripple Music" class="w-full h-8 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2.5 text-xs text-base-content">
                    </div>
                    <div>
                        <label class="block text-[10px] uppercase text-base-content/70 mb-1">Tipo</label>
                        <select name="entity_type" class="w-full h-8 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2.5 text-xs text-base-content">
                            @foreach ($entityTypes as $typeKey => $typeLabel)
                                <option value="{{ $typeKey }}">{{ $typeLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-[10px] uppercase text-base-content/70 mb-1">Notas (opcional)</label>
                        <input type="text" name="notes" placeholder="Piloto inicial" class="w-full h-8 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2.5 text-xs text-base-content">
                    </div>
                    <div>
                        <x-button type="submit" size="sm" appearance="base-200" color="neutral" class="w-full">+ Añadir remitente</x-button>
                    </div>
                </form>

                @if ($intakeSenders->isNotEmpty())
                    <div class="overflow-x-auto rounded-[var(--radius-field)] border border-base-300">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-base-200 text-[10px] uppercase text-base-content/70">
                                <tr>
                                    <th class="px-3 py-2">Remitente</th>
                                    <th class="px-3 py-2">Entidad</th>
                                    <th class="px-3 py-2">Estado</th>
                                    <th class="px-3 py-2 text-right">Acciones</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-base-300 text-base-content/85">
                                @foreach ($intakeSenders as $senderItem)
                                    <tr>
                                        <td class="px-3 py-2 font-mono">{{ $senderItem->email }}</td>
                                        <td class="px-3 py-2">{{ $senderItem->entity_name }} <span class="text-base-content/60">({{ $senderItem->entityTypeLabel() }})</span></td>
                                        <td class="px-3 py-2">
                                            <span class="rounded-full px-2 py-0.5 text-[10px] {{ $senderItem->is_active ? 'bg-success/15 text-success border border-success/30' : 'bg-base-200 text-base-content/70 border border-base-300' }}">
                                                {{ $senderItem->is_active ? 'Activo' : 'Pausado' }}
                                            </span>
                                        </td>
                                        <td class="px-3 py-2 text-right space-x-2">
                                            <form action="{{ route('admin.new-releases.intake.senders.toggle', $senderItem) }}" method="POST" class="inline">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit" class="text-xs text-info hover:underline cursor-pointer">{{ $senderItem->is_active ? 'Pausar' : 'Activar' }}</button>
                                            </form>
                                            <form action="{{ route('admin.new-releases.intake.senders.destroy', $senderItem) }}" method="POST" class="inline">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="text-xs text-error hover:underline cursor-pointer">Quitar</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </section>

        {{-- 3. Pestañas y Filtros con Jerarquía Clara --}}
        <section class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-3 sm:p-4 shadow-xl space-y-3.5">
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2" role="tablist" aria-label="Estados de Nuevos Lanzamientos">
                @foreach ([
                    'pending_review' => ['label' => 'Por revisar', 'desc' => 'Propuestas pendientes de validación', 'active' => 'border-primary bg-primary/15 text-base-content', 'pillActive' => 'bg-primary text-primary-content', 'pillIdle' => 'bg-base-100 text-warning border border-base-300'],
                    'published' => ['label' => 'Publicados', 'desc' => 'Visibles en el catálogo público', 'active' => 'border-success/60 bg-success/15 text-base-content', 'pillActive' => 'bg-success text-success-content', 'pillIdle' => 'bg-base-100 text-success border border-base-300'],
                    'rejected' => ['label' => 'Rechazados', 'desc' => 'Descartados con motivo registrado', 'active' => 'border-error/60 bg-error/15 text-base-content', 'pillActive' => 'bg-error text-error-content', 'pillIdle' => 'bg-base-100 text-error border border-base-300'],
                ] as $tabKey => $tabMeta)
                    <a
                        href="{{ route('admin.new-releases.index', array_merge(request()->except('page'), ['tab' => $tabKey])) }}"
                        role="tab"
                        aria-selected="{{ $tab === $tabKey ? 'true' : 'false' }}"
                        class="flex items-center justify-between rounded-[var(--radius-field)] px-3.5 py-2.5 text-xs font-semibold transition-all border {{ $tab === $tabKey ? $tabMeta['active'] : 'border-base-300 bg-base-200/70 text-base-content/75 hover:bg-base-200 hover:text-base-content' }}"
                    >
                        <div class="min-w-0">
                            <div class="uppercase tracking-wider">{{ $tabMeta['label'] }}</div>
                            <div class="text-[11px] font-normal text-base-content/65 truncate">{{ $tabMeta['desc'] }}</div>
                        </div>
                        <span class="ml-2 rounded-full px-2.5 py-0.5 font-display text-sm {{ $tab === $tabKey ? $tabMeta['pillActive'] : $tabMeta['pillIdle'] }}">
                            {{ $counts[$tabKey] ?? 0 }}
                        </span>
                    </a>
                @endforeach
            </div>

            {{-- Buscador y filtros (desplegables en móvil) --}}
            <form method="GET" action="{{ route('admin.new-releases.index') }}" class="border-t border-base-300 pt-3 text-xs space-y-3 md:space-y-0 md:grid md:grid-cols-12 md:gap-3 md:items-end">
                <input type="hidden" name="tab" value="{{ $tab }}">

                <div class="md:col-span-3">
                    <label for="releases-q-input" class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Buscar</label>
                    <div class="flex gap-2">
                        <input
                            id="releases-q-input"
                            type="text"
                            name="q"
                            value="{{ $filters['q'] }}"
                            placeholder="Título, artista, Message-ID..."
                            class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-3 text-xs text-base-content placeholder:text-base-content/45 focus:border-primary focus:outline-none"
                        >
                        <button type="submit" class="md:hidden h-9 px-3 rounded-[var(--radius-field)] bg-primary text-primary-content text-xs font-semibold shrink-0">
                            Buscar
                        </button>
                    </div>
                </div>

                {{-- Móvil: filtros adicionales plegables --}}
                <details class="md:hidden rounded-[var(--radius-field)] border border-base-300 bg-base-200 p-2.5" @if($activeReleaseFiltersCount > 0) open @endif>
                    <summary class="cursor-pointer font-semibold text-xs text-base-content flex items-center justify-between">
                        <span>Filtros avanzados @if($activeReleaseFiltersCount > 0) ({{ $activeReleaseFiltersCount }} activos) @endif</span>
                        <span class="text-base-content/60">▼</span>
                    </summary>
                    <div class="mt-3 space-y-2.5">
                        <div>
                            <label class="block text-[10px] uppercase tracking-wider text-base-content/70 mb-1">Artista</label>
                            <input type="text" name="artist" value="{{ $filters['artist'] }}" placeholder="Nombre banda/artista" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 text-xs text-base-content">
                        </div>
                        <div>
                            <label class="block text-[10px] uppercase tracking-wider text-base-content/70 mb-1">Remitente</label>
                            <input type="text" name="sender" value="{{ $filters['sender'] }}" placeholder="correo@sello.com" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 text-xs text-base-content">
                        </div>
                        <div>
                            <label class="block text-[10px] uppercase tracking-wider text-base-content/70 mb-1">Tipo</label>
                            <select name="release_type" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-2.5 text-xs text-base-content">
                                <option value="">Todos</option>
                                @foreach ($releaseTypes as $typeKey => $typeLabel)
                                    <option value="{{ $typeKey }}" @selected($filters['release_type'] === $typeKey)>{{ $typeLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label class="block text-[10px] uppercase tracking-wider text-base-content/70 mb-1">Desde</label>
                                <input type="date" name="date_from" value="{{ $filters['date_from'] }}" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-2 text-xs text-base-content">
                            </div>
                            <div>
                                <label class="block text-[10px] uppercase tracking-wider text-base-content/70 mb-1">Hasta</label>
                                <input type="date" name="date_to" value="{{ $filters['date_to'] }}" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-2 text-xs text-base-content">
                            </div>
                        </div>
                        <div class="flex gap-2 pt-1">
                            <x-button type="submit" size="sm" color="primary" class="flex-1">Filtrar</x-button>
                            <x-button size="sm" appearance="base-100" color="neutral" :href="route('admin.new-releases.index', ['tab' => $tab])">Limpiar</x-button>
                        </div>
                    </div>
                </details>

                {{-- Escritorio: filtros en rejilla --}}
                <div class="hidden md:block md:col-span-2">
                    <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Artista</label>
                    <input type="text" name="artist" value="{{ $filters['artist'] }}" placeholder="Banda o artista" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-3 text-xs text-base-content focus:border-primary focus:outline-none">
                </div>
                <div class="hidden md:block md:col-span-2">
                    <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Remitente</label>
                    <input type="text" name="sender" value="{{ $filters['sender'] }}" placeholder="correo@sello.com" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-3 text-xs text-base-content focus:border-primary focus:outline-none">
                </div>
                <div class="hidden md:block md:col-span-1">
                    <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Tipo</label>
                    <select name="release_type" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2 text-xs text-base-content focus:border-primary focus:outline-none">
                        <option value="">Todos</option>
                        @foreach ($releaseTypes as $typeKey => $typeLabel)
                            <option value="{{ $typeKey }}" @selected($filters['release_type'] === $typeKey)>{{ $typeLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="hidden md:grid md:col-span-2 grid-cols-2 gap-1.5">
                    <div>
                        <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Desde</label>
                        <input type="date" name="date_from" value="{{ $filters['date_from'] }}" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2 text-xs text-base-content focus:border-primary focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Hasta</label>
                        <input type="date" name="date_to" value="{{ $filters['date_to'] }}" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2 text-xs text-base-content focus:border-primary focus:outline-none">
                    </div>
                </div>
                <div class="hidden md:flex md:col-span-2 items-center gap-2">
                    <x-button type="submit" size="sm" color="primary" class="flex-1 h-9">Filtrar</x-button>
                    <x-button size="sm" appearance="base-200" color="neutral" :href="route('admin.new-releases.index', ['tab' => $tab])" class="h-9">Limpiar</x-button>
                </div>
            </form>
        </section>

        {{-- 4. Barra de Selección de Página Visible y Acción Masiva a Papelera --}}
        @if ($newReleases->count() > 0)
            <div data-visible-page-ids="{{ json_encode($visibleReleaseIds) }}" class="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-box)] border border-base-300 bg-base-100 px-4 py-2.5 text-xs">
                <label class="inline-flex items-center gap-2.5 cursor-pointer select-none font-medium text-base-content">
                    <input
                        type="checkbox"
                        :checked="allPageSelected"
                        @change="togglePageSelection()"
                        class="h-4 w-4 rounded border-base-300 bg-base-200 accent-primary cursor-pointer"
                    >
                    <span>Seleccionar página ({{ $newReleases->count() }} visibles en página {{ $newReleases->currentPage() }})</span>
                </label>

                <div class="text-base-content/65 text-[11px]">
                    <span x-show="selectedReleases.length === 0">Ningún lanzamiento seleccionado</span>
                    <span x-show="selectedReleases.length > 0" x-cloak class="font-semibold text-base-content">
                        <span x-text="selectedReleases.length"></span> de {{ $newReleases->count() }} seleccionados en esta página
                    </span>
                </div>
            </div>
        @endif

        <div
            x-show="selectedReleases.length > 0"
            x-cloak
            x-transition:enter="transition ease-out duration-150"
            x-transition:enter-start="opacity-0 -translate-y-1"
            x-transition:enter-end="opacity-100 translate-y-0"
            class="sticky top-20 z-30 rounded-[var(--radius-box)] border border-primary/50 bg-base-100 shadow-2xl p-3.5 flex flex-wrap items-center justify-between gap-3"
        >
            <div class="flex items-center gap-2.5">
                <span class="px-2.5 py-1 bg-primary text-primary-content text-xs font-bold rounded-[var(--radius-field)]">
                    <span x-text="selectedReleases.length"></span> SELECCIONADOS
                </span>
                <span class="text-xs text-base-content/70 hidden sm:inline">Solo afecta a los lanzamientos marcados de la página actual.</span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    @click="bulkTrashConfirmOpen = true"
                    :disabled="isSubmitting || selectedReleases.length === 0"
                    class="h-8 px-3 rounded-[var(--radius-field)] border border-error/50 bg-error/15 text-error hover:bg-error/25 text-xs font-semibold transition-colors disabled:opacity-50 inline-flex items-center gap-1.5 cursor-pointer"
                >
                    <span>🗑️ Enviar seleccionados a la papelera</span>
                </button>

                <button
                    type="button"
                    @click="clearSelection()"
                    class="h-8 px-2.5 text-xs text-base-content/70 hover:text-base-content cursor-pointer"
                >
                    Limpiar
                </button>
            </div>
        </div>

        {{-- 5A. Vista Móvil / Tablet Compacta (< lg): Título, Estado y Acción Principal primero --}}
        <div class="lg:hidden space-y-3">
            @forelse ($newReleases as $release)
                @php
                    $missing = $release->missingFieldsSummary();
                    $approvalWarnings = $tab === 'pending_review' ? $release->editorialApprovalWarnings() : [];
                    $senderEmail = $release->source_sender_email ?: $release->author_email;
                    $canApproveBroadcast = $tab === 'published'
                        && $release->audio_path
                        && $release->origin !== 'submission'
                        && ! $release->isBroadcastDelivered()
                        && $release->security_status !== 'approved_for_broadcast'
                        && ! $release->hasSecurityHold()
                        && ! $release->isUnderActiveEmbargo();
                @endphp
                <article class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-3.5 shadow-lg space-y-3 min-w-0">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <input
                                type="checkbox"
                                value="{{ $release->id }}"
                                :checked="selectedReleases.includes({{ $release->id }})"
                                @change="toggleRelease({{ $release->id }})"
                                aria-label="Seleccionar {{ $release->title }}"
                                class="h-4 w-4 rounded border-base-300 bg-base-200 accent-primary cursor-pointer"
                            >
                            @if ($tab === 'published')
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-success/15 text-success border border-success/35">PUBLICADO</span>
                            @elseif ($tab === 'rejected')
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-error/15 text-error border border-error/35">RECHAZADO</span>
                            @else
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-warning/15 text-warning border border-warning/35">POR REVISAR</span>
                            @endif

                            <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold uppercase bg-base-200 text-base-content/80 border border-base-300">
                                {{ $release->releaseTypeLabel() }}
                            </span>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5">
                            @if ($release->isUnderActiveEmbargo())
                                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-warning/15 text-warning border border-warning/35">⏳ Embargo</span>
                            @endif
                            @if ($release->security_status === 'held_security')
                                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-error/15 text-error border border-error/35">🔒 Retención</span>
                            @endif
                        </div>
                    </div>

                    <div class="flex items-start gap-3 min-w-0">
                        @if ($release->cover_image)
                            <img src="{{ $release->cover_image_url }}" alt="" class="h-12 w-12 shrink-0 rounded-[var(--radius-field)] object-cover border border-base-300 bg-base-200">
                        @else
                            <div class="h-12 w-12 shrink-0 rounded-[var(--radius-field)] border border-base-300 bg-base-200 flex items-center justify-center text-[10px] text-base-content/50 font-mono">
                                Sin img
                            </div>
                        @endif
                        <div class="min-w-0 flex-1">
                            <div class="font-semibold text-base-content text-sm break-words">{{ $release->title }}</div>
                            <div class="text-xs text-base-content/75 break-words">{{ $release->artist_name }}</div>
                            @if ($tab === 'pending_review' && count($missing) > 0)
                                <div class="mt-1 text-[11px] text-warning">Falta: {{ implode(', ', $missing) }}</div>
                            @endif
                        </div>
                    </div>

                    {{-- Acciones principales en móvil --}}
                    <div class="flex flex-wrap items-center gap-2 pt-1">
                        @if ($tab === 'pending_review')
                            @if (count($approvalWarnings) > 0)
                                <x-button
                                    type="button"
                                    size="sm"
                                    color="warning"
                                    appearance="soft"
                                    x-on:click="manualApproveModalOpen = true; manualApproveAction = '{{ route('admin.new-releases.approve', $release) }}'; manualApproveTitle = @js($release->title); manualApproveArtist = @js($release->artist_name); manualApproveWarnings = @js($approvalWarnings)"
                                >
                                    Aprobar con advertencias
                                </x-button>
                            @else
                                <form action="{{ route('admin.new-releases.approve', $release) }}" method="POST" class="inline">
                                    @csrf
                                    <x-button type="submit" size="sm" color="success">Aprobar</x-button>
                                </form>
                            @endif
                            <x-button
                                type="button"
                                size="sm"
                                color="error"
                                appearance="soft"
                                x-on:click="rejectModalOpen = true; rejectAction = '{{ route('admin.new-releases.reject', $release) }}'; rejectTitle = @js($release->title)"
                            >
                                Rechazar
                            </x-button>
                        @else
                            <form action="{{ route('admin.new-releases.return-to-review', $release) }}" method="POST" class="inline">
                                @csrf
                                <x-button type="submit" size="sm" color="warning" appearance="soft">A revisión</x-button>
                            </form>
                        @endif

                        <x-button size="sm" appearance="outline" color="neutral" :href="route('admin.new-releases.edit', $release)">
                            Editar
                        </x-button>
                    </div>

                    {{-- Desplegable accesible con detalles y acciones secundarias --}}
                    <details class="rounded-[var(--radius-field)] border border-base-300 bg-base-200/70 p-2.5 text-xs">
                        <summary class="cursor-pointer font-medium text-base-content/85 flex items-center justify-between">
                            <span>Detalles para decidir y más acciones</span>
                            <span class="text-base-content/55">▼</span>
                        </summary>
                        <div class="mt-2.5 space-y-2.5 border-t border-base-300 pt-2.5">
                            <div class="grid grid-cols-2 gap-2 text-[11px] text-base-content/75">
                                <div class="min-w-0">
                                    <span class="text-base-content/55 block">Origen y remitente:</span>
                                    <strong class="text-base-content block">{{ $release->origin ?? 'unknown' }}</strong>
                                    @if ($senderEmail)
                                        <span class="font-mono text-[10px] break-all">{{ $senderEmail }}</span>
                                    @endif
                                </div>
                                <div class="space-y-0.5">
                                    @if ($release->received_at)
                                        <div><span class="text-base-content/55">Recibido:</span> {{ $release->received_at->format('d/m/Y') }}</div>
                                    @endif
                                    <div><span class="text-base-content/55">Anunciado:</span> {{ $release->announced_at ? $release->announced_at->format('d/m/Y') : 'No indicada' }}</div>
                                    <div>
                                        <span class="text-base-content/55">{{ $release->released_at?->isFuture() ? 'Previsto:' : 'Lanzamiento:' }}</span>
                                        <span class="{{ $release->released_at?->isFuture() ? 'text-warning font-medium' : 'text-base-content' }}">
                                            {{ $release->released_at ? $release->released_at->format('d/m/Y') : 'No registrada' }}
                                        </span>
                                    </div>
                                    @if ($release->published_at)
                                        <div><span class="text-base-content/55">Publicado:</span> {{ $release->published_at->format('d/m/Y') }}</div>
                                    @endif
                                </div>
                            </div>

                            @if ($release->isUnderActiveEmbargo())
                                <div class="rounded-[var(--radius-field)] border border-warning/35 bg-warning/10 p-2 text-[11px] text-warning">
                                    ⏳ Embargo{{ $release->embargo_until ? ' hasta ' . $release->embargo_until->format('d/m/Y H:i') : ' indefinido' }}
                                </div>
                            @endif

                            @if ($release->rejection_reason && $tab === 'rejected')
                                <div class="rounded-[var(--radius-field)] border border-error/35 bg-error/10 p-2 text-[11px] text-error break-words">
                                    <strong>Motivo:</strong> {{ $release->rejection_reason }}
                                </div>
                            @endif

                            @if ($release->reviewer)
                                <div class="text-[11px] text-base-content/60">Revisado por {{ $release->reviewer->name }}</div>
                            @endif

                            @if ($release->manual_approved_at)
                                <div class="rounded-[var(--radius-field)] border border-warning/35 bg-warning/10 p-2 text-[11px] text-warning space-y-1">
                                    <div class="font-semibold">Aprobación manual con advertencias ({{ $release->manual_approved_at->format('d/m/Y H:i') }})</div>
                                    <div>Por: {{ $release->manualApprover?->name ?? $release->reviewer?->name ?? 'Administrador' }}</div>
                                    @if (! empty($release->manual_approval_warnings))
                                        <ul class="list-disc list-inside text-[10px]">
                                            @foreach ($release->manual_approval_warnings as $acceptedWarning)
                                                <li>{{ $acceptedWarning }}</li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </div>
                            @endif

                            <div class="flex flex-wrap items-center gap-2 pt-1 border-t border-base-300">
                                @if ($canApproveBroadcast)
                                    <form action="{{ route('admin.new-releases.approve-broadcast', $release) }}" method="POST" class="inline">
                                        @csrf
                                        <x-button type="submit" size="sm" color="success" appearance="soft">Aprobar Emisión</x-button>
                                    </form>
                                @endif
                                <x-copy-public-link :item="$release" />
                                <x-content-trash-action :item="$release" kind="releases" />
                            </div>
                        </div>
                    </details>
                </article>
            @empty
                <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-8 text-center text-sm text-base-content/65">
                    No hay lanzamientos en esta bandeja con los filtros actuales.
                </div>
            @endforelse
        </div>

        {{-- 5B. Tabla Principal de Escritorio (lg+): acciones alineadas en una fila limpia sin apilamiento apretado --}}
        <div class="hidden lg:block rounded-[var(--radius-box)] border border-base-300 bg-base-100 shadow-xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-base-300 bg-base-200/80 text-[11px] font-semibold uppercase tracking-wider text-base-content/70">
                        <tr>
                            <th class="px-3 py-3 w-10 text-center">
                                <input
                                    type="checkbox"
                                    :checked="allPageSelected"
                                    @change="togglePageSelection()"
                                    class="h-4 w-4 rounded border-base-300 bg-base-100 accent-primary cursor-pointer"
                                    title="Seleccionar los lanzamientos visibles en esta página"
                                >
                            </th>
                            <th class="px-3 py-3 w-15">Portada</th>
                            <th class="px-3 py-3 min-w-[15rem]">Lanzamiento y origen</th>
                            <th class="px-3 py-3 w-40">Fechas</th>
                            <th class="px-3 py-3 w-48">Estado y avisos</th>
                            <th class="px-3 py-3 text-right pr-3.5">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-base-300/70 text-base-content/85">
                        @forelse ($newReleases as $release)
                            @php
                                $missing = $release->missingFieldsSummary();
                                $approvalWarnings = $tab === 'pending_review' ? $release->editorialApprovalWarnings() : [];
                                $senderEmail = $release->source_sender_email ?: $release->author_email;
                                $canApproveBroadcast = $tab === 'published'
                                    && $release->audio_path
                                    && $release->origin !== 'submission'
                                    && ! $release->isBroadcastDelivered()
                                    && $release->security_status !== 'approved_for_broadcast'
                                    && ! $release->hasSecurityHold()
                                    && ! $release->isUnderActiveEmbargo();
                            @endphp
                            <tr class="hover:bg-base-200/40 transition-colors align-top">
                                <td class="px-3.5 py-3.5 text-center pt-4">
                                    <input
                                        type="checkbox"
                                        value="{{ $release->id }}"
                                        :checked="selectedReleases.includes({{ $release->id }})"
                                        @change="toggleRelease({{ $release->id }})"
                                        aria-label="Seleccionar {{ $release->title }}"
                                        class="release-select-checkbox h-4 w-4 rounded border-base-300 bg-base-200 accent-primary cursor-pointer"
                                    >
                                </td>

                                <td class="px-3.5 py-3.5">
                                    @if ($release->cover_image)
                                        <img src="{{ $release->cover_image_url }}" alt="{{ $release->title }}" class="h-12 w-12 rounded-[var(--radius-field)] object-cover border border-base-300 bg-base-200">
                                    @else
                                        <div class="h-12 w-12 rounded-[var(--radius-field)] border border-base-300 bg-base-200 flex items-center justify-center text-[10px] text-base-content/50 font-mono" title="Sin portada registrada">
                                            Sin img
                                        </div>
                                    @endif
                                </td>

                                <td class="px-3.5 py-3.5 space-y-1">
                                    <div class="font-semibold text-base-content text-sm leading-snug">{{ $release->title }}</div>
                                    <div class="text-xs text-base-content/80">{{ $release->artist_name }}</div>
                                    <div class="pt-0.5 flex flex-wrap items-center gap-1.5 text-[10px]">
                                        <span class="rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2 py-0.5 uppercase font-semibold text-base-content/85">
                                            {{ $release->releaseTypeLabel() }}
                                        </span>
                                        <span class="rounded-[var(--radius-field)] border border-base-300 bg-base-200/60 px-2 py-0.5 text-base-content/70">
                                            Origen: {{ $release->origin ?? 'unknown' }}
                                        </span>
                                        @if ($senderEmail)
                                            <span class="font-mono text-base-content/65 break-all">{{ $senderEmail }}</span>
                                        @endif
                                    </div>
                                    @if ($release->rejection_reason && $tab === 'rejected')
                                        <details class="mt-1.5 rounded-[var(--radius-field)] border border-error/35 bg-error/10 px-2.5 py-1.5 text-[11px] text-error">
                                            <summary class="cursor-pointer font-medium flex items-center justify-between gap-2">
                                                <span class="truncate max-w-md"><strong>Motivo:</strong> {{ Str::limit($release->rejection_reason, 75) }}</span>
                                                <span class="text-[10px] shrink-0">Ver ▼</span>
                                            </summary>
                                            <div class="mt-1.5 pt-1.5 border-t border-error/25 break-words">
                                                {{ $release->rejection_reason }}
                                            </div>
                                        </details>
                                    @endif
                                </td>

                                <td class="px-3.5 py-3.5 text-xs space-y-0.5 whitespace-nowrap">
                                    @if ($release->received_at)
                                        <div><span class="text-base-content/55">Recibido:</span> {{ $release->received_at->format('d/m/Y') }}</div>
                                    @endif
                                    <div>
                                        <span class="text-base-content/55">Anunciado:</span>
                                        @if ($release->announced_at)
                                            <span>{{ $release->announced_at->format('d/m/Y') }}</span>
                                        @else
                                            <span class="text-base-content/50 italic">No indicada</span>
                                        @endif
                                    </div>
                                    <div>
                                        <span class="text-base-content/55">{{ $release->released_at?->isFuture() ? 'Previsto:' : 'Lanzamiento:' }}</span>
                                        <span class="{{ $release->released_at?->isFuture() ? 'text-warning font-semibold' : 'text-base-content' }}">
                                            {{ $release->released_at ? $release->released_at->format('d/m/Y') : 'No registrada' }}
                                        </span>
                                    </div>
                                    @if ($release->published_at)
                                        <div><span class="text-base-content/55">Publicado:</span> {{ $release->published_at->format('d/m/Y') }}</div>
                                    @endif
                                </td>

                                <td class="px-3.5 py-3.5 text-xs space-y-1.5">
                                    <div>
                                        @if ($tab === 'published')
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-success/15 text-success border border-success/35">PUBLICADO</span>
                                        @elseif ($tab === 'rejected')
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-error/15 text-error border border-error/35">RECHAZADO</span>
                                        @else
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-warning/15 text-warning border border-warning/35">POR REVISAR</span>
                                        @endif
                                    </div>

                                    @if ($release->isUnderActiveEmbargo())
                                        <div class="inline-flex items-center rounded-[var(--radius-field)] border border-warning/40 bg-warning/15 px-2 py-0.5 text-[10px] font-semibold text-warning">
                                            ⏳ Embargo{{ $release->embargo_until ? ' hasta ' . $release->embargo_until->format('d/m/Y H:i') : ' indefinido' }}
                                        </div>
                                    @endif

                                    @if ($release->security_status === 'held_security')
                                        <div class="inline-flex items-center rounded-[var(--radius-field)] border border-error/40 bg-error/15 px-2 py-0.5 text-[10px] font-semibold text-error">
                                            🔒 Retención de seguridad
                                        </div>
                                    @endif

                                    @if ($tab === 'pending_review' && count($missing) > 0)
                                        @if (count($missing) === 1)
                                            <div class="text-[11px] text-warning leading-snug">
                                                Falta: {{ $missing[0] }}
                                            </div>
                                        @else
                                            <details class="rounded-[var(--radius-field)] border border-warning/30 bg-warning/10 px-2 py-1 text-[11px] text-warning">
                                                <summary class="cursor-pointer font-medium flex items-center justify-between gap-1">
                                                    <span>Faltan {{ count($missing) }} datos</span>
                                                    <span class="text-[10px]">▼</span>
                                                </summary>
                                                <div class="mt-1 pt-1 border-t border-warning/25 text-[10px] leading-snug">
                                                    Falta: {{ implode(', ', $missing) }}
                                                </div>
                                            </details>
                                        @endif
                                    @endif

                                    @if ($release->reviewer)
                                        <div class="text-[10px] text-base-content/55">Revisado por {{ $release->reviewer->name }}</div>
                                    @endif

                                    @if ($release->manual_approved_at)
                                        <details class="rounded-[var(--radius-field)] border border-warning/35 bg-warning/10 px-2 py-1 text-[10px] text-warning">
                                            <summary class="cursor-pointer font-semibold">
                                                ⚠️ Aprobado con advertencias ({{ $release->manual_approved_at->format('d/m/Y H:i') }})
                                            </summary>
                                            <div class="mt-1 pt-1 border-t border-warning/25 space-y-1">
                                                <div>Por: {{ $release->manualApprover?->name ?? $release->reviewer?->name ?? 'Administrador' }}</div>
                                                @if (! empty($release->manual_approval_warnings))
                                                    <ul class="list-disc list-inside space-y-0.5">
                                                        @foreach ($release->manual_approval_warnings as $acceptedWarning)
                                                            <li>{{ $acceptedWarning }}</li>
                                                        @endforeach
                                                    </ul>
                                                @endif
                                            </div>
                                        </details>
                                    @endif

                                    @if ($release->incident_reason)
                                        <div class="text-[10px] text-base-content/60 break-words">
                                            Incidencia: {{ Str::limit($release->incident_reason, 90) }}
                                        </div>
                                    @endif
                                </td>

                                <td class="px-3.5 py-3.5 pr-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center justify-end gap-1.5">
                                        @if ($tab === 'pending_review')
                                            @if (count($approvalWarnings) > 0)
                                                <x-button
                                                    type="button"
                                                    size="sm"
                                                    color="warning"
                                                    appearance="soft"
                                                    x-on:click="manualApproveModalOpen = true; manualApproveAction = '{{ route('admin.new-releases.approve', $release) }}'; manualApproveTitle = @js($release->title); manualApproveArtist = @js($release->artist_name); manualApproveWarnings = @js($approvalWarnings)"
                                                >
                                                    Aprobar con advertencias
                                                </x-button>
                                            @else
                                                <form action="{{ route('admin.new-releases.approve', $release) }}" method="POST" class="inline-flex">
                                                    @csrf
                                                    <x-button type="submit" size="sm" color="success" appearance="soft">Aprobar</x-button>
                                                </form>
                                            @endif
                                            <x-button
                                                type="button"
                                                size="sm"
                                                color="error"
                                                appearance="soft"
                                                x-on:click="rejectModalOpen = true; rejectAction = '{{ route('admin.new-releases.reject', $release) }}'; rejectTitle = @js($release->title)"
                                            >
                                                Rechazar
                                            </x-button>
                                        @else
                                            <form action="{{ route('admin.new-releases.return-to-review', $release) }}" method="POST" class="inline-flex">
                                                @csrf
                                                <x-button type="submit" size="sm" color="warning" appearance="soft">A revisión</x-button>
                                            </form>
                                        @endif

                                        @if ($canApproveBroadcast)
                                            <form action="{{ route('admin.new-releases.approve-broadcast', $release) }}" method="POST" class="inline-flex">
                                                @csrf
                                                <x-button type="submit" size="sm" color="success" appearance="outline">Aprobar Emisión</x-button>
                                            </form>
                                        @endif

                                        <x-button size="sm" appearance="outline" color="neutral" :href="route('admin.new-releases.edit', $release)">
                                            Editar
                                        </x-button>
                                        <x-copy-public-link :item="$release" />
                                        <x-content-trash-action :item="$release" kind="releases" />
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-12 text-center text-base-content/60">
                                    No hay lanzamientos en esta bandeja con los filtros actuales.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @if ($newReleases->hasPages())
            <div class="mt-4">{{ $newReleases->links() }}</div>
        @endif

        {{-- Modal de aprobación manual con advertencias --}}
        <div
            x-show="manualApproveModalOpen"
            x-cloak
            class="fixed inset-0 z-50 flex items-center justify-center bg-base-100/80 backdrop-blur-sm p-4"
            @keydown.escape.window="manualApproveModalOpen = false"
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="manual-approve-modal-title"
                class="w-full max-w-lg rounded-[var(--radius-box)] border border-warning/40 bg-base-100 p-6 shadow-2xl space-y-4"
                @click.outside="manualApproveModalOpen = false"
            >
                <div class="flex items-start justify-between gap-3 border-b border-base-300 pb-3">
                    <div>
                        <h3 id="manual-approve-modal-title" class="font-display text-lg uppercase tracking-wider text-base-content">
                            Aprobación manual con advertencias
                        </h3>
                        <p class="mt-1 text-xs text-base-content/75">
                            <strong class="text-base-content" x-text="manualApproveTitle"></strong>
                            <span class="text-base-content/60"> — </span>
                            <span x-text="manualApproveArtist"></span>
                        </p>
                    </div>
                    <button type="button" @click="manualApproveModalOpen = false" class="text-base-content/70 hover:text-base-content text-sm cursor-pointer">✕</button>
                </div>

                <div class="rounded-[var(--radius-field)] border border-warning/35 bg-warning/10 p-3.5 space-y-2 text-xs text-warning">
                    <div class="font-semibold uppercase tracking-wider text-[11px]">Faltantes editoriales o de permisos detectados:</div>
                    <ul class="list-disc list-inside space-y-1 text-base-content/90">
                        <template x-for="(warningItem, idx) in manualApproveWarnings" :key="'manual-warn-' + idx">
                            <li x-text="warningItem"></li>
                        </template>
                    </ul>
                </div>

                <p class="text-xs text-base-content/75 leading-relaxed">
                    Al confirmar, aceptas publicar este lanzamiento tal como está. Se registrará tu usuario, la fecha y estas advertencias aceptadas, sin marcar como verificados los requisitos dispensados ni borrar incidencias ajenas. Si una reseña no existe o queda vacía tras sanearla, no se mostrará ninguna pestaña vacía ni texto inventado en la ficha pública.
                </p>

                <form :action="manualApproveAction" method="POST" class="flex items-center justify-end gap-2 pt-2 border-t border-base-300">
                    @csrf
                    <input type="hidden" name="accept_editorial_warnings" value="1">
                    <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="manualApproveModalOpen = false">Cancelar</x-button>
                    <x-button type="submit" size="sm" color="warning">Confirmar y publicar con advertencias</x-button>
                </form>
            </div>
        </div>

        {{-- Modal de rechazo con motivo --}}
        <div x-show="rejectModalOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-base-100/80 backdrop-blur-sm p-4" @keydown.escape.window="rejectModalOpen = false">
            <div class="w-full max-w-md rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-5 shadow-2xl space-y-4" @click.outside="rejectModalOpen = false">
                <div>
                    <h3 class="font-display text-lg uppercase text-base-content">Rechazar lanzamiento</h3>
                    <p class="mt-1 text-xs text-base-content/70">El registro <strong class="text-base-content" x-text="rejectTitle"></strong> se conservará en «Rechazados» con su trazabilidad.</p>
                </div>
                <form :action="rejectAction" method="POST" class="space-y-3">
                    @csrf
                    <div>
                        <label class="block text-xs uppercase text-base-content/80 mb-1">Motivo del rechazo <span class="text-primary">*</span></label>
                        <textarea name="rejection_reason" rows="3" required minlength="4" placeholder="Ej. Sin autorización de portada / fuera de línea editorial / duplicado..." class="w-full rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-3 py-2 text-xs text-base-content focus:border-primary focus:outline-none"></textarea>
                    </div>
                    <div class="flex justify-end gap-2">
                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="rejectModalOpen = false">Cancelar</x-button>
                        <x-button type="submit" size="sm" color="error">Confirmar rechazo</x-button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Modal masivo: Enviar seleccionados a la papelera --}}
        <div
            x-show="bulkTrashConfirmOpen"
            x-cloak
            class="fixed inset-0 z-50 flex items-center justify-center bg-base-100/80 backdrop-blur-sm p-4"
            @keydown.escape.window="bulkTrashConfirmOpen = false"
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="releases-bulk-trash-title"
                class="w-full max-w-lg rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-6 shadow-2xl space-y-4"
                @click.outside="bulkTrashConfirmOpen = false"
            >
                <div class="flex items-center justify-between border-b border-base-300 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="text-error text-lg">🗑️</span>
                        <h3 id="releases-bulk-trash-title" class="font-display text-lg uppercase tracking-wider text-base-content">
                            Enviar seleccionados a la papelera
                        </h3>
                    </div>
                    <button type="button" @click="bulkTrashConfirmOpen = false" class="text-base-content/70 hover:text-base-content text-sm cursor-pointer">✕</button>
                </div>

                <div class="space-y-3 text-xs text-base-content/85 leading-relaxed">
                    <p>
                        ¿Confirmas mover <strong class="text-base-content" x-text="selectedReleases.length"></strong>
                        <span x-text="selectedReleases.length === 1 ? 'lanzamiento seleccionado' : 'lanzamientos seleccionados'"></span>
                        de esta página a la papelera?
                    </p>
                    <ul class="rounded-[var(--radius-field)] border border-base-300 bg-base-200 p-3 space-y-1 text-[11px] text-base-content/75 list-disc list-inside">
                        <li>Solo se procesarán los registros marcados visibles en la página actual.</li>
                        <li>Si alguno estaba publicado, dejará de mostrarse en la web y pasará a «Por revisar».</li>
                        <li>Sus archivos de audio, portadas e identidad de deduplicación se conservan intactos.</li>
                        <li>Podrás restaurarlos desde la Papelera de lanzamientos; no aprueba, no publica ni envía avisos.</li>
                    </ul>
                </div>

                <form action="{{ route('admin.content-trash.releases.bulk-move') }}" method="POST" @submit="isSubmitting = true">
                    @csrf
                    <template x-for="id in selectedReleases" :key="'release-trash-' + id">
                        <input type="hidden" name="ids[]" :value="id">
                    </template>

                    <div class="flex items-center justify-end gap-2 pt-3 border-t border-base-300">
                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="bulkTrashConfirmOpen = false">Cancelar</x-button>
                        <x-button type="submit" size="sm" color="error" x-bind:disabled="isSubmitting || selectedReleases.length === 0">
                            <span x-show="!isSubmitting">Enviar <span x-text="selectedReleases.length"></span> a la papelera</span>
                            <span x-show="isSubmitting">Moviendo a la papelera…</span>
                        </x-button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.admin>
