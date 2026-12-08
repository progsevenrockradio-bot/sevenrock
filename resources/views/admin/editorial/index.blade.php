@php
    $theme = $themeSettings ?? \App\Models\ThemeSetting::current();
    $admin = $themeAppearance['admin_texts'] ?? [];
    $visiblePageIds = $posts->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    $activeAdvancedFiltersCount = ($currentStatus !== 'all' ? 1 : 0)
        + ($currentSecurity !== 'all' ? 1 : 0)
        + ($currentSort !== 'newest' ? 1 : 0);
@endphp
<x-layouts.admin :title="'Bandeja Editorial - ' . $theme->site_name">
    <div
        x-data="{
            pageIds: @js($visiblePageIds),
            selectedPosts: [],
            quickViewOpen: false,
            quickViewLoading: false,
            quickViewData: null,
            quickViewTab: 'summary',
            selectedSourceUrls: [],

            scheduleModalOpen: false,
            scheduleTargetId: null,
            scheduleDate: '',

            rejectModalOpen: false,
            rejectTargetId: null,
            rejectReason: '',

            bulkScheduleOpen: false,
            bulkScheduleDate: '',
            bulkApproveConfirmOpen: false,
            bulkRejectConfirmOpen: false,
            bulkTrashConfirmOpen: false,
            singleApproveOpen: false,
            singleApproveId: null,
            singleApproveTitle: '',
            isSubmitting: false,

            get allPageSelected() {
                return this.pageIds.length > 0 && this.pageIds.every(id => this.selectedPosts.includes(id));
            },

            togglePageSelection() {
                if (this.allPageSelected) {
                    this.selectedPosts = [];
                } else {
                    this.selectedPosts = [...this.pageIds];
                }
            },

            togglePost(postId) {
                const id = Number(postId);
                if (this.selectedPosts.includes(id)) {
                    this.selectedPosts = this.selectedPosts.filter(item => item !== id);
                } else {
                    this.selectedPosts.push(id);
                }
            },

            clearSelection() {
                this.selectedPosts = [];
            },

            openSingleApprove(postId, postTitle) {
                this.singleApproveId = postId;
                this.singleApproveTitle = postTitle;
                this.singleApproveOpen = true;
            },

            openQuickView(postId) {
                this.quickViewOpen = true;
                this.quickViewLoading = true;
                this.quickViewData = null;
                this.quickViewTab = 'summary';

                fetch(`/admin/editorial/${postId}/quick-view`, {
                    headers: { 'Accept': 'application/json' }
                })
                .then(r => r.json())
                .then(res => {
                    this.quickViewLoading = false;
                    if (res.success) {
                        this.quickViewData = res.data;
                        this.selectedSourceUrls = [...((res.data.meta && res.data.meta.pending_sources) || [])];
                    } else {
                        alert(res.message || 'Error al cargar vista rápida');
                        this.quickViewOpen = false;
                    }
                })
                .catch(() => {
                    this.quickViewLoading = false;
                    alert('Error al comunicar con el servidor');
                    this.quickViewOpen = false;
                });
            },

            openSchedule(postId, currentScheduledAt = '') {
                this.scheduleTargetId = postId;
                this.scheduleDate = currentScheduledAt;
                this.scheduleModalOpen = true;
            },

            openReject(postId) {
                this.rejectTargetId = postId;
                this.rejectReason = '';
                this.rejectModalOpen = true;
            }
        }"
        class="space-y-5 min-w-0"
    >
        {{-- Alertas de Sesión --}}
        @if ((session('success') || session('status')) && !session('bulk_results') && !session('trash_bulk_results'))
            <div class="flex items-center justify-between gap-3 rounded-[var(--radius-box)] border border-success/35 bg-success/10 px-4 py-3 text-sm text-success">
                <span>{{ session('status') ?? session('success') }}</span>
                <button type="button" @click="$el.parentElement.remove()" class="text-success hover:opacity-80 text-xs cursor-pointer" aria-label="Cerrar aviso">✕</button>
            </div>
        @endif

        @if (session('error') && !session('trash_bulk_results'))
            <div class="flex items-center justify-between gap-3 rounded-[var(--radius-box)] border border-error/35 bg-error/10 px-4 py-3 text-sm text-error">
                <span>{{ session('error') }}</span>
                <button type="button" @click="$el.parentElement.remove()" class="text-error hover:opacity-80 text-xs cursor-pointer" aria-label="Cerrar error">✕</button>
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
                        <x-button size="xs" appearance="outline" color="primary" :href="route('admin.content-trash.index', ['kind' => 'posts', 'type' => $currentType])">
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
                        <div class="font-semibold text-warning">Registros que no pudieron moverse:</div>
                        <ul class="space-y-1 text-base-content/85">
                            @foreach ($failedTrashItems as $fItem)
                                <li class="flex flex-wrap items-baseline gap-2">
                                    <span class="font-mono text-[11px] px-1.5 py-0.5 rounded-[var(--radius-field)] bg-base-100 border border-base-300">#{{ $fItem['id'] }}</span>
                                    <span class="font-medium text-base-content">{{ $fItem['title'] ?? 'Registro' }}</span>
                                    <span class="text-base-content/70">— {{ $fItem['reason'] ?? 'No procesado' }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </section>
        @endif

        {{-- Reporte de Resultados de Acción Masiva Editorial --}}
        @if (session('bulk_results'))
            @php
                $bulk = session('bulk_results');
                $approvedCount = count($bulk['approved'] ?? []);
                $rawBlocked = $bulk['blocked'] ?? [];
                $rawErrors = array_map(fn($e) => [
                    'id' => $e['id'] ?? '?',
                    'title' => 'Noticia #' . ($e['id'] ?? '?'),
                    'reason' => 'Error durante el procesamiento: ' . ($e['reason'] ?? 'Error desconocido')
                ], $bulk['errors'] ?? []);
                $blockedItems = array_merge($rawBlocked, $rawErrors);
                $blockedCount = count($blockedItems);
                $scheduledCount = count($bulk['scheduled'] ?? []);
                $rejectedCount = count($bulk['rejected'] ?? []);

                $categorizeReason = function (string $reason): array {
                    $lower = mb_strtolower($reason);
                    if (str_contains($lower, 'portada') || str_contains($lower, 'cover') || str_contains($lower, 'imagen')) {
                        return ['tag' => 'Sin portada utilizable', 'tone' => 'error', 'icon' => '🖼️'];
                    }
                    if (str_contains($lower, 'fuente') || str_contains($lower, 'no verificada')) {
                        return ['tag' => 'Fuentes pendientes', 'tone' => 'warning', 'icon' => '🔗'];
                    }
                    if (str_contains($lower, 'embargo')) {
                        return ['tag' => 'Bajo embargo', 'tone' => 'warning', 'icon' => '⏳'];
                    }
                    if (str_contains($lower, 'incidencia')) {
                        return ['tag' => 'Incidencia activa', 'tone' => 'error', 'icon' => '🚨'];
                    }
                    if (str_contains($lower, 'ya se encuentra publicada') || str_contains($lower, 'ya estaba publicada')) {
                        return ['tag' => 'Ya publicada', 'tone' => 'info', 'icon' => 'ℹ️'];
                    }
                    return ['tag' => 'Seguridad editorial', 'tone' => 'neutral', 'icon' => '🛡️'];
                };

                $formatReasonWithoutLongUrls = function (string $reason): string {
                    return preg_replace_callback('/https?:\/\/[^\s,;<>"\']+/i', function ($matches) {
                        $url = $matches[0];
                        $host = parse_url($url, PHP_URL_HOST) ?? '';
                        $path = parse_url($url, PHP_URL_PATH) ?? '';
                        $filename = $path ? basename($path) : '';
                        if ($host) {
                            $short = ($filename && $filename !== $host)
                                ? $host . '/…/' . Str::limit($filename, 20, '…')
                                : $host;
                            return '‹' . $short . '›';
                        }
                        return '‹' . Str::limit($url, 35, '…') . '›';
                    }, $reason);
                };
            @endphp

            <div
                x-data="{ showBlockedDetails: {{ ($blockedCount > 0 && $approvedCount === 0) ? 'true' : 'false' }} }"
                class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-4 sm:p-5 shadow-2xl space-y-4"
            >
                <div class="flex items-center justify-between border-b border-base-300 pb-3">
                    <div class="flex items-center gap-2.5">
                        <span class="w-2.5 h-2.5 rounded-full {{ $blockedCount > 0 ? 'bg-warning animate-pulse' : 'bg-success' }}"></span>
                        <h2 class="font-display uppercase tracking-wider text-sm font-semibold text-base-content">
                            Resultado de la Acción Masiva
                        </h2>
                    </div>
                    <button
                        type="button"
                        @click="$el.closest('[x-data]').remove()"
                        class="text-base-content/70 hover:text-base-content text-xs px-2 py-1 rounded-[var(--radius-field)] hover:bg-base-200 transition-colors cursor-pointer"
                    >
                        ✕ Cerrar
                    </button>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                    <div class="p-3 rounded-[var(--radius-field)] border {{ $approvedCount > 0 ? 'border-success/35 bg-success/10 text-success' : 'border-base-300 bg-base-200 text-base-content/70' }}">
                        <div class="text-[10px] uppercase font-bold tracking-wider opacity-80">Aprobadas / Publicadas</div>
                        <div class="font-display text-xl sm:text-2xl font-bold mt-1">{{ $approvedCount }}</div>
                        <div class="text-[10px] mt-0.5 opacity-80">{{ $approvedCount === 1 ? 'Noticia publicada' : 'Noticias publicadas' }}</div>
                    </div>

                    <div class="p-3 rounded-[var(--radius-field)] border {{ $blockedCount > 0 ? 'border-error/35 bg-error/10 text-error' : 'border-base-300 bg-base-200 text-base-content/70' }}">
                        <div class="text-[10px] uppercase font-bold tracking-wider opacity-80">Retenidas en Borrador</div>
                        <div class="font-display text-xl sm:text-2xl font-bold mt-1">{{ $blockedCount }}</div>
                        <div class="text-[10px] mt-0.5 opacity-80">{{ $blockedCount === 1 ? 'Noticia a resguardo' : 'Noticias a resguardo' }}</div>
                    </div>

                    @if ($scheduledCount > 0)
                        <div class="p-3 rounded-[var(--radius-field)] border border-info/35 bg-info/10 text-info">
                            <div class="text-[10px] uppercase font-bold tracking-wider opacity-80">Programadas</div>
                            <div class="font-display text-xl sm:text-2xl font-bold mt-1">{{ $scheduledCount }}</div>
                            <div class="text-[10px] mt-0.5 opacity-80">Con fecha futura asignada</div>
                        </div>
                    @endif

                    @if ($rejectedCount > 0)
                        <div class="p-3 rounded-[var(--radius-field)] border border-base-300 bg-base-200 text-base-content">
                            <div class="text-[10px] uppercase font-bold tracking-wider opacity-80">Rechazadas</div>
                            <div class="font-display text-xl sm:text-2xl font-bold mt-1">{{ $rejectedCount }}</div>
                            <div class="text-[10px] mt-0.5 opacity-80">Conservadas con trazabilidad</div>
                        </div>
                    @endif
                </div>

                @if ($blockedCount > 0)
                    <div class="border border-base-300 rounded-[var(--radius-box)] bg-base-200 overflow-hidden">
                        <button
                            type="button"
                            @click="showBlockedDetails = !showBlockedDetails"
                            class="w-full flex items-center justify-between p-3 sm:px-4 text-left hover:bg-base-100/50 transition-colors cursor-pointer"
                        >
                            <span class="text-xs font-bold uppercase tracking-wider text-error flex items-center gap-1.5">
                                <span>⚠️</span>
                                <span>Detalle de las {{ $blockedCount }} {{ $blockedCount === 1 ? 'noticia retenida' : 'noticias retenidas' }}</span>
                            </span>
                            <span class="text-xs text-base-content/70" x-text="showBlockedDetails ? 'Ocultar ▲' : 'Ver motivos ▼'"></span>
                        </button>

                        <div x-show="showBlockedDetails" x-cloak class="border-t border-base-300 p-3 sm:p-4 space-y-2 text-xs">
                            <div class="divide-y divide-base-300 border border-base-300 rounded-[var(--radius-field)] overflow-hidden bg-base-100">
                                @foreach ($blockedItems as $item)
                                    @php
                                        $cat = $categorizeReason($item['reason']);
                                        $cleanReason = $formatReasonWithoutLongUrls($item['reason']);
                                        $catClass = match ($cat['tone']) {
                                            'error' => 'border-error/35 bg-error/10 text-error',
                                            'warning' => 'border-warning/35 bg-warning/10 text-warning',
                                            'info' => 'border-info/35 bg-info/10 text-info',
                                            default => 'border-base-300 bg-base-200 text-base-content/80',
                                        };
                                    @endphp
                                    <div class="p-3 flex flex-col sm:flex-row sm:items-start justify-between gap-2.5">
                                        <div class="space-y-1 min-w-0 flex-1">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-mono text-[11px] font-semibold text-base-content/80 bg-base-200 border border-base-300 px-1.5 py-0.5 rounded-[var(--radius-field)]">
                                                    #{{ $item['id'] }}
                                                </span>
                                                <span class="font-medium text-base-content break-words">
                                                    {{ $item['title'] }}
                                                </span>
                                                <span class="inline-flex items-center gap-1 text-[10px] font-bold px-2 py-0.5 rounded-full border {{ $catClass }}">
                                                    <span>{{ $cat['icon'] }}</span>
                                                    <span>{{ $cat['tag'] }}</span>
                                                </span>
                                            </div>
                                            <div class="text-[11px] text-base-content/75 leading-relaxed break-words">
                                                {{ $cleanReason }}
                                            </div>
                                        </div>

                                        @if (is_numeric($item['id']))
                                            <div class="shrink-0">
                                                <x-button size="xs" appearance="outline" color="neutral" :href="route('admin.posts.edit', $item['id'])">
                                                    Resolver
                                                </x-button>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @endif
            </div>
        @endif

        {{-- 1. Cabecera Principal: Título y descripción separados de la insignia de modo y CTA --}}
        <header class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
            <div class="min-w-0 space-y-1">
                <h1 class="font-display text-2xl sm:text-3xl uppercase tracking-wider text-base-content">
                    Bandeja Editorial
                </h1>
                <p class="text-sm text-base-content/70 max-w-3xl">
                    Revisión, auditoría y aprobación de notas de prensa y efemérides recibidas para Seven Rock Radio.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                <span class="inline-flex items-center gap-2 rounded-full border border-primary/40 bg-primary/15 px-3 py-1 text-xs font-bold uppercase tracking-widest text-base-content">
                    <span class="h-2 w-2 rounded-full bg-primary"></span>
                    <span>Modo A Controlado</span>
                </span>
                <x-button size="sm" color="primary" :href="route('admin.posts.create')">
                    + Redactar Manual
                </x-button>
            </div>
        </header>

        {{-- 2. Zona Secundaria Ordenada: Navegación editorial, formulario de prensa, papelera y estado del bot --}}
        <nav aria-label="Navegación y herramientas editoriales" class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-3 shadow-lg flex flex-col gap-3 xl:flex-row xl:items-center xl:justify-between">
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <x-button size="sm" color="primary" :href="route('admin.editorial.index', ['tab' => 'review'])">
                    Bandeja ({{ $counts['review'] }} por revisar)
                </x-button>
                <x-button size="sm" appearance="base-200" color="neutral" :href="route('admin.editorial.sources.index')">
                    Fuentes y Agencias
                </x-button>
                <x-button size="sm" appearance="base-200" :color="$counts['with_incidents'] > 0 ? 'error' : 'neutral'" :href="route('admin.editorial.incidents.index')">
                    <span>Incidencias</span>
                    @if ($counts['with_incidents'] > 0)
                        <span class="ml-1 rounded-full bg-error px-1.5 py-0.5 text-[10px] font-bold text-error-content">{{ $counts['with_incidents'] }}</span>
                    @endif
                </x-button>
                <x-button size="sm" appearance="outline" color="primary" :href="route('admin.press-submissions.index')">
                    Revisar envíos del formulario de prensa
                </x-button>
                <x-button size="sm" appearance="ghost" color="neutral" :href="route('admin.content-trash.index', ['kind' => 'posts', 'type' => $currentType])">
                    Papelera de Noticias y Efemérides
                </x-button>
            </div>

            <div class="flex flex-wrap items-center gap-2 border-t border-base-300 pt-2.5 xl:border-t-0 xl:pt-0">
                <form action="{{ route('admin.editorial.telegram-alerts-toggle') }}" method="POST" class="inline">
                    @csrf
                    <button
                        type="submit"
                        class="inline-flex items-center gap-2 h-8 px-3 rounded-[var(--radius-field)] border text-xs font-medium transition-colors cursor-pointer {{ !empty($editorialTelegramAlertsEnabled) ? 'border-success/40 bg-success/15 text-success hover:bg-success/25' : 'border-base-300 bg-base-200 text-base-content/80 hover:text-base-content' }}"
                        title="Activa o desactiva resúmenes editoriales deduplicados en @SevenRock_Bot"
                    >
                        <span class="h-2 w-2 rounded-full {{ !empty($editorialTelegramAlertsEnabled) ? 'bg-success' : 'bg-base-content/40' }}"></span>
                        <span>Resumen @SevenRock_Bot: {{ !empty($editorialTelegramAlertsEnabled) ? 'Activo' : 'Inactivo' }}</span>
                    </button>
                </form>
            </div>
        </nav>

        {{-- 3. Jerarquía de Pestañas y Filtros --}}
        <section class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-3 sm:p-4 shadow-xl space-y-3.5">
            {{-- Nivel 1: Pestañas de Estado --}}
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2" role="tablist" aria-label="Estados de la Bandeja Editorial">
                <a
                    href="{{ route('admin.editorial.index', array_filter(['tab' => 'review', 'type' => $currentType !== 'all' ? $currentType : null])) }}"
                    role="tab"
                    aria-selected="{{ $currentTab === 'review' ? 'true' : 'false' }}"
                    class="flex items-center justify-between rounded-[var(--radius-field)] px-3.5 py-2.5 text-xs font-semibold transition-all border {{ $currentTab === 'review' ? 'border-primary bg-primary/15 text-base-content' : 'border-base-300 bg-base-200/70 text-base-content/75 hover:bg-base-200 hover:text-base-content' }}"
                >
                    <div class="min-w-0">
                        <div class="uppercase tracking-wider">Por revisar</div>
                        <div class="text-[11px] font-normal text-base-content/65 truncate">Borradores y pendientes de decisión</div>
                    </div>
                    <span class="ml-2 px-2.5 py-0.5 rounded-full font-display text-sm {{ $currentTab === 'review' ? 'bg-primary text-primary-content' : 'bg-base-100 text-warning border border-base-300' }}">
                        {{ $counts['review'] }}
                    </span>
                </a>

                <a
                    href="{{ route('admin.editorial.index', array_filter(['tab' => 'published', 'type' => $currentType !== 'all' ? $currentType : null])) }}"
                    role="tab"
                    aria-selected="{{ $currentTab === 'published' ? 'true' : 'false' }}"
                    class="flex items-center justify-between rounded-[var(--radius-field)] px-3.5 py-2.5 text-xs font-semibold transition-all border {{ $currentTab === 'published' ? 'border-success/60 bg-success/15 text-base-content' : 'border-base-300 bg-base-200/70 text-base-content/75 hover:bg-base-200 hover:text-base-content' }}"
                >
                    <div class="min-w-0">
                        <div class="uppercase tracking-wider">Publicadas</div>
                        <div class="text-[11px] font-normal text-base-content/65 truncate">Piezas activas en la web</div>
                    </div>
                    <span class="ml-2 px-2.5 py-0.5 rounded-full font-display text-sm {{ $currentTab === 'published' ? 'bg-success text-success-content' : 'bg-base-100 text-success border border-base-300' }}">
                        {{ $counts['published'] }}
                    </span>
                </a>

                <a
                    href="{{ route('admin.editorial.index', array_filter(['tab' => 'rejected', 'type' => $currentType !== 'all' ? $currentType : null])) }}"
                    role="tab"
                    aria-selected="{{ $currentTab === 'rejected' ? 'true' : 'false' }}"
                    class="flex items-center justify-between rounded-[var(--radius-field)] px-3.5 py-2.5 text-xs font-semibold transition-all border {{ $currentTab === 'rejected' ? 'border-error/60 bg-error/15 text-base-content' : 'border-base-300 bg-base-200/70 text-base-content/75 hover:bg-base-200 hover:text-base-content' }}"
                >
                    <div class="min-w-0">
                        <div class="uppercase tracking-wider">Rechazadas</div>
                        <div class="text-[11px] font-normal text-base-content/65 truncate">Descartadas con historial y motivo</div>
                    </div>
                    <span class="ml-2 px-2.5 py-0.5 rounded-full font-display text-sm {{ $currentTab === 'rejected' ? 'bg-error text-error-content' : 'bg-base-100 text-error border border-base-300' }}">
                        {{ $counts['rejected'] }}
                    </span>
                </a>
            </div>

            {{-- Nivel 2: Tipo Editorial y Accesos Rápidos --}}
            <div class="border-t border-base-300 pt-3 flex flex-col xl:flex-row xl:items-center xl:justify-between gap-2.5">
                <div class="flex flex-wrap items-center gap-1.5 text-xs">
                    <span class="text-[10px] uppercase tracking-wider text-base-content/65 font-semibold mr-1">Tipo:</span>
                    @php
                        $typeFilters = [
                            'all' => ['label' => 'Todas', 'count' => $typeCounts['all'], 'active' => 'border-primary bg-primary/15 text-base-content', 'idle' => 'border-base-300 bg-base-200 text-base-content/80 hover:text-base-content'],
                            'noticia' => ['label' => '📰 Noticias', 'count' => $typeCounts['noticia'], 'active' => 'border-info bg-info/20 text-info', 'idle' => 'border-info/30 bg-info/5 text-info hover:bg-info/15'],
                            'efemeride' => ['label' => '📅 Efemérides', 'count' => $typeCounts['efemeride'], 'active' => 'border-warning bg-warning/20 text-warning', 'idle' => 'border-warning/30 bg-warning/5 text-warning hover:bg-warning/15'],
                            'unclassified' => ['label' => '❓ Sin clasificar', 'count' => $typeCounts['unclassified'], 'active' => 'border-base-content/50 bg-base-300 text-base-content', 'idle' => 'border-base-300 bg-base-200 text-base-content/75 hover:text-base-content'],
                        ];
                    @endphp
                    @foreach ($typeFilters as $typeKey => $tf)
                        <a
                            href="{{ route('admin.editorial.index', array_filter([
                                'tab' => $currentTab,
                                'type' => $typeKey,
                                'search' => $currentSearch !== '' ? $currentSearch : null,
                                'status' => $currentStatus !== 'all' ? $currentStatus : null,
                                'security' => $currentSecurity !== 'all' ? $currentSecurity : null,
                                'sort' => $currentSort !== 'newest' ? $currentSort : null,
                            ])) }}"
                            class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-[var(--radius-field)] border font-medium transition-colors {{ $currentType === $typeKey ? $tf['active'] : $tf['idle'] }}"
                        >
                            <span>{{ $tf['label'] }}</span>
                            <span class="px-1.5 py-0.5 rounded-full text-[10px] bg-base-100 font-mono">{{ $tf['count'] }}</span>
                        </a>
                    @endforeach
                </div>

                @if ($currentTab === 'review')
                    <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                        <span class="text-[10px] uppercase tracking-wider text-base-content/60 font-semibold mr-1">Atajos:</span>
                        <a href="{{ route('admin.editorial.index', ['tab' => 'review', 'status' => 'draft', 'type' => $currentType]) }}" class="px-2.5 py-1 rounded-[var(--radius-field)] border {{ $currentStatus === 'draft' ? 'border-warning bg-warning/15 text-warning' : 'border-base-300 bg-base-200 text-base-content/80 hover:text-base-content' }}">
                            Borradores ({{ $counts['drafts'] }})
                        </a>
                        <a href="{{ route('admin.editorial.index', ['tab' => 'review', 'status' => 'scheduled', 'type' => $currentType]) }}" class="px-2.5 py-1 rounded-[var(--radius-field)] border {{ $currentStatus === 'scheduled' ? 'border-info bg-info/15 text-info' : 'border-base-300 bg-base-200 text-info hover:bg-info/10' }}">
                            ⏳ Programadas ({{ $counts['scheduled'] }})
                        </a>
                        <a href="{{ route('admin.editorial.index', ['tab' => 'review', 'security' => 'active_embargo', 'type' => $currentType]) }}" class="px-2.5 py-1 rounded-[var(--radius-field)] border {{ $currentSecurity === 'active_embargo' ? 'border-warning bg-warning/20 text-warning' : 'border-warning/30 bg-warning/5 text-warning hover:bg-warning/15' }}">
                            🔒 Embargos ({{ $counts['embargo_active'] }})
                        </a>
                        <a href="{{ route('admin.editorial.index', ['tab' => 'review', 'status' => 'with_incidents', 'type' => $currentType]) }}" class="px-2.5 py-1 rounded-[var(--radius-field)] border {{ $currentStatus === 'with_incidents' ? 'border-error bg-error/20 text-error' : 'border-error/30 bg-error/5 text-error hover:bg-error/15' }}">
                            🚨 Incidencias ({{ $counts['with_incidents'] }})
                        </a>
                    </div>
                @endif
            </div>

            {{-- Nivel 3: Búsqueda y Filtros (desplegables en móvil, en línea en escritorio) --}}
            <form method="GET" action="{{ route('admin.editorial.index') }}" class="border-t border-base-300 pt-3 text-xs space-y-3 md:space-y-0 md:grid md:grid-cols-12 md:gap-3 md:items-end">
                <input type="hidden" name="tab" value="{{ $currentTab }}">
                <input type="hidden" name="type" value="{{ $currentType }}">

                <div class="md:col-span-5">
                    <label for="editorial-search-input" class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">
                        Buscar en esta pestaña (titular, asunto o remitente)
                    </label>
                    <div class="flex gap-2">
                        <div class="relative flex-1 min-w-0">
                            <input
                                id="editorial-search-input"
                                type="text"
                                name="search"
                                value="{{ $currentSearch }}"
                                placeholder="Ej. Judas Priest, Sony Music, efeméride..."
                                class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-3 pr-8 text-xs text-base-content placeholder:text-base-content/45 focus:border-primary focus:outline-none"
                            >
                            @if ($currentSearch)
                                <a href="{{ route('admin.editorial.index', ['tab' => $currentTab, 'type' => $currentType]) }}" class="absolute right-2.5 top-2 text-base-content/60 hover:text-base-content" title="Limpiar búsqueda">&times;</a>
                            @endif
                        </div>
                        <button type="submit" class="md:hidden h-9 px-3 rounded-[var(--radius-field)] bg-primary text-primary-content text-xs font-semibold shrink-0">
                            Buscar
                        </button>
                    </div>
                </div>

                {{-- En móvil se pliega; en md+ se muestra directamente en la rejilla --}}
                <details class="md:hidden rounded-[var(--radius-field)] border border-base-300 bg-base-200 p-2.5" @if($activeAdvancedFiltersCount > 0) open @endif>
                    <summary class="cursor-pointer font-semibold text-xs text-base-content flex items-center justify-between">
                        <span>Filtros y ordenación @if($activeAdvancedFiltersCount > 0) ({{ $activeAdvancedFiltersCount }} activos) @endif</span>
                        <span class="text-base-content/60">▼</span>
                    </summary>
                    <div class="mt-3 space-y-2.5">
                        <div>
                            <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Sub-estado</label>
                            <select name="status" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-2.5 text-xs text-base-content" onchange="this.form.submit()">
                                <option value="all" @selected($currentStatus === 'all')>Todos en esta pestaña</option>
                                @if ($currentTab === 'review')
                                    <option value="draft" @selected($currentStatus === 'draft')>Borradores</option>
                                    <option value="scheduled" @selected($currentStatus === 'scheduled')>Programadas</option>
                                    <option value="held" @selected($currentStatus === 'held')>Retenidas / Requieren revisión</option>
                                @endif
                                <option value="with_incidents" @selected($currentStatus === 'with_incidents')>Con Incidencia Pendiente</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Seguridad y embargo</label>
                            <select name="security" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-2.5 text-xs text-base-content" onchange="this.form.submit()">
                                <option value="all" @selected($currentSecurity === 'all')>Cualquier seguridad</option>
                                <option value="passed" @selected($currentSecurity === 'passed')>Verificado Seguro (Passed)</option>
                                <option value="active_embargo" @selected($currentSecurity === 'active_embargo')>Embargo Activo</option>
                                <option value="needs_review" @selected($currentSecurity === 'needs_review')>Requiere Revisión</option>
                                <option value="held_security" @selected($currentSecurity === 'held_security')>Retenido por Seguridad</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Ordenar por</label>
                            <select name="sort" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-2.5 text-xs text-base-content" onchange="this.form.submit()">
                                <option value="newest" @selected($currentSort === 'newest')>Más reciente</option>
                                <option value="oldest" @selected($currentSort === 'oldest')>Más antiguo</option>
                                <option value="embargo" @selected($currentSort === 'embargo')>Próximo Embargo</option>
                                <option value="urgent" @selected($currentSort === 'urgent')>Mayor Urgencia</option>
                            </select>
                        </div>
                    </div>
                </details>

                <div class="hidden md:block md:col-span-2">
                    <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Sub-estado</label>
                    <select name="status" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2.5 text-xs text-base-content focus:border-primary focus:outline-none" onchange="this.form.submit()">
                        <option value="all" @selected($currentStatus === 'all')>Todos en esta pestaña</option>
                        @if ($currentTab === 'review')
                            <option value="draft" @selected($currentStatus === 'draft')>Borradores</option>
                            <option value="scheduled" @selected($currentStatus === 'scheduled')>Programadas</option>
                            <option value="held" @selected($currentStatus === 'held')>Retenidas / Requieren revisión</option>
                        @endif
                        <option value="with_incidents" @selected($currentStatus === 'with_incidents')>Con Incidencia Pendiente</option>
                    </select>
                </div>

                <div class="hidden md:block md:col-span-2">
                    <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Seguridad y embargo</label>
                    <select name="security" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2.5 text-xs text-base-content focus:border-primary focus:outline-none" onchange="this.form.submit()">
                        <option value="all" @selected($currentSecurity === 'all')>Cualquier seguridad</option>
                        <option value="passed" @selected($currentSecurity === 'passed')>Verificado Seguro (Passed)</option>
                        <option value="active_embargo" @selected($currentSecurity === 'active_embargo')>Embargo Activo</option>
                        <option value="needs_review" @selected($currentSecurity === 'needs_review')>Requiere Revisión</option>
                        <option value="held_security" @selected($currentSecurity === 'held_security')>Retenido por Seguridad</option>
                    </select>
                </div>

                <div class="hidden md:flex md:col-span-3 items-end gap-2">
                    <div class="flex-1 min-w-0">
                        <label class="block text-[10px] uppercase tracking-wider text-base-content/70 font-semibold mb-1">Ordenar por</label>
                        <select name="sort" class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2.5 text-xs text-base-content focus:border-primary focus:outline-none" onchange="this.form.submit()">
                            <option value="newest" @selected($currentSort === 'newest')>Más reciente</option>
                            <option value="oldest" @selected($currentSort === 'oldest')>Más antiguo</option>
                            <option value="embargo" @selected($currentSort === 'embargo')>Próximo Embargo</option>
                            <option value="urgent" @selected($currentSort === 'urgent')>Mayor Urgencia</option>
                        </select>
                    </div>
                    <x-button type="submit" size="sm" color="primary" class="h-9">Filtrar</x-button>
                </div>
            </form>
        </section>

        {{-- 4. Barra de Selección de Página Visible y Acciones Masivas --}}
        @if ($posts->count() > 0)
            <div data-visible-page-ids="{{ json_encode($visiblePageIds) }}" class="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-box)] border border-base-300 bg-base-100 px-4 py-2.5 text-xs">
                <label class="inline-flex items-center gap-2.5 cursor-pointer select-none font-medium text-base-content">
                    <input
                        type="checkbox"
                        :checked="allPageSelected"
                        @change="togglePageSelection()"
                        class="h-4 w-4 rounded border-base-300 bg-base-200 accent-primary cursor-pointer"
                    >
                    <span>Seleccionar página ({{ $posts->count() }} visibles en página {{ $posts->currentPage() }})</span>
                </label>

                <div class="text-base-content/65 text-[11px]">
                    <span x-show="selectedPosts.length === 0">Ningún registro seleccionado</span>
                    <span x-show="selectedPosts.length > 0" x-cloak class="font-semibold text-base-content">
                        <span x-text="selectedPosts.length"></span> de {{ $posts->count() }} seleccionados en esta página
                    </span>
                </div>
            </div>
        @endif

        <div
            x-show="selectedPosts.length > 0"
            x-cloak
            x-transition:enter="transition ease-out duration-150"
            x-transition:enter-start="opacity-0 -translate-y-1"
            x-transition:enter-end="opacity-100 translate-y-0"
            class="sticky top-20 z-30 rounded-[var(--radius-box)] border border-primary/50 bg-base-100 shadow-2xl p-3.5 flex flex-wrap items-center justify-between gap-3"
        >
            <div class="flex items-center gap-2.5">
                <span class="px-2.5 py-1 bg-primary text-primary-content text-xs font-bold rounded-[var(--radius-field)]">
                    <span x-text="selectedPosts.length"></span> SELECCIONADOS
                </span>
                <span class="text-xs text-base-content/70 hidden md:inline">Solo afecta a los registros marcados de la página actual.</span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    @click="bulkApproveConfirmOpen = true"
                    :disabled="isSubmitting || selectedPosts.length === 0"
                    class="h-8 px-3 rounded-[var(--radius-field)] border border-success/50 bg-success/15 text-success hover:bg-success/25 text-xs font-semibold transition-colors disabled:opacity-50 inline-flex items-center gap-1.5 cursor-pointer"
                >
                    <span>✅ Publicar Seleccionadas</span>
                </button>

                <button
                    type="button"
                    @click="bulkScheduleOpen = true"
                    :disabled="isSubmitting || selectedPosts.length === 0"
                    class="h-8 px-3 rounded-[var(--radius-field)] border border-warning/50 bg-warning/15 text-warning hover:bg-warning/25 text-xs font-semibold transition-colors cursor-pointer"
                >
                    <span>⏳ Programar Fecha</span>
                </button>

                <button
                    type="button"
                    @click="bulkRejectConfirmOpen = true"
                    :disabled="isSubmitting || selectedPosts.length === 0"
                    class="h-8 px-3 rounded-[var(--radius-field)] border border-base-300 bg-base-200 text-base-content hover:bg-base-300 text-xs font-semibold transition-colors disabled:opacity-50 inline-flex items-center gap-1.5 cursor-pointer"
                >
                    <span>❌ Rechazar</span>
                </button>

                <button
                    type="button"
                    @click="bulkTrashConfirmOpen = true"
                    :disabled="isSubmitting || selectedPosts.length === 0"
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
            @forelse ($posts as $post)
                @php
                    $meta = $post->sanitizedMeta;
                    $hasActiveEmbargo = $meta && $meta->is_embargo_active && $meta->embargo_until?->isFuture();
                    $pendingIncident = $post->incidents->first();
                    $classification = \App\Support\EditorialClassification::resolve($post);
                    $mediaInv = app(\App\Services\EmailMediaInventoryExtractor::class)->getEffectiveInventory($meta?->media_inventory, is_array($post->content) ? json_encode($post->content) : (string) $post->content);
                    $sourceInfo = app(\App\Services\EmailSenderSourceResolver::class)->resolve((string) ($post->author_email ?? $meta?->sender_email));
                    $typeBadgeClass = $classification['has_conflict']
                        ? 'border-error/40 bg-error/15 text-error'
                        : match ($classification['type']) {
                            'noticia' => 'border-info/40 bg-info/15 text-info',
                            'efemeride' => 'border-warning/40 bg-warning/15 text-warning',
                            default => 'border-base-300 bg-base-200 text-base-content/80',
                        };
                    $imgRecStatus = $meta?->image_recovery_status;
                    $imgNextRetry = $meta?->image_recovery_next_retry_at?->timezone('Europe/Madrid');
                    $imgLastErr = $meta?->image_recovery_last_error;
                    $imgAttempts = (int) ($meta?->image_recovery_attempts ?? 0);
                @endphp
                <article class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-3.5 shadow-lg space-y-3 min-w-0">
                    {{-- Fila superior: Checkbox + Estado Principal + Tipo --}}
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <input
                                type="checkbox"
                                value="{{ $post->id }}"
                                :checked="selectedPosts.includes({{ $post->id }})"
                                @change="togglePost({{ $post->id }})"
                                aria-label="Seleccionar {{ $post->title }}"
                                class="h-4 w-4 rounded border-base-300 bg-base-200 accent-primary cursor-pointer"
                            >
                            @if ($post->status === 'published' || $post->is_published)
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-success/15 text-success border border-success/35">PUBLICADO</span>
                            @elseif ($post->status === 'scheduled')
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-info/15 text-info border border-info/35">⏳ PROGRAMADO</span>
                            @elseif ($post->status === 'rejected')
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-error/15 text-error border border-error/35">RECHAZADO</span>
                            @else
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-base-200 text-base-content border border-base-300">BORRADOR</span>
                            @endif

                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold uppercase border {{ $typeBadgeClass }}">
                                <span>{{ $classification['icon'] }}</span>
                                <span>{{ $classification['label'] }}</span>
                            </span>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5">
                            @if ($hasActiveEmbargo)
                                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-warning/15 text-warning border border-warning/35">⏳ {{ $meta->embargo_until->format('d/m H:i') }}</span>
                            @endif
                            @if ($pendingIncident)
                                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-error/15 text-error border border-error/35">🚨 Incidencia</span>
                            @endif
                        </div>
                    </div>

                    {{-- Título y miniatura --}}
                    <div class="flex items-start gap-3 min-w-0">
                        @if ($post->featured_image_url)
                            <img src="{{ $post->featured_image_url }}" alt="" class="w-12 h-12 shrink-0 object-cover rounded-[var(--radius-field)] border border-base-300 bg-base-200">
                        @else
                            <div class="w-12 h-12 shrink-0 rounded-[var(--radius-field)] border border-base-300 bg-base-200 flex items-center justify-center text-[10px] font-mono text-base-content/50 text-center">
                                Sin img
                            </div>
                        @endif
                        <div class="min-w-0 flex-1">
                            <button type="button" @click="openQuickView({{ $post->id }})" class="text-left text-sm font-semibold text-base-content hover:text-primary transition-colors break-words">
                                {{ $post->title }}
                            </button>
                            <div class="mt-0.5 text-[11px] text-base-content/65 truncate">
                                {{ $sourceInfo['source']?->name ?? ($post->author_email ?: 'Remitente no registrado') }}
                            </div>
                        </div>
                    </div>

                    {{-- Acción principal inmediata --}}
                    <div class="flex flex-wrap items-center gap-2 pt-1">
                        @if ($post->status === 'rejected')
                            <form action="{{ route('admin.editorial.restore', $post) }}" method="POST" class="inline" onsubmit="return confirm('¿Devolver esta pieza rechazada a la pestaña Por revisar?')">
                                @csrf
                                <x-button type="submit" size="sm" color="warning" appearance="soft">↩️ Devolver a revisión</x-button>
                            </form>
                        @elseif (!$post->is_published && $post->status !== 'published')
                            @if ($post->hasPendingSources())
                                <x-button type="button" size="sm" color="warning" appearance="soft" x-on:click="openQuickView({{ $post->id }})">
                                    Revisar Fuentes
                                </x-button>
                            @else
                                <x-button type="button" size="sm" color="success" x-on:click="openSingleApprove({{ $post->id }}, @js($post->title))">
                                    Publicar
                                </x-button>
                            @endif
                        @endif

                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="openQuickView({{ $post->id }})">
                            Vista rápida
                        </x-button>
                        <x-button size="sm" appearance="outline" color="neutral" :href="route('admin.posts.edit', $post)">
                            Editar
                        </x-button>
                    </div>

                    {{-- Desplegable accesible con motivos, remitente, multimedia y acciones secundarias --}}
                    <details class="rounded-[var(--radius-field)] border border-base-300 bg-base-200/70 p-2.5 text-xs">
                        <summary class="cursor-pointer font-medium text-base-content/85 flex items-center justify-between">
                            <span>Detalles para decidir y más acciones</span>
                            <span class="text-base-content/55">▼</span>
                        </summary>
                        <div class="mt-2.5 space-y-2.5 border-t border-base-300 pt-2.5">
                            <p class="text-base-content/75 leading-relaxed break-words">
                                {{ $post->excerpt ?: Str::limit(strip_tags(is_array($post->content) ? json_encode($post->content) : $post->content), 160) }}
                            </p>

                            @if ($classification['has_conflict'] || $meta?->incident_reason)
                                <div class="rounded-[var(--radius-field)] border border-warning/35 bg-warning/10 p-2 text-[11px] text-warning break-words">
                                    <strong>Motivo / decisión:</strong> {{ $classification['has_conflict'] ? $classification['conflict_reason'] : $meta->incident_reason }}
                                </div>
                            @endif

                            @if ($imgRecStatus && in_array($imgRecStatus, ['pending_retry', 'permanent_failure', 'exhausted'], true))
                                <div class="rounded-[var(--radius-field)] border border-error/35 bg-error/10 p-2 text-[11px] text-error break-words">
                                    <strong>Estado imagen ({{ $imgRecStatus }}):</strong> {{ $imgLastErr ?: 'Requiere revisión de portada.' }}
                                </div>
                            @endif

                            <div class="grid grid-cols-2 gap-2 text-[11px] text-base-content/75">
                                <div class="min-w-0">
                                    <span class="text-base-content/55 block">Agencia / Correo:</span>
                                    <strong class="text-base-content block truncate">{{ $sourceInfo['source']?->name ?? 'No registrado' }}</strong>
                                    <span class="font-mono text-[10px] break-all">{{ $post->author_email ?: 'Sin remitente' }}</span>
                                </div>
                                <div>
                                    <span class="text-base-content/55 block">Multimedia y destino:</span>
                                    <span>Fotos {{ $mediaInv['attached_photos_count'] ?? 'N/D' }}/{{ $mediaInv['linked_photos_count'] }} · Vídeos {{ $mediaInv['linked_videos_count'] }} · Audios {{ $mediaInv['attached_mp3s_count'] ?? 'N/D' }}</span>
                                    <span class="block text-[10px] text-base-content/60">Sección: {{ $classification['destination'] }}</span>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-2 pt-1 border-t border-base-300">
                                @if (!$post->is_published && $post->status !== 'published' && $post->status !== 'rejected')
                                    @if ((empty($post->featured_image) && !empty($meta?->image_candidate_url)) || ($meta && in_array($meta->image_recovery_status, ['pending_retry', 'exhausted'], true)))
                                        <form action="{{ route('admin.editorial.reevaluate', $post) }}" method="POST" class="inline">
                                            @csrf
                                            <x-button type="submit" size="sm" color="info" appearance="soft">🔄 Reevaluar imagen</x-button>
                                        </form>
                                    @endif
                                    <x-button type="button" size="sm" color="error" appearance="soft" x-on:click="openReject({{ $post->id }})">
                                        Rechazar
                                    </x-button>
                                @endif
                                <x-copy-public-link :item="$post" />
                                <x-content-trash-action :item="$post" kind="posts" />
                            </div>
                        </div>
                    </details>
                </article>
            @empty
                <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-8 text-center text-sm text-base-content/65">
                    No se encontraron noticias en la bandeja editorial.
                </div>
            @endforelse
        </div>

        {{-- 5B. Tabla Principal de Escritorio (lg+): ancho completo, estado inmediato y motivos extensos desplegables --}}
        <div class="hidden lg:block rounded-[var(--radius-box)] border border-base-300 bg-base-100 shadow-xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-base-300 bg-base-200/80 text-[11px] font-semibold uppercase tracking-wider text-base-content/70">
                        <tr>
                            <th class="p-3 w-10 text-center">
                                <input
                                    type="checkbox"
                                    :checked="allPageSelected"
                                    @change="togglePageSelection()"
                                    class="h-4 w-4 rounded border-base-300 bg-base-100 accent-primary cursor-pointer"
                                    title="Seleccionar los registros visibles en esta página"
                                >
                            </th>
                            <th class="p-3 w-15">Portada</th>
                            <th class="p-3 min-w-[17rem]">Titular, Clasificación y Decisión</th>
                            <th class="p-3 w-32">Estado</th>
                            <th class="p-3 w-44">Agencia / Remitente</th>
                            <th class="p-3 w-36">Multimedia</th>
                            <th class="p-3 w-52 text-right pr-3.5">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-base-300/70 text-base-content/85">
                        @forelse ($posts as $post)
                            @php
                                $meta = $post->sanitizedMeta;
                                $hasActiveEmbargo = $meta && $meta->is_embargo_active && $meta->embargo_until?->isFuture();
                                $pendingIncident = $post->incidents->first();
                                $classification = \App\Support\EditorialClassification::resolve($post);
                                $mediaInv = app(\App\Services\EmailMediaInventoryExtractor::class)->getEffectiveInventory($meta?->media_inventory, is_array($post->content) ? json_encode($post->content) : (string) $post->content);
                                $sourceInfo = app(\App\Services\EmailSenderSourceResolver::class)->resolve((string) ($post->author_email ?? $meta?->sender_email));
                                $typeBadgeClass = $classification['has_conflict']
                                    ? 'border-error/40 bg-error/15 text-error'
                                    : match ($classification['type']) {
                                        'noticia' => 'border-info/40 bg-info/15 text-info',
                                        'efemeride' => 'border-warning/40 bg-warning/15 text-warning',
                                        default => 'border-base-300 bg-base-200 text-base-content/80',
                                    };

                                $imgRecStatus = $meta?->image_recovery_status;
                                $imgNextRetry = $meta?->image_recovery_next_retry_at?->timezone('Europe/Madrid');
                                $imgLastErr = $meta?->image_recovery_last_error;
                                $imgAttempts = (int) ($meta?->image_recovery_attempts ?? 0);

                                $primaryDecisionSummary = null;
                                $primaryDecisionTone = 'warning';
                                if ($post->status === 'rejected' && $meta?->incident_reason) {
                                    $primaryDecisionSummary = 'Motivo de rechazo: ' . $meta->incident_reason;
                                    $primaryDecisionTone = 'error';
                                } elseif ($classification['has_conflict']) {
                                    $primaryDecisionSummary = $classification['conflict_reason'];
                                    $primaryDecisionTone = 'error';
                                } elseif ($currentTab === 'review' && $meta?->incident_reason) {
                                    $primaryDecisionSummary = 'Motivo vigente: ' . $meta->incident_reason;
                                    $primaryDecisionTone = 'warning';
                                }

                                $isLongDecisionSummary = $primaryDecisionSummary !== null && mb_strlen($primaryDecisionSummary) > 95;
                                $hasTechnicalDetails = in_array($imgRecStatus, ['pending_retry', 'permanent_failure', 'exhausted', 'recovered'], true)
                                    || (bool) $meta?->forced_as_draft
                                    || ! empty($post->source_subject);
                                $hasExtendedRowDetails = $isLongDecisionSummary || $hasTechnicalDetails;
                            @endphp
                            <tr class="hover:bg-base-200/40 transition-colors align-top">
                                <td class="p-3.5 text-center align-top pt-4">
                                    <input
                                        type="checkbox"
                                        value="{{ $post->id }}"
                                        :checked="selectedPosts.includes({{ $post->id }})"
                                        @change="togglePost({{ $post->id }})"
                                        aria-label="Seleccionar {{ $post->title }}"
                                        class="post-select-checkbox h-4 w-4 rounded border-base-300 bg-base-200 accent-primary cursor-pointer"
                                    >
                                </td>

                                <td class="p-3.5">
                                    @if ($post->featured_image_url)
                                        <img src="{{ $post->featured_image_url }}" alt="Portada" class="w-13 h-13 object-cover rounded-[var(--radius-field)] border border-base-300 bg-base-200">
                                    @else
                                        <div class="w-13 h-13 rounded-[var(--radius-field)] border border-base-300 bg-base-200 flex items-center justify-center text-base-content/50 text-[10px] font-mono text-center px-1">
                                            Sin Portada
                                        </div>
                                    @endif
                                </td>

                                <td class="p-3.5 space-y-1.5">
                                    <div class="flex flex-wrap items-center gap-1.5 text-[10px]">
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full font-bold uppercase tracking-wider border {{ $typeBadgeClass }}">
                                            <span aria-hidden="true">{{ $classification['icon'] }}</span>
                                            <span>{{ $classification['label'] }}</span>
                                        </span>

                                        @if ($classification['type'] === 'efemeride' && ! empty($classification['historical_year']))
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full font-semibold border border-warning/35 bg-warning/10 text-warning">
                                                Año {{ $classification['historical_year'] }}
                                            </span>
                                        @endif

                                        @if ($classification['has_conflict'])
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full font-bold border border-error/40 bg-error/15 text-error">
                                                ⚠️ Conflicto de clasificación
                                            </span>
                                        @endif

                                        <span class="text-base-content/60">
                                            @if ($currentTab === 'published' && $post->published_at)
                                                Publicada {{ $post->published_at->format('d/m/Y H:i') }}
                                            @else
                                                Recibido {{ $post->created_at->diffForHumans() }}
                                            @endif
                                            · {{ $classification['destination'] }}
                                        </span>
                                    </div>

                                    <div>
                                        <button
                                            type="button"
                                            @click="openQuickView({{ $post->id }})"
                                            class="text-left text-sm font-semibold text-base-content hover:text-primary transition-colors cursor-pointer leading-snug"
                                        >
                                            {{ $post->title }}
                                        </button>
                                        <p class="mt-0.5 text-base-content/65 line-clamp-1 text-xs">
                                            {{ $post->excerpt ?: Str::limit(strip_tags(is_array($post->content) ? json_encode($post->content) : $post->content), 150) }}
                                        </p>
                                    </div>

                                    @if ($primaryDecisionSummary && ! $isLongDecisionSummary)
                                        <p class="text-[11px] leading-snug {{ $primaryDecisionTone === 'error' ? 'text-error' : 'text-warning' }}">
                                            {{ $primaryDecisionSummary }}
                                        </p>
                                    @endif

                                    @if ($hasExtendedRowDetails)
                                        <details class="group rounded-[var(--radius-field)] border border-base-300 bg-base-200/70 px-2.5 py-1.5 text-[11px]">
                                            <summary class="cursor-pointer font-medium flex flex-wrap items-center justify-between gap-2 list-none">
                                                <span class="truncate max-w-xl {{ $isLongDecisionSummary ? ($primaryDecisionTone === 'error' ? 'text-error' : 'text-warning') : 'text-base-content/75' }}">
                                                    @if ($isLongDecisionSummary)
                                                        <span class="group-open:hidden">{{ Str::limit($primaryDecisionSummary, 90) }}</span>
                                                        <span class="hidden group-open:inline font-semibold text-base-content">Explicación completa y detalle técnico</span>
                                                    @elseif ($imgRecStatus === 'pending_retry')
                                                        🔄 Recuperación de imagen en curso (intento {{ $imgAttempts }}/{{ \App\Services\EditorialImageService::MAX_RECOVERY_ATTEMPTS }})
                                                    @elseif (in_array($imgRecStatus, ['permanent_failure', 'exhausted'], true))
                                                        ⛔ Incidencia de imagen ({{ $imgRecStatus }})
                                                    @elseif ($imgRecStatus === 'recovered')
                                                        ✅ Imagen recuperada · ver asunto y metadatos
                                                    @else
                                                        Asunto original y notas técnicas
                                                    @endif
                                                </span>
                                                <span class="text-[10px] text-primary shrink-0">
                                                    <span class="group-open:hidden">Detalle ▼</span>
                                                    <span class="hidden group-open:inline">Ocultar ▲</span>
                                                </span>
                                            </summary>
                                            <div class="mt-2 pt-2 border-t border-base-300 space-y-1.5 text-base-content/80 leading-relaxed break-words">
                                                @if ($isLongDecisionSummary)
                                                    <div class="{{ $primaryDecisionTone === 'error' ? 'text-error' : 'text-warning' }}">
                                                        {{ $primaryDecisionSummary }}
                                                    </div>
                                                @endif

                                                @if ($currentTab === 'review')
                                                    @if ($imgRecStatus === 'pending_retry')
                                                        <div class="text-info">
                                                            <strong>🔄 Recuperación técnica de imagen ({{ $imgAttempts }}/{{ \App\Services\EditorialImageService::MAX_RECOVERY_ATTEMPTS }}):</strong>
                                                            {{ $imgLastErr ?: 'Fallo temporal de descarga' }}
                                                            @if ($imgNextRetry)
                                                                · Próximo reintento: {{ $imgNextRetry->format('d/m/Y H:i') }} (Europe/Madrid)
                                                            @endif
                                                        </div>
                                                    @elseif ($imgRecStatus === 'recovered')
                                                        <div class="text-success">✅ Imagen recuperada ({{ $imgAttempts > 0 ? "intento {$imgAttempts}" : 'verificada' }})</div>
                                                    @elseif ($imgRecStatus === 'permanent_failure')
                                                        <div class="text-error"><strong>⛔ Fallo permanente de imagen:</strong> {{ $imgLastErr ?: 'Requiere carga o sustitución manual autorizada.' }}</div>
                                                    @elseif ($imgRecStatus === 'exhausted')
                                                        <div class="text-error"><strong>⚠️ Reintentos de imagen agotados ({{ $imgAttempts }}):</strong> {{ $imgLastErr ?: 'Requiere intervención manual.' }}</div>
                                                    @endif

                                                    @if ($meta?->forced_as_draft)
                                                        <div class="text-base-content/70">📝 Importado como borrador forzado (--as-draft)</div>
                                                    @endif
                                                @endif

                                                @if ($post->source_subject)
                                                    <div class="text-base-content/65"><strong>Asunto original:</strong> "{{ $post->source_subject }}"</div>
                                                @endif
                                            </div>
                                        </details>
                                    @endif
                                </td>

                                {{-- Estado principal inmediato + alertas críticas --}}
                                <td class="p-3.5 space-y-1.5">
                                    <div>
                                        @if ($post->status === 'published' || $post->is_published)
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-success/15 text-success border border-success/35">
                                                PUBLICADO
                                            </span>
                                        @elseif ($post->status === 'scheduled')
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-info/15 text-info border border-info/35">
                                                ⏳ PROGRAMADO
                                            </span>
                                        @elseif ($post->status === 'rejected')
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-error/15 text-error border border-error/35">
                                                RECHAZADO
                                            </span>
                                        @else
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-base-200 text-base-content border border-base-300">
                                                BORRADOR
                                            </span>
                                        @endif
                                    </div>

                                    @if ($hasActiveEmbargo)
                                        <div class="inline-flex items-center gap-1 text-[10px] font-semibold text-warning bg-warning/15 border border-warning/35 px-2 py-0.5 rounded-[var(--radius-field)]">
                                            <span>⏳ {{ $meta->embargo_until->format('d/m H:i') }}</span>
                                        </div>
                                    @endif

                                    @if ($pendingIncident)
                                        <div class="inline-flex items-center gap-1 text-[10px] font-semibold text-error bg-error/15 border border-error/35 px-2 py-0.5 rounded-[var(--radius-field)]">
                                            <span>🚨 Incidencia</span>
                                        </div>
                                    @endif

                                    @if (!$post->is_published && $post->status !== 'published' && $post->status !== 'rejected' && $post->hasPendingSources())
                                        <div class="inline-flex items-center gap-1 text-[10px] font-semibold text-warning bg-warning/10 border border-warning/30 px-2 py-0.5 rounded-[var(--radius-field)]">
                                            <span>🔗 Fuentes pend.</span>
                                        </div>
                                    @endif
                                </td>

                                {{-- Agencia / Sello con ancho suficiente --}}
                                <td class="p-3.5 space-y-1">
                                    <div class="font-semibold text-base-content text-xs leading-snug break-words">
                                        {{ $sourceInfo['source']?->name ?? 'Remitente No Registrado' }}
                                    </div>
                                    <div class="text-[11px] font-mono text-base-content/65 break-all" title="{{ $post->author_email }}">
                                        {{ $post->author_email ?: 'Sin remitente' }}
                                    </div>
                                    <div>
                                        @if ($sourceInfo['status'] === 'authorized')
                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-success/15 text-success border border-success/30">🛡️ AUTORIZADA</span>
                                        @elseif ($sourceInfo['status'] === 'pending')
                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-warning/15 text-warning border border-warning/30">⏳ PENDIENTE</span>
                                        @elseif ($sourceInfo['status'] === 'blocked')
                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-error/15 text-error border border-error/30">🚫 BLOQUEADA</span>
                                        @else
                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-base-200 text-base-content/70 border border-base-300">ℹ️ NO REGISTRADA</span>
                                        @endif
                                    </div>
                                </td>

                                {{-- Multimedia compacta en rejilla 2x2 --}}
                                <td class="p-3.5">
                                    <div class="grid grid-cols-2 gap-1.5 text-[11px]">
                                        <span class="rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2 py-1" title="Fotografías adjuntas / enlazadas">
                                            📷 <strong class="text-base-content">{{ $mediaInv['attached_photos_count'] !== null ? $mediaInv['attached_photos_count'] : 'N/D' }}/{{ $mediaInv['linked_photos_count'] }}</strong>
                                        </span>
                                        <span class="rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2 py-1" title="Vídeos enlazados">
                                            📹 <strong class="text-base-content">{{ $mediaInv['linked_videos_count'] }}</strong>
                                        </span>
                                        <span class="rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2 py-1" title="Audios MP3 adjuntos">
                                            🎵 <strong class="text-base-content">{{ $mediaInv['attached_mp3s_count'] !== null ? $mediaInv['attached_mp3s_count'] : 'N/D' }}</strong>
                                        </span>
                                        <span class="rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-2 py-1" title="Documentos adjuntos">
                                            📄 <strong class="text-base-content">{{ $mediaInv['attached_docs_count'] !== null ? $mediaInv['attached_docs_count'] : 'N/D' }}</strong>
                                        </span>
                                    </div>
                                </td>

                                {{-- Acciones alineadas y consistentes --}}
                                <td class="p-3.5 pr-4 text-right">
                                    <div class="flex flex-wrap items-center justify-end gap-1.5">
                                        @if ($post->status === 'rejected')
                                            <form action="{{ route('admin.editorial.restore', $post) }}" method="POST" class="inline" onsubmit="return confirm('¿Devolver esta pieza rechazada a la pestaña Por revisar?')">
                                                @csrf
                                                <x-button type="submit" size="sm" color="warning" appearance="soft">↩️ Revisar</x-button>
                                            </form>
                                        @elseif (!$post->is_published && $post->status !== 'published')
                                            @if ($post->hasPendingSources())
                                                <x-button type="button" size="sm" color="warning" appearance="soft" x-on:click="openQuickView({{ $post->id }})">
                                                    Fuentes
                                                </x-button>
                                            @else
                                                <x-button type="button" size="sm" color="success" appearance="soft" x-on:click="openSingleApprove({{ $post->id }}, @js($post->title))">
                                                    Publicar
                                                </x-button>
                                            @endif

                                            @if ((empty($post->featured_image) && !empty($meta?->image_candidate_url)) || ($meta && in_array($meta->image_recovery_status, ['pending_retry', 'exhausted'], true)))
                                                <form action="{{ route('admin.editorial.reevaluate', $post) }}" method="POST" class="inline">
                                                    @csrf
                                                    <x-button type="submit" size="sm" color="info" appearance="ghost" title="Reevaluar descarga de imagen">🔄</x-button>
                                                </form>
                                            @endif
                                        @endif

                                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="openQuickView({{ $post->id }})" title="Vista rápida">
                                            Vista
                                        </x-button>
                                        <x-button size="sm" appearance="outline" color="neutral" :href="route('admin.posts.edit', $post)">
                                            Editar
                                        </x-button>

                                        @if (!$post->is_published && $post->status !== 'published' && $post->status !== 'rejected')
                                            <x-button type="button" size="sm" color="error" appearance="ghost" x-on:click="openReject({{ $post->id }})" title="Rechazar pieza">
                                                Rechazar
                                            </x-button>
                                        @endif

                                        <x-copy-public-link :item="$post" />
                                        <x-content-trash-action :item="$post" kind="posts" />
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="p-12 text-center text-base-content/60">
                                    No se encontraron noticias en la bandeja editorial.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @if ($posts->hasPages())
            <div class="mt-4">
                {{ $posts->links() }}
            </div>
        @endif

        {{-- DRAWER LATERAL DE VISTA RÁPIDA (QUICK VIEW) --}}
        <div
            x-show="quickViewOpen"
            x-cloak
            class="fixed inset-0 z-50 overflow-hidden bg-base-100/80 backdrop-blur-sm"
            @keydown.escape.window="quickViewOpen = false"
        >
            <div class="absolute inset-y-0 right-0 max-w-full flex pl-6 sm:pl-10">
                <div
                    class="w-screen max-w-2xl border-l border-base-300 bg-base-100 p-5 sm:p-6 shadow-2xl overflow-y-auto space-y-5"
                    @click.away="quickViewOpen = false"
                >
                    <div class="flex items-center justify-between border-b border-base-300 pb-4">
                        <div>
                            <span class="text-[10px] uppercase font-bold tracking-widest text-primary">Bandeja Editorial</span>
                            <h2 class="font-display text-lg uppercase tracking-wider text-base-content mt-0.5">Vista Rápida de Noticia</h2>
                        </div>
                        <button type="button" @click="quickViewOpen = false" class="text-base-content/70 hover:text-base-content text-lg cursor-pointer">✕</button>
                    </div>

                    <template x-if="quickViewLoading">
                        <div class="py-16 text-center text-base-content/70">
                            <div class="animate-spin inline-block w-6 h-6 border-2 border-current border-t-transparent text-primary rounded-full"></div>
                            <p class="mt-2 text-xs">Cargando detalles del comunicado...</p>
                        </div>
                    </template>

                    <template x-if="!quickViewLoading && quickViewData">
                        <div class="space-y-5 text-xs">
                            <div class="flex flex-wrap border-b border-base-300 text-xs font-medium">
                                <button type="button" @click="quickViewTab = 'summary'" :class="quickViewTab === 'summary' ? 'border-b-2 border-primary text-base-content' : 'text-base-content/65 hover:text-base-content'" class="pb-2 px-3 cursor-pointer">Resumen</button>
                                <button type="button" @click="quickViewTab = 'content'" :class="quickViewTab === 'content' ? 'border-b-2 border-primary text-base-content' : 'text-base-content/65 hover:text-base-content'" class="pb-2 px-3 cursor-pointer">Contenido</button>
                                <button type="button" @click="quickViewTab = 'media'" :class="quickViewTab === 'media' ? 'border-b-2 border-primary text-base-content' : 'text-base-content/65 hover:text-base-content'" class="pb-2 px-3 cursor-pointer">Multimedia</button>
                                <button type="button" @click="quickViewTab = 'security'" :class="quickViewTab === 'security' ? 'border-b-2 border-primary text-base-content' : 'text-base-content/65 hover:text-base-content'" class="pb-2 px-3 inline-flex items-center gap-1.5 cursor-pointer">
                                    <span>Auditoría y Fuentes</span>
                                    <template x-if="quickViewData.meta && quickViewData.meta.has_pending_sources">
                                        <span class="text-[10px] px-1.5 py-0.5 rounded font-mono font-bold bg-warning/20 text-warning border border-warning/35" x-text="quickViewData.meta.pending_sources.length"></span>
                                    </template>
                                </button>
                            </div>

                            <div x-show="quickViewTab === 'summary'" class="space-y-4">
                                <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4 space-y-2.5">
                                    <div class="flex flex-wrap items-center gap-2" x-show="quickViewData.classification">
                                        <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider border border-base-300 bg-base-100 text-base-content">
                                            <span x-text="quickViewData.classification ? quickViewData.classification.icon : ''"></span>
                                            <span x-text="quickViewData.classification ? quickViewData.classification.label : 'Sin clasificar'"></span>
                                        </span>
                                        <span class="text-[11px] text-base-content/80">
                                            Sección: <strong class="text-base-content" x-text="quickViewData.classification ? quickViewData.classification.destination : 'Sin sección asignada'"></strong>
                                        </span>
                                        <template x-if="quickViewData.classification && quickViewData.classification.type === 'efemeride' && quickViewData.classification.historical_year">
                                            <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold border border-warning/35 bg-warning/10 text-warning">
                                                Año histórico: <span x-text="quickViewData.classification.historical_year"></span>
                                            </span>
                                        </template>
                                    </div>

                                    <template x-if="quickViewData.classification && quickViewData.classification.has_conflict">
                                        <div class="rounded-[var(--radius-field)] border border-error/35 bg-error/10 p-2.5 text-[11px] text-error" x-text="quickViewData.classification.conflict_reason"></div>
                                    </template>

                                    <div class="text-[10px] uppercase text-base-content/65 font-semibold">Titular</div>
                                    <div class="text-base font-semibold text-base-content" x-text="quickViewData.title"></div>
                                    <div class="text-xs text-base-content/80 mt-2" x-text="quickViewData.excerpt"></div>
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                                    <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-3">
                                        <div class="text-[10px] uppercase text-base-content/65 font-semibold">Remitente</div>
                                        <div class="text-base-content mt-1 break-all" x-text="quickViewData.author_email"></div>
                                    </div>
                                    <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-3">
                                        <div class="text-[10px] uppercase text-base-content/65 font-semibold">Estado</div>
                                        <div class="text-base-content mt-1 uppercase" x-text="quickViewData.status"></div>
                                    </div>
                                </div>

                                <template x-if="quickViewData.meta && quickViewData.meta.editorial_notes">
                                    <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4">
                                        <div class="text-[10px] uppercase text-base-content/65 font-semibold">Notas Editoriales</div>
                                        <div class="text-base-content/85 mt-1" x-text="quickViewData.meta.editorial_notes"></div>
                                    </div>
                                </template>
                            </div>

                            <div x-show="quickViewTab === 'content'" class="space-y-4 text-xs">
                                <template x-if="quickViewData.featured_image">
                                    <div class="rounded-[var(--radius-box)] border border-base-300 overflow-hidden">
                                        <img :src="quickViewData.featured_image" class="w-full h-48 object-cover" alt="">
                                    </div>
                                </template>
                                <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4 space-y-3">
                                    <div class="text-[10px] uppercase text-base-content/65 font-semibold">Vista Previa de Redacción</div>
                                    <div class="text-base-content/85 leading-relaxed whitespace-pre-line break-words" x-text="quickViewData.content_preview"></div>
                                </div>
                            </div>

                            <div x-show="quickViewTab === 'media'" class="space-y-4 text-xs">
                                <div class="grid grid-cols-2 gap-3">
                                    <div class="rounded-[var(--radius-box)] border border-base-300 p-3 bg-base-200">
                                        <div class="text-[10px] uppercase text-base-content/65 font-semibold">Fotografías</div>
                                        <div class="text-base-content mt-1" x-text="(quickViewData.media_inventory.attached_photos_count !== null ? quickViewData.media_inventory.attached_photos_count : 'N/D') + ' adjuntas / ' + quickViewData.media_inventory.linked_photos_count + ' enlazadas'"></div>
                                    </div>
                                    <div class="rounded-[var(--radius-box)] border border-base-300 p-3 bg-base-200">
                                        <div class="text-[10px] uppercase text-base-content/65 font-semibold">Audio / MP3</div>
                                        <div class="text-base-content mt-1" x-text="(quickViewData.media_inventory.attached_mp3s_count !== null ? quickViewData.media_inventory.attached_mp3s_count : 'N/D') + ' MP3 / ' + quickViewData.media_inventory.linked_music_count + ' enlaces'"></div>
                                    </div>
                                </div>

                                <div class="rounded-[var(--radius-box)] border border-base-300 p-4 bg-base-200 space-y-3">
                                    <div class="flex items-center justify-between">
                                        <div class="text-[10px] uppercase text-base-content/65 font-semibold">Material de Prensa Privado (Enlaces detectados)</div>
                                        <span class="text-[10px] px-2 py-0.5 rounded-full border border-base-300 bg-base-100 text-base-content" x-text="(quickViewData.press_materials ? quickViewData.press_materials.length : 0) + ' enlaces'"></span>
                                    </div>

                                    <template x-if="!quickViewData.press_materials || quickViewData.press_materials.length === 0">
                                        <p class="text-[11px] text-base-content/70">No hay enlaces privados de descarga o plataformas de prensa registrados para esta noticia.</p>
                                    </template>

                                    <div class="space-y-2.5" x-show="quickViewData.press_materials && quickViewData.press_materials.length > 0">
                                        <template x-for="pml in quickViewData.press_materials" :key="pml.id">
                                            <div class="rounded-[var(--radius-field)] border border-base-300 bg-base-100 p-3 space-y-2">
                                                <div class="flex flex-wrap items-center justify-between gap-2">
                                                    <div class="flex flex-wrap items-center gap-1.5">
                                                        <span class="font-semibold text-base-content uppercase text-[11px]" x-text="pml.provider_label"></span>
                                                        <span class="rounded border px-1.5 py-0.5 text-[10px] font-semibold" :class="pml.status_badge_classes" x-text="pml.status_label"></span>
                                                        <span class="rounded border border-base-300 bg-base-200 px-1.5 py-0.5 text-[10px] text-base-content/80" x-text="pml.capability_label"></span>
                                                    </div>

                                                    <div class="flex items-center gap-1.5">
                                                        <template x-if="pml.can_download">
                                                            <a :href="pml.download_url" class="inline-flex items-center rounded-[var(--radius-field)] bg-primary px-2.5 py-1 text-[10px] font-semibold text-primary-content" x-text="'Descargar (' + (pml.human_file_size || 'archivo') + ')'"></a>
                                                        </template>
                                                        <template x-if="pml.can_retry">
                                                            <form :action="pml.retry_url" method="POST" class="inline">
                                                                @csrf
                                                                <button type="submit" class="inline-flex items-center rounded-[var(--radius-field)] border border-info/35 bg-info/15 hover:bg-info/25 px-2.5 py-1 text-[10px] font-medium text-info cursor-pointer">Comprobar</button>
                                                            </form>
                                                        </template>
                                                    </div>
                                                </div>

                                                <div class="font-mono text-[10px] text-base-content/80 break-all" x-text="pml.redacted_url"></div>
                                                <div class="text-[11px] text-base-content/70" x-show="pml.last_result_reason" x-text="pml.last_result_reason"></div>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </div>

                            <div x-show="quickViewTab === 'security'" class="space-y-4 text-xs">
                                <div class="rounded-[var(--radius-box)] border border-base-300 p-4 bg-base-200 space-y-2">
                                    <div class="text-[10px] uppercase text-base-content/65 font-semibold">Verificación del Remitente</div>
                                    <div>Agencia: <strong class="text-base-content" x-text="quickViewData.source.name"></strong></div>
                                    <div>Correo: <span class="text-base-content/80 break-all" x-text="quickViewData.author_email"></span></div>
                                    <div>Estado: <span class="font-bold uppercase tracking-wider" x-text="quickViewData.source.status"></span></div>
                                </div>

                                <template x-if="quickViewData.meta && quickViewData.meta.sources && quickViewData.meta.sources.length > 0">
                                    <div class="rounded-[var(--radius-box)] border border-base-300 p-4 bg-base-200 space-y-2">
                                        <div class="text-[10px] uppercase text-base-content/65 font-semibold">Fuentes Consultadas y Aprobación Editorial</div>
                                        <ul class="space-y-1.5 mt-2">
                                            <template x-for="sourceUrl in quickViewData.meta.sources" :key="sourceUrl">
                                                <li class="flex items-center justify-between gap-2 p-1.5 rounded-[var(--radius-field)] border border-base-300 bg-base-100">
                                                    <span class="text-base-content/85 font-mono text-[11px] truncate" x-text="sourceUrl"></span>
                                                    <span
                                                        class="text-[10px] px-1.5 py-0.5 rounded font-semibold shrink-0"
                                                        :class="(quickViewData.meta.approved_urls && quickViewData.meta.approved_urls.includes(sourceUrl)) ? 'bg-success/20 text-success border border-success/35' : 'bg-warning/20 text-warning border border-warning/35'"
                                                        x-text="(quickViewData.meta.approved_urls && quickViewData.meta.approved_urls.includes(sourceUrl)) ? 'Aprobada' : 'Pendiente'"
                                                    ></span>
                                                </li>
                                            </template>
                                        </ul>
                                        <template x-if="quickViewData.meta && quickViewData.meta.approved_at">
                                            <div class="text-[11px] text-success pt-2 border-t border-base-300">
                                                Aprobadas por <strong x-text="quickViewData.meta.approved_by || 'Editor'"></strong> el <span x-text="quickViewData.meta.approved_at"></span>.
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>

                            <template x-if="quickViewData.meta && quickViewData.meta.has_pending_sources">
                                <div class="rounded-[var(--radius-box)] border border-warning/40 bg-warning/10 p-3.5 space-y-2">
                                    <div class="flex items-center justify-between">
                                        <span class="text-xs font-bold text-warning uppercase tracking-wider">
                                            ⚠️ Fuentes pendientes de aprobación expresa
                                        </span>
                                        <span class="text-[10px] px-2 py-0.5 rounded font-mono font-bold bg-warning/20 text-warning border border-warning/35" x-text="quickViewData.meta.pending_sources.length + ' pendientes'"></span>
                                    </div>
                                    <p class="text-[11px] text-base-content/80">
                                        Para publicar este artículo, verifica y autoriza las siguientes direcciones externas consultadas. La aprobación es solo para las URLs marcadas y solo para esta noticia.
                                    </p>
                                    <ul class="space-y-1.5 mt-2">
                                        <template x-for="url in quickViewData.meta.pending_sources" :key="url">
                                            <li class="flex items-center justify-between gap-2 p-2 rounded-[var(--radius-field)] bg-base-100 border border-warning/30 text-[11px] font-mono text-warning break-all">
                                                <label class="flex items-center gap-2 min-w-0 cursor-pointer">
                                                    <input type="checkbox" :value="url" x-model="selectedSourceUrls" class="shrink-0 rounded border-base-300 bg-base-200 accent-primary">
                                                    <a :href="url" target="_blank" rel="noopener noreferrer" class="hover:text-base-content underline hover:no-underline truncate" x-text="url"></a>
                                                </label>
                                                <span class="text-[10px] px-1.5 py-0.5 rounded font-semibold bg-warning/20 text-warning border border-warning/35 shrink-0">Pendiente</span>
                                            </li>
                                        </template>
                                    </ul>

                                    <form :action="'/admin/editorial/' + quickViewData.id + '/approve-urls'" method="POST" class="pt-2" @submit="if (selectedSourceUrls.length === 0) { $event.preventDefault(); }">
                                        @csrf
                                        <template x-for="url in selectedSourceUrls" :key="'sel-' + url">
                                            <input type="hidden" name="urls[]" :value="url">
                                        </template>
                                        <button type="submit" :disabled="selectedSourceUrls.length === 0" class="inline-flex items-center justify-center h-8 px-3 rounded-[var(--radius-field)] bg-warning text-warning-content text-xs font-semibold disabled:opacity-50 cursor-pointer">
                                            💾 Guardar aprobación de estas fuentes
                                        </button>
                                        <p class="mt-1.5 text-[10px] text-base-content/65" x-show="selectedSourceUrls.length === 0">Marca al menos una URL para guardar su aprobación.</p>
                                        <p class="mt-1.5 text-[10px] text-base-content/65">Esto no publica la noticia. Publícala después con el botón de publicación.</p>
                                    </form>
                                </div>
                            </template>

                            <div class="border-t border-base-300 pt-4 flex flex-wrap items-center justify-between gap-3">
                                <a :href="'/admin/posts/' + quickViewData.id + '/edit'" class="inline-flex items-center justify-center h-8 px-3 rounded-[var(--radius-field)] border border-base-300 bg-base-200 hover:bg-base-300 text-base-content text-xs font-medium">
                                    ✏️ Abrir Editor Completo
                                </a>

                                <div class="flex flex-wrap items-center gap-2">
                                    <template x-if="quickViewData.status === 'rejected'">
                                        <form :action="'/admin/editorial/' + quickViewData.id + '/restore'" method="POST" onsubmit="return confirm('¿Devolver esta pieza a Por revisar?')">
                                            @csrf
                                            <button type="submit" class="inline-flex items-center justify-center h-8 px-3 rounded-[var(--radius-field)] bg-warning text-warning-content text-xs font-semibold cursor-pointer">
                                                ↩️ Devolver a revisión
                                            </button>
                                        </form>
                                    </template>

                                    <template x-if="quickViewData.status !== 'rejected' && !quickViewData.is_published && quickViewData.status !== 'published'">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <template x-if="quickViewData.meta && quickViewData.meta.has_pending_sources">
                                                <form :action="'/admin/editorial/' + quickViewData.id + '/approve'" method="POST" onsubmit="return confirm('¿Aprobar explícitamente las fuentes mostradas y publicar ahora?')">
                                                    @csrf
                                                    <input type="hidden" name="approve_explicit_sources" value="1">
                                                    <template x-for="url in quickViewData.meta.pending_sources" :key="url">
                                                        <input type="hidden" name="sources_to_approve[]" :value="url">
                                                    </template>
                                                    <button type="submit" class="inline-flex items-center justify-center h-8 px-3 rounded-[var(--radius-field)] bg-warning text-warning-content text-xs font-semibold cursor-pointer">
                                                        ✅ Aprobar estas fuentes y publicar
                                                    </button>
                                                </form>
                                            </template>

                                            <template x-if="!quickViewData.meta || !quickViewData.meta.has_pending_sources">
                                                <form :action="'/admin/editorial/' + quickViewData.id + '/approve'" method="POST" onsubmit="return confirm('¿Aprobar y publicar ahora?')">
                                                    @csrf
                                                    <button type="submit" class="inline-flex items-center justify-center h-8 px-3 rounded-[var(--radius-field)] bg-success text-success-content text-xs font-semibold cursor-pointer">
                                                        ✅ Publicar Ahora
                                                    </button>
                                                </form>
                                            </template>

                                            <button type="button" @click="quickViewOpen = false; openSchedule(quickViewData.id)" class="inline-flex items-center justify-center h-8 px-3 rounded-[var(--radius-field)] border border-base-300 bg-base-200 hover:bg-base-300 text-base-content text-xs font-medium cursor-pointer">
                                                ⏳ Programar
                                            </button>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        {{-- MODAL INDIVIDUAL: PROGRAMAR PUBLICACIÓN --}}
        <div x-show="scheduleModalOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-base-100/80 backdrop-blur-sm">
            <div class="w-full max-w-md rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-6 shadow-2xl space-y-4">
                <h3 class="font-display text-lg uppercase tracking-wider text-base-content">Programar Publicación</h3>
                <p class="text-xs text-base-content/70">Selecciona la fecha y hora futura para publicar esta noticia automáticamente.</p>

                <form :action="'/admin/editorial/' + scheduleTargetId + '/schedule'" method="POST" class="space-y-4">
                    @csrf
                    <div>
                        <label class="block text-xs uppercase tracking-wider text-base-content/70 mb-1">Fecha y Hora de Publicación</label>
                        <input type="datetime-local" name="scheduled_at" x-model="scheduleDate" required class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-3 text-xs text-base-content focus:border-primary focus:outline-none">
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="scheduleModalOpen = false">Cancelar</x-button>
                        <x-button type="submit" size="sm" color="info">Confirmar Programación</x-button>
                    </div>
                </form>
            </div>
        </div>

        {{-- MODAL INDIVIDUAL: RECHAZAR NOTICIA --}}
        <div x-show="rejectModalOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-base-100/80 backdrop-blur-sm">
            <div class="w-full max-w-md rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-6 shadow-2xl space-y-4">
                <h3 class="font-display text-lg uppercase tracking-wider text-base-content">Rechazar Noticia</h3>
                <p class="text-xs text-base-content/70">La noticia cambiará a estado rechazado sin eliminarse, garantizando trazabilidad.</p>

                <form :action="'/admin/editorial/' + rejectTargetId + '/reject'" method="POST" class="space-y-4">
                    @csrf
                    <div>
                        <label class="block text-xs uppercase tracking-wider text-base-content/70 mb-1">Motivo del Rechazo</label>
                        <input type="text" name="reason" x-model="rejectReason" placeholder="Ej. Fuera de línea editorial, spam, información obsoleta..." required class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-3 text-xs text-base-content focus:border-primary focus:outline-none">
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="rejectModalOpen = false">Cancelar</x-button>
                        <x-button type="submit" size="sm" color="error">Confirmar Rechazo</x-button>
                    </div>
                </form>
            </div>
        </div>

        {{-- MODAL MASIVO: PROGRAMAR PUBLICACIÓN SELECCIONADAS --}}
        <div x-show="bulkScheduleOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-base-100/80 backdrop-blur-sm">
            <div class="w-full max-w-md rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-6 shadow-2xl space-y-4">
                <h3 class="font-display text-lg uppercase tracking-wider text-base-content">Programar Selección Masiva</h3>
                <p class="text-xs text-base-content/70">Se programarán <strong class="text-base-content" x-text="selectedPosts.length"></strong> noticias para la fecha especificada.</p>

                <form action="{{ route('admin.editorial.bulk-action') }}" method="POST" class="space-y-4">
                    @csrf
                    <input type="hidden" name="action" value="schedule">
                    <template x-for="id in selectedPosts" :key="id">
                        <input type="hidden" name="post_ids[]" :value="id">
                    </template>

                    <div>
                        <label class="block text-xs uppercase tracking-wider text-base-content/70 mb-1">Fecha y Hora Programada</label>
                        <input type="datetime-local" name="scheduled_at" x-model="bulkScheduleDate" required class="w-full h-9 rounded-[var(--radius-field)] border border-base-300 bg-base-200 px-3 text-xs text-base-content focus:border-primary focus:outline-none">
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="bulkScheduleOpen = false">Cancelar</x-button>
                        <x-button type="submit" size="sm" color="info">Programar Todas</x-button>
                    </div>
                </form>
            </div>
        </div>

        {{-- MODAL MASIVO: CONFIRMAR PUBLICACIÓN SELECCIONADAS --}}
        <div
            x-show="bulkApproveConfirmOpen"
            x-cloak
            class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-base-100/80 backdrop-blur-sm"
            @keydown.escape.window="bulkApproveConfirmOpen = false"
        >
            <div
                class="w-full max-w-lg rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-6 shadow-2xl space-y-4"
                @click.away="bulkApproveConfirmOpen = false"
            >
                <div class="flex items-center justify-between border-b border-base-300 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="text-success text-lg">🛡️</span>
                        <h3 class="font-display text-lg uppercase tracking-wider text-base-content">Confirmar Publicación</h3>
                    </div>
                    <button type="button" @click="bulkApproveConfirmOpen = false" class="text-base-content/70 hover:text-base-content text-sm cursor-pointer">✕</button>
                </div>

                <div class="space-y-3 text-xs text-base-content/85 leading-relaxed">
                    <p>
                        ¿Deseas procesar la publicación de las <strong class="text-base-content" x-text="selectedPosts.length"></strong> noticias seleccionadas?
                    </p>
                    <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-3 space-y-2 text-base-content/75">
                        <div class="text-[11px] font-semibold text-base-content uppercase tracking-wider flex items-center gap-1.5">
                            <span>⚙️ Protocolo de Protección Editorial</span>
                        </div>
                        <ul class="space-y-1 text-[11px] list-disc list-inside">
                            <li>Cada noticia se valida individualmente de forma aislada.</li>
                            <li>Noticias sin portada utilizable o con fuentes pendientes <strong class="text-warning">no se publicarán</strong> y quedarán a resguardo en borrador.</li>
                            <li>Al finalizar recibirás un informe compacto con las noticias aprobadas y las retenidas.</li>
                        </ul>
                    </div>
                </div>

                <form action="{{ route('admin.editorial.bulk-action') }}" method="POST" @submit="isSubmitting = true">
                    @csrf
                    <input type="hidden" name="action" value="approve">
                    <template x-for="id in selectedPosts" :key="id">
                        <input type="hidden" name="post_ids[]" :value="id">
                    </template>

                    <div class="flex items-center justify-end gap-2 pt-3 border-t border-base-300">
                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="bulkApproveConfirmOpen = false">Cancelar</x-button>
                        <x-button type="submit" size="sm" color="success" x-bind:disabled="isSubmitting">
                            <span x-show="!isSubmitting">Publicar Seleccionadas</span>
                            <span x-show="isSubmitting">Publicando…</span>
                        </x-button>
                    </div>
                </form>
            </div>
        </div>

        {{-- MODAL MASIVO: CONFIRMAR RECHAZO SELECCIONADAS --}}
        <div
            x-show="bulkRejectConfirmOpen"
            x-cloak
            class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-base-100/80 backdrop-blur-sm"
            @keydown.escape.window="bulkRejectConfirmOpen = false"
        >
            <div
                class="w-full max-w-lg rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-6 shadow-2xl space-y-4"
                @click.away="bulkRejectConfirmOpen = false"
            >
                <div class="flex items-center justify-between border-b border-base-300 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="text-error text-lg">⚠️</span>
                        <h3 class="font-display text-lg uppercase tracking-wider text-base-content">Rechazar Selección Masiva</h3>
                    </div>
                    <button type="button" @click="bulkRejectConfirmOpen = false" class="text-base-content/70 hover:text-base-content text-sm cursor-pointer">✕</button>
                </div>

                <div class="space-y-3 text-xs text-base-content/85 leading-relaxed">
                    <p>
                        ¿Deseas rechazar las <strong class="text-base-content" x-text="selectedPosts.length"></strong> noticias seleccionadas?
                    </p>
                    <p class="text-[11px] text-base-content/70">
                        Las noticias seleccionadas cambiarán a estado rechazado conservando su trazabilidad e historial sin eliminarse de la base de datos.
                    </p>
                </div>

                <form action="{{ route('admin.editorial.bulk-action') }}" method="POST" @submit="isSubmitting = true">
                    @csrf
                    <input type="hidden" name="action" value="reject">
                    <template x-for="id in selectedPosts" :key="id">
                        <input type="hidden" name="post_ids[]" :value="id">
                    </template>

                    <div class="flex items-center justify-end gap-2 pt-3 border-t border-base-300">
                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="bulkRejectConfirmOpen = false">Cancelar</x-button>
                        <x-button type="submit" size="sm" color="error" x-bind:disabled="isSubmitting">
                            <span x-show="!isSubmitting">Confirmar Rechazo</span>
                            <span x-show="isSubmitting">Rechazando…</span>
                        </x-button>
                    </div>
                </form>
            </div>
        </div>

        {{-- MODAL MASIVO: ENVIAR SELECCIONADOS A LA PAPELERA --}}
        <div
            x-show="bulkTrashConfirmOpen"
            x-cloak
            class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-base-100/80 backdrop-blur-sm"
            @keydown.escape.window="bulkTrashConfirmOpen = false"
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="editorial-bulk-trash-title"
                class="w-full max-w-lg rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-6 shadow-2xl space-y-4"
                @click.away="bulkTrashConfirmOpen = false"
            >
                <div class="flex items-center justify-between border-b border-base-300 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="text-error text-lg">🗑️</span>
                        <h3 id="editorial-bulk-trash-title" class="font-display text-lg uppercase tracking-wider text-base-content">
                            Enviar seleccionados a la papelera
                        </h3>
                    </div>
                    <button type="button" @click="bulkTrashConfirmOpen = false" class="text-base-content/70 hover:text-base-content text-sm cursor-pointer">✕</button>
                </div>

                <div class="space-y-3 text-xs text-base-content/85 leading-relaxed">
                    <p>
                        ¿Confirmas mover <strong class="text-base-content" x-text="selectedPosts.length"></strong>
                        <span x-text="selectedPosts.length === 1 ? 'registro seleccionado' : 'registros seleccionados'"></span>
                        de esta página a la papelera?
                    </p>
                    <ul class="rounded-[var(--radius-field)] border border-base-300 bg-base-200 p-3 space-y-1 text-[11px] text-base-content/75 list-disc list-inside">
                        <li>Solo se procesarán los registros marcados visibles en la página actual.</li>
                        <li>Si alguno estaba publicado, se retirará de la web y quedará guardado como borrador.</li>
                        <li>Podrás restaurarlos en cualquier momento desde la Papelera de Noticias y Efemérides.</li>
                        <li>Esta acción no aprueba, no publica ni envía avisos.</li>
                    </ul>
                </div>

                <form action="{{ route('admin.content-trash.posts.bulk-move') }}" method="POST" @submit="isSubmitting = true">
                    @csrf
                    <input type="hidden" name="scope" value="editorial">
                    <template x-for="id in selectedPosts" :key="'trash-' + id">
                        <input type="hidden" name="ids[]" :value="id">
                    </template>

                    <div class="flex items-center justify-end gap-2 pt-3 border-t border-base-300">
                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="bulkTrashConfirmOpen = false">Cancelar</x-button>
                        <x-button type="submit" size="sm" color="error" x-bind:disabled="isSubmitting || selectedPosts.length === 0">
                            <span x-show="!isSubmitting">Enviar <span x-text="selectedPosts.length"></span> a la papelera</span>
                            <span x-show="isSubmitting">Moviendo a la papelera…</span>
                        </x-button>
                    </div>
                </form>
            </div>
        </div>

        {{-- MODAL INDIVIDUAL: CONFIRMAR PUBLICACIÓN DIRECTA --}}
        <div
            x-show="singleApproveOpen"
            x-cloak
            class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-base-100/80 backdrop-blur-sm"
            @keydown.escape.window="singleApproveOpen = false"
        >
            <div
                class="w-full max-w-md rounded-[var(--radius-box)] border border-base-300 bg-base-100 p-6 shadow-2xl space-y-4"
                @click.away="singleApproveOpen = false"
            >
                <div class="flex items-center justify-between border-b border-base-300 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="text-success text-lg">🛡️</span>
                        <h3 class="font-display text-lg uppercase tracking-wider text-base-content">Publicar Noticia</h3>
                    </div>
                    <button type="button" @click="singleApproveOpen = false" class="text-base-content/70 hover:text-base-content text-sm cursor-pointer">✕</button>
                </div>

                <div class="space-y-3 text-xs text-base-content/85 leading-relaxed">
                    <p>
                        ¿Aprobar y publicar de inmediato la noticia: <strong class="text-base-content" x-text="singleApproveTitle"></strong>?
                    </p>
                    <p class="text-[11px] text-base-content/70">
                        Se verificará la existencia y validez de su imagen de portada, ausencia de embargos activos y estado de sus fuentes de información.
                    </p>
                </div>

                <form :action="'/admin/editorial/' + singleApproveId + '/approve'" method="POST" @submit="isSubmitting = true">
                    @csrf
                    <div class="flex items-center justify-end gap-2 pt-3 border-t border-base-300">
                        <x-button type="button" size="sm" appearance="base-200" color="neutral" x-on:click="singleApproveOpen = false">Cancelar</x-button>
                        <x-button type="submit" size="sm" color="success" x-bind:disabled="isSubmitting">
                            <span x-show="!isSubmitting">Publicar Ahora</span>
                            <span x-show="isSubmitting">Publicando…</span>
                        </x-button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.admin>
