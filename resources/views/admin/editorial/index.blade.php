@php
    $theme = $themeSettings ?? \App\Models\ThemeSetting::current();
    $admin = $themeAppearance['admin_texts'] ?? [];
@endphp
<x-layouts.admin :title="'Bandeja Editorial - ' . $theme->site_name">
    @include('admin.press-submissions.entry-link')
    <div 
        x-data="{
            selectedPosts: [],
            selectAllPage: false,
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
            singleApproveOpen: false,
            singleApproveId: null,
            singleApproveTitle: '',
            isSubmitting: false,

            openSingleApprove(postId, postTitle) {
                this.singleApproveId = postId;
                this.singleApproveTitle = postTitle;
                this.singleApproveOpen = true;
            },

            toggleAll(event) {
                const checked = event.target.checked;
                const checkboxes = document.querySelectorAll('.post-select-checkbox');
                this.selectedPosts = [];
                checkboxes.forEach(cb => {
                    cb.checked = checked;
                    if (checked) {
                        this.selectedPosts.push(parseInt(cb.value));
                    }
                });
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
                .catch(err => {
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
        class="space-y-6"
    >
        {{-- Alertas de Sesión --}}
        @if (session('success') && !session('bulk_results'))
            <div class="flex items-center justify-between rounded-xl border border-emerald-500/20 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-300">
                <div class="flex items-center gap-2">
                    <svg class="w-4 h-4 text-emerald-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    <span>{{ session('success') }}</span>
                </div>
                <button type="button" @click="$el.parentElement.remove()" class="text-emerald-400 hover:text-emerald-200 text-xs">✕</button>
            </div>
        @endif

        @if (session('error'))
            <div class="flex items-center justify-between rounded-xl border border-rose-500/20 bg-rose-500/10 px-4 py-3 text-sm text-rose-300">
                <div class="flex items-center gap-2">
                    <svg class="w-4 h-4 text-rose-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                    <span>{{ session('error') }}</span>
                </div>
                <button type="button" @click="$el.parentElement.remove()" class="text-rose-400 hover:text-rose-200 text-xs">✕</button>
            </div>
        @endif

        {{-- Reporte de Resultados de Acción Masiva --}}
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

                // Clasificación de motivos para insignias compactas
                $categorizeReason = function (string $reason): array {
                    $lower = mb_strtolower($reason);
                    if (str_contains($lower, 'portada') || str_contains($lower, 'cover') || str_contains($lower, 'imagen')) {
                        return [
                            'tag' => 'Sin portada utilizable',
                            'class' => 'border-rose-500/30 bg-rose-500/10 text-rose-300',
                            'icon' => '🖼️'
                        ];
                    }
                    if (str_contains($lower, 'fuente') || str_contains($lower, 'no verificada')) {
                        return [
                            'tag' => 'Fuentes pendientes',
                            'class' => 'border-amber-500/30 bg-amber-500/10 text-amber-300',
                            'icon' => '🔗'
                        ];
                    }
                    if (str_contains($lower, 'embargo')) {
                        return [
                            'tag' => 'Bajo embargo',
                            'class' => 'border-amber-500/30 bg-amber-500/10 text-amber-300',
                            'icon' => '⏳'
                        ];
                    }
                    if (str_contains($lower, 'incidencia')) {
                        return [
                            'tag' => 'Incidencia activa',
                            'class' => 'border-rose-500/30 bg-rose-500/10 text-rose-300',
                            'icon' => '🚨'
                        ];
                    }
                    if (str_contains($lower, 'ya se encuentra publicada')) {
                        return [
                            'tag' => 'Ya publicada',
                            'class' => 'border-blue-500/30 bg-blue-500/10 text-blue-300',
                            'icon' => 'ℹ️'
                        ];
                    }
                    return [
                        'tag' => 'Seguridad editorial',
                        'class' => 'border-zinc-500/30 bg-zinc-500/10 text-gray-300',
                        'icon' => '🛡️'
                    ];
                };

                // Truncado y formateo de URLs largas para evitar saturación visual y desbordes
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
                class="rounded-xl border border-white/10 bg-[#101012] p-4 sm:p-5 shadow-2xl space-y-4"
            >
                {{-- Encabezado del Reporte --}}
                <div class="flex items-center justify-between border-b border-white/10 pb-3">
                    <div class="flex items-center gap-2.5">
                        <span class="w-2.5 h-2.5 rounded-full {{ $blockedCount > 0 ? 'bg-amber-400 animate-pulse' : 'bg-emerald-400' }}"></span>
                        <h2 class="font-display uppercase tracking-wider text-sm font-semibold text-white">
                            Resultado de la Acción Masiva
                        </h2>
                    </div>
                    <button 
                        type="button" 
                        @click="$el.closest('.rounded-xl').remove()" 
                        class="text-gray-400 hover:text-white text-xs px-2 py-1 rounded hover:bg-white/5 transition-colors"
                        title="Cerrar reporte"
                    >
                        ✕ Cerrar
                    </button>
                </div>

                {{-- Resumen Claro de Métricas --}}
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                    {{-- Aprobadas / Publicadas --}}
                    <div class="p-3 rounded-lg border {{ $approvedCount > 0 ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-white/5 bg-white/[0.02] text-gray-400' }}">
                        <div class="text-[10px] uppercase font-bold tracking-wider opacity-75">Aprobadas / Publicadas</div>
                        <div class="font-display text-xl sm:text-2xl font-bold mt-1 {{ $approvedCount > 0 ? 'text-emerald-400' : 'text-gray-500' }}">
                            {{ $approvedCount }}
                        </div>
                        <div class="text-[10px] mt-0.5 opacity-80">
                            {{ $approvedCount === 1 ? 'Noticia publicada' : 'Noticias publicadas' }}
                        </div>
                    </div>

                    {{-- Retenidas / Bloqueadas --}}
                    <div class="p-3 rounded-lg border {{ $blockedCount > 0 ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-white/5 bg-white/[0.02] text-gray-400' }}">
                        <div class="text-[10px] uppercase font-bold tracking-wider opacity-75">Retenidas en Borrador</div>
                        <div class="font-display text-xl sm:text-2xl font-bold mt-1 {{ $blockedCount > 0 ? 'text-rose-400' : 'text-gray-500' }}">
                            {{ $blockedCount }}
                        </div>
                        <div class="text-[10px] mt-0.5 opacity-80">
                            {{ $blockedCount === 1 ? 'Noticia a resguardo' : 'Noticias a resguardo' }}
                        </div>
                    </div>

                    {{-- Programadas (si las hay) --}}
                    @if ($scheduledCount > 0)
                        <div class="p-3 rounded-lg border border-blue-500/30 bg-blue-500/10 text-blue-300">
                            <div class="text-[10px] uppercase font-bold tracking-wider opacity-75">Programadas</div>
                            <div class="font-display text-xl sm:text-2xl font-bold mt-1 text-blue-400">
                                {{ $scheduledCount }}
                            </div>
                            <div class="text-[10px] mt-0.5 opacity-80">Con fecha futura asignada</div>
                        </div>
                    @endif

                    {{-- Rechazadas (si las hay) --}}
                    @if ($rejectedCount > 0)
                        <div class="p-3 rounded-lg border border-zinc-500/30 bg-zinc-500/10 text-zinc-300">
                            <div class="text-[10px] uppercase font-bold tracking-wider opacity-75">Rechazadas</div>
                            <div class="font-display text-xl sm:text-2xl font-bold mt-1 text-zinc-200">
                                {{ $rejectedCount }}
                            </div>
                            <div class="text-[10px] mt-0.5 opacity-80">Conservadas con trazabilidad</div>
                        </div>
                    @endif
                </div>

                {{-- Resumen de Estado Informativo --}}
                <div class="text-xs text-gray-300 bg-white/[0.02] border border-white/5 rounded-lg px-3.5 py-2.5 flex items-center justify-between flex-wrap gap-2">
                    <div class="flex items-center gap-2">
                        @if ($blockedCount === 0)
                            <span class="text-emerald-400">✅</span>
                            <span>Todas las noticias seleccionadas superaron los controles de seguridad y han sido publicadas con éxito.</span>
                        @elseif ($approvedCount === 0)
                            <span class="text-amber-400">⚠️</span>
                            <span>Ninguna de las noticias seleccionadas cumplía las condiciones para publicación directa. Han permanecido en borrador a resguardo.</span>
                        @else
                            <span class="text-blue-400">ℹ️</span>
                            <span>Se publicaron <strong>{{ $approvedCount }}</strong> noticias. Otras <strong>{{ $blockedCount }}</strong> no cumplían requisitos y continúan a resguardo en borrador.</span>
                        @endif
                    </div>
                </div>

                {{-- Sección Desplegable: Detalle de Noticias Retenidas con Motivos Compactos --}}
                @if ($blockedCount > 0)
                    <div class="border border-white/10 rounded-xl bg-black/30 overflow-hidden">
                        {{-- Botón Cabecera del Desplegable --}}
                        <button 
                            type="button" 
                            @click="showBlockedDetails = !showBlockedDetails"
                            class="w-full flex items-center justify-between p-3 sm:px-4 text-left hover:bg-white/[0.02] transition-colors cursor-pointer"
                        >
                            <div class="flex items-center gap-2">
                                <span class="text-xs font-bold uppercase tracking-wider text-rose-300 flex items-center gap-1.5">
                                    <span>⚠️</span>
                                    <span>Detalle de las {{ $blockedCount }} {{ $blockedCount === 1 ? 'noticia retenida' : 'noticias retenidas' }}</span>
                                </span>
                                <span class="text-[11px] text-gray-400 hidden sm:inline">• Haz clic para <span x-text="showBlockedDetails ? 'plegar' : 'desplegar'"></span> motivos</span>
                            </div>
                            <div class="flex items-center gap-1.5 text-xs text-gray-400">
                                <span x-text="showBlockedDetails ? 'Ocultar' : 'Ver motivos'"></span>
                                <svg 
                                    class="w-4 h-4 transform transition-transform duration-200" 
                                    :class="showBlockedDetails ? 'rotate-180' : ''" 
                                    fill="none" 
                                    viewBox="0 0 24 24" 
                                    stroke="currentColor"
                                >
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                                </svg>
                            </div>
                        </button>

                        {{-- Contenido Desplegable: Lista Compacta --}}
                        <div 
                            x-show="showBlockedDetails" 
                            x-cloak
                            x-transition:enter="transition ease-out duration-150"
                            x-transition:enter-start="opacity-0 -translate-y-1"
                            x-transition:enter-end="opacity-100 translate-y-0"
                            class="border-t border-white/10 p-3 sm:p-4 space-y-2 text-xs"
                        >
                            <div class="text-[11px] text-gray-400 pb-1">
                                Las siguientes noticias se mantuvieron intactas como <strong>borrador</strong> para permitir su corrección editorial:
                            </div>

                            <div class="divide-y divide-white/5 border border-white/5 rounded-lg overflow-hidden bg-[#101012]">
                                @foreach ($blockedItems as $item)
                                    @php
                                        $cat = $categorizeReason($item['reason']);
                                        $cleanReason = $formatReasonWithoutLongUrls($item['reason']);
                                    @endphp
                                    <div class="p-3 flex flex-col sm:flex-row sm:items-start justify-between gap-2.5 hover:bg-white/[0.01] transition-colors">
                                        <div class="space-y-1 min-w-0 flex-1">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-mono text-[11px] font-semibold text-gray-300 bg-white/5 border border-white/10 px-1.5 py-0.5 rounded">
                                                    #{{ $item['id'] }}
                                                </span>
                                                <span class="font-medium text-white truncate max-w-md" title="{{ $item['title'] }}">
                                                    {{ $item['title'] }}
                                                </span>
                                                <span class="inline-flex items-center gap-1 text-[10px] font-bold px-2 py-0.5 rounded-full border {{ $cat['class'] }}">
                                                    <span>{{ $cat['icon'] }}</span>
                                                    <span>{{ $cat['tag'] }}</span>
                                                </span>
                                            </div>
                                            <div class="text-[11px] text-gray-400 leading-relaxed pl-0.5">
                                                {{ $cleanReason }}
                                            </div>
                                        </div>
                                        
                                        @if (is_numeric($item['id']))
                                            <div class="shrink-0 pt-0.5">
                                                <a 
                                                    href="{{ route('admin.posts.edit', $item['id']) }}" 
                                                    class="inline-flex items-center gap-1 px-2.5 py-1 rounded border border-white/10 bg-white/5 hover:bg-white/10 text-gray-200 text-[11px] font-medium transition-colors"
                                                    title="Abrir editor para corregir portada o fuentes"
                                                >
                                                    <span>✏️ Resolver</span>
                                                </a>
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

        {{-- Cabecera con Pestañas de Navegación --}}
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="font-display text-2xl sm:text-3xl uppercase tracking-wider text-[#dcdcdc] flex items-center gap-3">
                    <span>Bandeja Editorial</span>
                    <span class="text-xs px-2.5 py-0.5 rounded-full border border-[#c32720]/40 bg-[#c32720]/15 text-white font-sans uppercase tracking-widest font-bold">Modo A Controlado</span>
                </h1>
                <p class="mt-1 text-sm text-gray-400">Revisión, auditoría y aprobación de notas de prensa recibidas por correo para Seven Rock Radio.</p>
            </div>

            {{-- Sub-navegación entre Bandeja, Fuentes e Incidencias --}}
            <div class="flex flex-wrap gap-2 text-xs font-medium">
                <a href="{{ route('admin.editorial.index', ['tab' => 'review']) }}" class="px-3 py-1.5 rounded-lg bg-[#c32720] text-white font-semibold shadow-sm">
                    📥 Bandeja ({{ $counts['review'] }} por revisar)
                </a>
                <a href="{{ route('admin.editorial.sources.index') }}" class="px-3 py-1.5 rounded-lg border border-white/10 bg-white/5 text-gray-300 hover:text-white hover:bg-white/10 transition-colors">
                    🏢 Fuentes y Agencias
                </a>
                <a href="{{ route('admin.editorial.incidents.index') }}" class="px-3 py-1.5 rounded-lg border border-white/10 bg-white/5 text-gray-300 hover:text-white hover:bg-white/10 transition-colors flex items-center gap-1.5">
                    <span>⚠️ Incidencias</span>
                    @if ($counts['with_incidents'] > 0)
                        <span class="px-1.5 py-0.2 bg-[#c32720] text-white rounded-full text-[10px] font-bold">{{ $counts['with_incidents'] }}</span>
                    @endif
                </a>
                <a href="{{ route('admin.posts.create') }}" class="inline-flex items-center justify-center gap-1.5 h-8 px-3 rounded-lg border border-white/10 bg-white/5 hover:bg-white/10 text-white font-medium ml-auto sm:ml-2">
                    + Redactar Manual
                </a>
                <form action="{{ route('admin.editorial.telegram-alerts-toggle') }}" method="POST" class="inline">
                    @csrf
                    <button
                        type="submit"
                        class="inline-flex items-center justify-center gap-1.5 h-8 px-3 rounded-lg border text-xs font-medium transition-colors cursor-pointer {{ !empty($editorialTelegramAlertsEnabled) ? 'border-emerald-500/40 bg-emerald-500/15 text-emerald-200 hover:bg-emerald-500/25' : 'border-white/10 bg-white/5 text-gray-300 hover:bg-white/10' }}"
                        title="Activa o desactiva resúmenes editoriales deduplicados en @SevenRock_Bot (sin alterar avisos de programas recibidos)"
                    >
                        <span>🤖</span>
                        <span>Resumen @SevenRock_Bot: {{ !empty($editorialTelegramAlertsEnabled) ? 'Activo' : 'Inactivo' }}</span>
                    </button>
                </form>
            </div>
        </div>

        <a href="{{ route('admin.content-trash.index', ['kind'=>'posts', 'type'=>$currentType]) }}" class="text-primary underline">Papelera de Noticias y Efemérides</a>
        {{-- Pestañas Principales (Por revisar / Publicadas / Rechazadas) --}}
        <div class="rounded-xl border border-white/10 bg-[#101012] p-2 shadow-xl">
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2" role="tablist" aria-label="Estados de la Bandeja Editorial">
                <a
                    href="{{ route('admin.editorial.index', array_filter(['tab' => 'review', 'type' => $currentType !== 'all' ? $currentType : null])) }}"
                    role="tab"
                    aria-selected="{{ $currentTab === 'review' ? 'true' : 'false' }}"
                    class="flex items-center justify-between rounded-lg px-4 py-3 text-xs font-semibold transition-all border {{ $currentTab === 'review' ? 'border-[#c32720] bg-[#c32720]/15 text-white shadow-md shadow-red-950/30' : 'border-white/5 bg-white/[0.02] text-gray-300 hover:bg-white/5 hover:text-white' }}"
                >
                    <div class="flex items-center gap-2">
                        <span class="text-base" aria-hidden="true">🗂️</span>
                        <div class="text-left">
                            <div class="uppercase tracking-wider">Por revisar</div>
                            <div class="text-[10px] font-normal text-gray-400">Borradores y pendientes de decisión</div>
                        </div>
                    </div>
                    <span class="px-2.5 py-1 rounded-full font-display text-sm {{ $currentTab === 'review' ? 'bg-[#c32720] text-white' : 'bg-white/10 text-amber-300' }}">
                        {{ $counts['review'] }}
                    </span>
                </a>

                <a
                    href="{{ route('admin.editorial.index', array_filter(['tab' => 'published', 'type' => $currentType !== 'all' ? $currentType : null])) }}"
                    role="tab"
                    aria-selected="{{ $currentTab === 'published' ? 'true' : 'false' }}"
                    class="flex items-center justify-between rounded-lg px-4 py-3 text-xs font-semibold transition-all border {{ $currentTab === 'published' ? 'border-emerald-500/60 bg-emerald-500/15 text-white shadow-md' : 'border-white/5 bg-white/[0.02] text-gray-300 hover:bg-white/5 hover:text-white' }}"
                >
                    <div class="flex items-center gap-2">
                        <span class="text-base" aria-hidden="true">✅</span>
                        <div class="text-left">
                            <div class="uppercase tracking-wider">Publicadas</div>
                            <div class="text-[10px] font-normal text-gray-400">Piezas ya publicadas en la web</div>
                        </div>
                    </div>
                    <span class="px-2.5 py-1 rounded-full font-display text-sm {{ $currentTab === 'published' ? 'bg-emerald-600 text-white' : 'bg-white/10 text-emerald-300' }}">
                        {{ $counts['published'] }}
                    </span>
                </a>

                <a
                    href="{{ route('admin.editorial.index', array_filter(['tab' => 'rejected', 'type' => $currentType !== 'all' ? $currentType : null])) }}"
                    role="tab"
                    aria-selected="{{ $currentTab === 'rejected' ? 'true' : 'false' }}"
                    class="flex items-center justify-between rounded-lg px-4 py-3 text-xs font-semibold transition-all border {{ $currentTab === 'rejected' ? 'border-rose-500/60 bg-rose-500/15 text-white shadow-md' : 'border-white/5 bg-white/[0.02] text-gray-300 hover:bg-white/5 hover:text-white' }}"
                >
                    <div class="flex items-center gap-2">
                        <span class="text-base" aria-hidden="true">🚫</span>
                        <div class="text-left">
                            <div class="uppercase tracking-wider">Rechazadas</div>
                            <div class="text-[10px] font-normal text-gray-400">Descartadas con historial y motivo</div>
                        </div>
                    </div>
                    <span class="px-2.5 py-1 rounded-full font-display text-sm {{ $currentTab === 'rejected' ? 'bg-rose-700 text-white' : 'bg-white/10 text-rose-300' }}">
                        {{ $counts['rejected'] }}
                    </span>
                </a>
            </div>

            {{-- Filtro de Tipo Editorial (disponible en las 3 pestañas) + Accesos rápidos de «Por revisar» --}}
            <div class="mt-2 pt-2.5 px-2 pb-1 border-t border-white/10 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-2.5">
                <div class="flex flex-wrap items-center gap-1.5 text-xs">
                    <span class="text-[10px] uppercase tracking-wider text-gray-400 font-semibold mr-1">Tipo:</span>
                    @php
                        $typeFilters = [
                            'all' => ['label' => 'Todas', 'count' => $typeCounts['all'], 'active' => 'bg-white/15 border-white/30 text-white', 'idle' => 'border-white/10 bg-white/[0.03] text-gray-300 hover:bg-white/10'],
                            'noticia' => ['label' => '📰 Noticias', 'count' => $typeCounts['noticia'], 'active' => 'bg-sky-500/20 border-sky-400/60 text-sky-100', 'idle' => 'border-sky-500/20 bg-sky-500/5 text-sky-300 hover:bg-sky-500/15'],
                            'efemeride' => ['label' => '📅 Efemérides', 'count' => $typeCounts['efemeride'], 'active' => 'bg-amber-500/20 border-amber-400/60 text-amber-100', 'idle' => 'border-amber-500/20 bg-amber-500/5 text-amber-300 hover:bg-amber-500/15'],
                            'unclassified' => ['label' => '❓ Sin clasificar', 'count' => $typeCounts['unclassified'], 'active' => 'bg-zinc-600/40 border-zinc-400/60 text-white', 'idle' => 'border-zinc-500/25 bg-zinc-500/5 text-zinc-300 hover:bg-zinc-500/15'],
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
                            class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border font-medium transition-colors {{ $currentType === $typeKey ? $tf['active'] : $tf['idle'] }}"
                        >
                            <span>{{ $tf['label'] }}</span>
                            <span class="px-1.5 py-0.2 rounded-full text-[10px] bg-black/40 font-mono">{{ $tf['count'] }}</span>
                        </a>
                    @endforeach
                </div>

                @if ($currentTab === 'review')
                    <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                        <span class="text-[10px] uppercase tracking-wider text-gray-500 font-semibold mr-1">Accesos rápidos:</span>
                        <a href="{{ route('admin.editorial.index', ['tab' => 'review', 'status' => 'draft', 'type' => $currentType]) }}" class="px-2 py-1 rounded-md border {{ $currentStatus === 'draft' ? 'border-amber-400 bg-amber-500/15 text-amber-200' : 'border-white/10 bg-white/[0.03] text-gray-300 hover:bg-white/10' }}">
                            Borradores ({{ $counts['drafts'] }})
                        </a>
                        <a href="{{ route('admin.editorial.index', ['tab' => 'review', 'status' => 'scheduled', 'type' => $currentType]) }}" class="px-2 py-1 rounded-md border {{ $currentStatus === 'scheduled' ? 'border-blue-400 bg-blue-500/15 text-blue-200' : 'border-white/10 bg-white/[0.03] text-blue-300 hover:bg-white/10' }}">
                            ⏳ Programadas ({{ $counts['scheduled'] }})
                        </a>
                        <a href="{{ route('admin.editorial.index', ['tab' => 'review', 'security' => 'active_embargo', 'type' => $currentType]) }}" class="px-2 py-1 rounded-md border {{ $currentSecurity === 'active_embargo' ? 'border-amber-500 bg-amber-500/20 text-amber-200' : 'border-amber-500/20 bg-amber-500/5 text-amber-300 hover:bg-amber-500/15' }}">
                            🔒 Embargos ({{ $counts['embargo_active'] }})
                        </a>
                        <a href="{{ route('admin.editorial.index', ['tab' => 'review', 'status' => 'with_incidents', 'type' => $currentType]) }}" class="px-2 py-1 rounded-md border {{ $currentStatus === 'with_incidents' ? 'border-rose-500 bg-rose-500/20 text-rose-200' : 'border-rose-500/20 bg-rose-500/5 text-rose-300 hover:bg-rose-500/15' }}">
                            🚨 Incidencias ({{ $counts['with_incidents'] }})
                        </a>
                    </div>
                @endif
            </div>
        </div>

        {{-- Barra de Filtros y Búsqueda --}}
        <form method="GET" action="{{ route('admin.editorial.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 rounded-xl border border-white/10 bg-[#101012] p-4 sm:p-5 shadow-xl text-xs">
            <input type="hidden" name="tab" value="{{ $currentTab }}">
            <input type="hidden" name="type" value="{{ $currentType }}">

            {{-- Búsqueda --}}
            <div class="lg:col-span-2">
                <label class="block text-[10px] uppercase tracking-wider text-gray-400 font-medium mb-1">Buscar en esta pestaña (titular, asunto o remitente)</label>
                <div class="relative">
                    <input 
                        type="text" 
                        name="search" 
                        value="{{ $currentSearch }}" 
                        placeholder="Ej. Judas Priest, Sony Music, efeméride..."
                        class="w-full rounded-lg border border-white/10 bg-black/40 px-3 py-2 text-xs text-gray-100 placeholder-gray-500 focus:border-[#c32720] focus:outline-none pr-8"
                    >
                    @if ($currentSearch)
                        <a href="{{ route('admin.editorial.index', ['tab' => $currentTab, 'type' => $currentType]) }}" class="absolute right-2 top-2 text-gray-400 hover:text-white">&times;</a>
                    @endif
                </div>
            </div>

            {{-- Filtro Sub-estado (respetando la pestaña activa) --}}
            <div>
                <label class="block text-[10px] uppercase tracking-wider text-gray-400 font-medium mb-1">Sub-estado</label>
                <select name="status" class="w-full rounded-lg border border-white/10 bg-black/40 px-3 py-2 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none" onchange="this.form.submit()">
                    <option value="all" {{ $currentStatus === 'all' ? 'selected' : '' }}>Todos en esta pestaña</option>
                    @if ($currentTab === 'review')
                        <option value="draft" {{ $currentStatus === 'draft' ? 'selected' : '' }}>Borradores</option>
                        <option value="scheduled" {{ $currentStatus === 'scheduled' ? 'selected' : '' }}>Programadas</option>
                        <option value="held" {{ $currentStatus === 'held' ? 'selected' : '' }}>Retenidas / Requieren revisión</option>
                    @endif
                    <option value="with_incidents" {{ $currentStatus === 'with_incidents' ? 'selected' : '' }}>Con Incidencia Pendiente</option>
                </select>
            </div>

            {{-- Filtro Seguridad / Embargo --}}
            <div>
                <label class="block text-[10px] uppercase tracking-wider text-gray-400 font-medium mb-1">Seguridad & Embargo</label>
                <select name="security" class="w-full rounded-lg border border-white/10 bg-black/40 px-3 py-2 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none" onchange="this.form.submit()">
                    <option value="all" {{ $currentSecurity === 'all' ? 'selected' : '' }}>Cualquier seguridad</option>
                    <option value="passed" {{ $currentSecurity === 'passed' ? 'selected' : '' }}>Verificado Seguro (Passed)</option>
                    <option value="active_embargo" {{ $currentSecurity === 'active_embargo' ? 'selected' : '' }}>Embargo Activo</option>
                    <option value="needs_review" {{ $currentSecurity === 'needs_review' ? 'selected' : '' }}>Requiere Revisión</option>
                    <option value="held_security" {{ $currentSecurity === 'held_security' ? 'selected' : '' }}>Retenido por Seguridad</option>
                </select>
            </div>

            {{-- Ordenación y Botón --}}
            <div class="flex items-end gap-2">
                <div class="flex-1">
                    <label class="block text-[10px] uppercase tracking-wider text-gray-400 font-medium mb-1">Ordenar por</label>
                    <select name="sort" class="w-full rounded-lg border border-white/10 bg-black/40 px-3 py-2 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none" onchange="this.form.submit()">
                        <option value="newest" {{ $currentSort === 'newest' ? 'selected' : '' }}>Más reciente</option>
                        <option value="oldest" {{ $currentSort === 'oldest' ? 'selected' : '' }}>Más antiguo</option>
                        <option value="embargo" {{ $currentSort === 'embargo' ? 'selected' : '' }}>Próximo Embargo</option>
                        <option value="urgent" {{ $currentSort === 'urgent' ? 'selected' : '' }}>Mayor Urgencia</option>
                    </select>
                </div>
                <button type="submit" class="inline-flex items-center justify-center h-8 px-3 rounded-lg border border-white/10 bg-white/5 hover:bg-white/10 text-gray-200 text-xs font-medium">Filtrar</button>
            </div>
        </form>

        {{-- Barra de Acciones Masivas --}}
        <div 
            x-show="selectedPosts.length > 0" 
            x-cloak
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 -translate-y-2"
            x-transition:enter-end="opacity-100 translate-y-0"
            class="sticky top-4 z-30 rounded-xl border border-[#c32720]/40 bg-[#101012] shadow-2xl p-4 flex flex-wrap items-center justify-between gap-3"
        >
            <div class="flex items-center gap-3">
                <span class="px-2.5 py-1 bg-[#c32720] text-white text-xs font-bold rounded-md">
                    <span x-text="selectedPosts.length"></span> SELECCIONADOS
                </span>
                <span class="text-xs text-gray-400 hidden sm:inline">Acción coordinada elemento a elemento con validación de seguridad aislada</span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                {{-- Botón Aprobar Masivo --}}
                <button 
                    type="button" 
                    @click="bulkApproveConfirmOpen = true"
                    :disabled="isSubmitting || selectedPosts.length === 0"
                    class="h-8 px-3 bg-emerald-600/30 border border-emerald-500 text-emerald-300 hover:text-white rounded-lg text-xs font-medium transition-colors disabled:opacity-50 inline-flex items-center gap-1.5 cursor-pointer"
                >
                    <span>✅ Publicar Seleccionadas</span>
                </button>

                {{-- Botón Programar Masivo --}}
                <button 
                    type="button" 
                    @click="bulkScheduleOpen = true"
                    :disabled="isSubmitting || selectedPosts.length === 0"
                    class="h-8 px-3 bg-amber-600/20 border border-amber-500 text-amber-200 hover:text-white rounded-lg text-xs font-medium transition-colors cursor-pointer"
                >
                    ⏳ Programar Fecha
                </button>

                {{-- Botón Rechazar Masivo --}}
                <button 
                    type="button" 
                    @click="bulkRejectConfirmOpen = true"
                    :disabled="isSubmitting || selectedPosts.length === 0"
                    class="h-8 px-3 bg-rose-950/40 border border-rose-800 text-rose-300 hover:text-white rounded-lg text-xs font-medium transition-colors disabled:opacity-50 inline-flex items-center gap-1.5 cursor-pointer"
                >
                    <span>❌ Rechazar</span>
                </button>

                <button 
                    type="button" 
                    @click="selectedPosts = []; document.querySelectorAll('.post-select-checkbox').forEach(c => c.checked = false); selectAllPage = false;"
                    class="h-8 px-2.5 text-xs text-gray-400 hover:text-white cursor-pointer"
                >
                    Limpiar
                </button>
            </div>
        </div>

        {{-- Tabla Principal de Comunicados --}}
        <div class="rounded-xl border border-white/10 bg-[#101012] shadow-xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-white/10 bg-white/[0.02] text-xs font-medium uppercase tracking-wider text-gray-400">
                        <tr>
                            <th class="p-3.5 w-8 text-center">
                                <input 
                                    type="checkbox" 
                                    x-model="selectAllPage" 
                                    @change="toggleAll($event)"
                                    class="rounded border-white/20 bg-black/40 text-[#c32720] focus:ring-[#c32720] cursor-pointer"
                                    title="Seleccionar todos los elementos de esta página"
                                >
                            </th>
                            <th class="p-3.5 w-20">Portada</th>
                            <th class="p-3.5">Titular Propuesto & Resumen Editorial</th>
                            <th class="p-3.5 w-48">Agencia / Sello</th>
                            <th class="p-3.5 w-32">Multimedia</th>
                            <th class="p-3.5 w-36">Estado / Alertas</th>
                            <th class="p-3.5 w-36 text-right sm:pr-5">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/5 text-gray-300">
                        @forelse ($posts as $post)
                            @php
                                $meta = $post->sanitizedMeta;
                                $hasActiveEmbargo = $meta && $meta->is_embargo_active && $meta->embargo_until?->isFuture();
                                $pendingIncident = $post->incidents->first();
                                $classification = \App\Support\EditorialClassification::resolve($post);
                                $mediaInv = app(\App\Services\EmailMediaInventoryExtractor::class)->getEffectiveInventory($meta?->media_inventory, is_array($post->content) ? json_encode($post->content) : (string) $post->content);
                            @endphp
                            <tr class="hover:bg-white/[0.02] transition-colors">
                                {{-- Checkbox individual --}}
                                <td class="p-3.5 text-center align-middle">
                                    <input 
                                        type="checkbox" 
                                        value="{{ $post->id }}" 
                                        class="post-select-checkbox rounded border-white/20 bg-black/40 text-[#c32720] focus:ring-[#c32720] cursor-pointer"
                                        @change="
                                            if ($el.checked) {
                                                if (!selectedPosts.includes({{ $post->id }})) selectedPosts.push({{ $post->id }});
                                            } else {
                                                selectedPosts = selectedPosts.filter(i => i !== {{ $post->id }});
                                                selectAllPage = false;
                                            }
                                        "
                                    >
                                </td>

                                {{-- Portada --}}
                                <td class="p-3.5 align-top">
                                    @if ($post->featured_image_url)
                                        <img src="{{ $post->featured_image_url }}" alt="Portada" class="w-16 h-16 object-cover rounded-lg border border-white/10 bg-black">
                                    @else
                                        <div class="w-16 h-16 rounded-lg border border-white/10 bg-white/5 flex items-center justify-center text-gray-500 text-xs font-mono text-center px-1">
                                            Sin Portada
                                        </div>
                                    @endif
                                </td>

                                {{-- Titular, Tipo Editorial y Resumen --}}
                                <td class="p-3.5 align-top">
                                    <div class="flex flex-wrap items-center gap-1.5 mb-1">
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider border {{ $classification['badge_classes'] }}">
                                            <span aria-hidden="true">{{ $classification['icon'] }}</span>
                                            <span>{{ $classification['label'] }}</span>
                                        </span>

                                        @if ($classification['type'] === 'efemeride' && ! empty($classification['historical_year']))
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold border border-amber-500/30 bg-black/40 text-amber-200" title="Año histórico verificado del acontecimiento">
                                                Año {{ $classification['historical_year'] }}
                                            </span>
                                        @endif

                                        @if ($classification['has_conflict'])
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold border border-rose-500/40 bg-rose-500/15 text-rose-200" title="{{ $classification['conflict_reason'] }}">
                                                ⚠️ Conflicto de clasificación
                                            </span>
                                        @endif
                                    </div>

                                    <div class="flex items-center gap-2">
                                        <span class="text-sm font-semibold text-white hover:text-[#c32720] transition-colors cursor-pointer" @click="openQuickView({{ $post->id }})">
                                            {{ $post->title }}
                                        </span>
                                    </div>
                                    <p class="mt-1 text-gray-400 line-clamp-2 text-xs leading-relaxed">
                                        {{ $post->excerpt ?: Str::limit(strip_tags(is_array($post->content) ? json_encode($post->content) : $post->content), 140) }}
                                    </p>

                                    @if ($post->status === 'rejected' && $meta?->incident_reason)
                                        <div class="mt-2 rounded-lg border border-rose-500/25 bg-rose-950/30 px-2.5 py-1.5 text-[11px] text-rose-200">
                                            <strong class="text-rose-300">Motivo de rechazo:</strong> {{ $meta->incident_reason }}
                                        </div>
                                    @elseif ($currentTab === 'review')
                                        @php
                                            $imgRecStatus = $meta?->image_recovery_status;
                                            $imgNextRetry = $meta?->image_recovery_next_retry_at?->timezone('Europe/Madrid');
                                            $imgLastErr = $meta?->image_recovery_last_error;
                                            $imgAttempts = (int) ($meta?->image_recovery_attempts ?? 0);
                                        @endphp
                                        @if ($imgRecStatus === 'pending_retry')
                                            <div class="mt-2 rounded-lg border border-sky-500/30 bg-sky-950/30 px-2.5 py-1.5 text-[11px] text-sky-200 space-y-0.5">
                                                <div>
                                                    <strong class="text-sky-300">🔄 Recuperación técnica de imagen (intento {{ $imgAttempts }}/{{ \App\Services\EditorialImageService::MAX_RECOVERY_ATTEMPTS }}):</strong>
                                                    {{ $imgLastErr ?: 'Fallo temporal de descarga' }}
                                                </div>
                                                @if ($imgNextRetry)
                                                    <div class="text-[10px] text-sky-300/90">
                                                        Próximo reintento automático: <strong>{{ $imgNextRetry->format('d/m/Y H:i') }}</strong> (Europe/Madrid)
                                                    </div>
                                                @endif
                                            </div>
                                        @elseif ($imgRecStatus === 'recovered')
                                            <div class="mt-2 inline-flex items-center gap-1 rounded-md border border-emerald-500/30 bg-emerald-950/30 px-2 py-0.5 text-[10px] text-emerald-200">
                                                ✅ Imagen recuperada ({{ $imgAttempts > 0 ? "intento {$imgAttempts}" : 'verificada' }})
                                            </div>
                                        @elseif ($imgRecStatus === 'permanent_failure')
                                            <div class="mt-2 rounded-lg border border-rose-500/30 bg-rose-950/25 px-2.5 py-1.5 text-[11px] text-rose-200">
                                                <strong class="text-rose-300">⛔ Fallo permanente de imagen:</strong> {{ $imgLastErr ?: 'Requiere carga o sustitución manual autorizada.' }}
                                            </div>
                                        @elseif ($imgRecStatus === 'exhausted')
                                            <div class="mt-2 rounded-lg border border-rose-500/30 bg-rose-950/25 px-2.5 py-1.5 text-[11px] text-rose-200">
                                                <strong class="text-rose-300">⚠️ Reintentos de imagen agotados ({{ $imgAttempts }}):</strong> {{ $imgLastErr ?: 'Requiere intervención manual.' }}
                                            </div>
                                        @endif

                                        @if ($meta?->forced_as_draft)
                                            <div class="mt-1.5 inline-flex items-center gap-1 rounded-md border border-zinc-500/30 bg-zinc-900/60 px-2 py-0.5 text-[10px] text-zinc-300">
                                                📝 Importado como borrador forzado (--as-draft)
                                            </div>
                                        @endif

                                        @if ($meta?->incident_reason || $classification['has_conflict'])
                                            <div class="mt-1.5 rounded-lg border border-amber-500/25 bg-amber-950/25 px-2.5 py-1.5 text-[11px] text-amber-200">
                                                <strong class="text-amber-300">Decisión editorial / motivo vigente:</strong> {{ $classification['has_conflict'] ? $classification['conflict_reason'] : $meta->incident_reason }}
                                            </div>
                                        @endif
                                    @endif

                                    <div class="mt-2 flex flex-wrap items-center gap-2 text-[10px] text-gray-500">
                                        @if ($currentTab === 'published' && $post->published_at)
                                            <span>Publicada: <strong class="text-emerald-300" title="{{ $post->published_at->format('d/m/Y H:i:s') }}">{{ $post->published_at->format('d/m/Y H:i') }}</strong></span>
                                        @else
                                            <span>Recibido: <strong class="text-gray-300" title="{{ $post->created_at->format('d/m/Y H:i:s') }}">{{ $post->created_at->diffForHumans() }}</strong></span>
                                        @endif
                                        <span>• Sección: <strong class="text-gray-300">{{ $classification['destination'] }}</strong></span>
                                        @if ($post->source_subject)
                                            <span>• Asunto: <em class="text-gray-400">"{{ Str::limit($post->source_subject, 40) }}"</em></span>
                                        @endif
                                    </div>
                                </td>

                                {{-- Agencia / Remitente --}}
                                <td class="p-3.5 align-top">
                                    @php
                                        $sourceInfo = app(\App\Services\EmailSenderSourceResolver::class)->resolve((string) ($post->author_email ?? $meta?->sender_email));
                                    @endphp
                                    <div class="font-medium text-white text-xs">
                                        {{ $sourceInfo['source']?->name ?? 'Remitente No Registrado' }}
                                    </div>
                                    <div class="text-[10px] text-gray-400 mt-0.5 truncate max-w-[180px]" title="{{ $post->author_email }}">
                                        {{ $post->author_email ?: 'Sin remitente' }}
                                    </div>
                                    <div class="mt-1.5 flex items-center gap-1.5">
                                        @if ($sourceInfo['status'] === 'authorized')
                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-emerald-500/10 text-emerald-300 border border-emerald-500/20">
                                                🛡️ AUTORIZADA
                                            </span>
                                        @elseif ($sourceInfo['status'] === 'pending')
                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-amber-500/10 text-amber-300 border border-amber-500/20">
                                                ⏳ PENDIENTE
                                            </span>
                                        @elseif ($sourceInfo['status'] === 'blocked')
                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-rose-500/10 text-rose-300 border border-rose-500/20">
                                                🚫 BLOQUEADA
                                            </span>
                                        @else
                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-white/5 text-gray-400 border border-white/10">
                                                ℹ️ NO REGISTRADA
                                            </span>
                                        @endif
                                    </div>
                                </td>

                                {{-- Contadores Multimedia Reales --}}
                                <td class="p-3.5 align-top">
                                    <div class="space-y-1 text-xs">
                                        <div class="flex items-center justify-between" title="Fotografías adjuntas vs enlazadas">
                                            <span class="text-gray-400">📷 Fotos:</span>
                                            <strong class="text-white">
                                                {{ $mediaInv['attached_photos_count'] !== null ? $mediaInv['attached_photos_count'] : 'N/D' }} / {{ $mediaInv['linked_photos_count'] }}
                                            </strong>
                                        </div>
                                        <div class="flex items-center justify-between" title="Vídeos enlazados">
                                            <span class="text-gray-400">📹 Vídeos:</span>
                                            <strong class="text-white">{{ $mediaInv['linked_videos_count'] }}</strong>
                                        </div>
                                        <div class="flex items-center justify-between" title="Audios MP3 adjuntos vs plataformas">
                                            <span class="text-gray-400">🎵 Audios:</span>
                                            <strong class="text-white">
                                                {{ $mediaInv['attached_mp3s_count'] !== null ? $mediaInv['attached_mp3s_count'] : 'N/D' }}
                                            </strong>
                                        </div>
                                        <div class="flex items-center justify-between" title="Documentos o dossiers">
                                            <span class="text-gray-400">📄 Docs:</span>
                                            <strong class="text-white">
                                                {{ $mediaInv['attached_docs_count'] !== null ? $mediaInv['attached_docs_count'] : 'N/D' }}
                                            </strong>
                                        </div>
                                    </div>
                                </td>

                                {{-- Estado y Alertas --}}
                                <td class="p-3.5 align-top space-y-1.5">
                                    <div>
                                        @if ($post->status === 'published' || $post->is_published)
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-emerald-500/10 text-emerald-300 border border-emerald-500/20">
                                                PUBLICADO
                                            </span>
                                        @elseif ($post->status === 'scheduled')
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-blue-500/10 text-blue-300 border border-blue-500/20">
                                                ⏳ PROGRAMADO
                                            </span>
                                        @elseif ($post->status === 'rejected')
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-rose-500/10 text-rose-300 border border-rose-500/20">
                                                RECHAZADO
                                            </span>
                                        @else
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-white/5 text-gray-300 border border-white/10">
                                                BORRADOR
                                            </span>
                                        @endif
                                    </div>

                                    @if ($hasActiveEmbargo)
                                        <div class="inline-flex items-center gap-1 text-[10px] font-medium text-amber-300 bg-amber-950/40 border border-amber-600/50 px-1.5 py-0.5 rounded" title="Material bajo embargo de prensa">
                                            <span>⏳ EMBARGO:</span>
                                            <span>{{ $meta->embargo_until->format('d/m H:i') }}</span>
                                        </div>
                                    @endif

                                    @if ($pendingIncident)
                                        <div class="inline-flex items-center gap-1 text-[10px] font-medium text-rose-300 bg-rose-950/40 border border-rose-600/50 px-1.5 py-0.5 rounded animate-pulse" title="Rectificación pendiente">
                                            <span>🚨 INCIDENCIA</span>
                                        </div>
                                    @endif
                                </td>

                                {{-- Acciones --}}
                                <td class="p-3.5 sm:pr-5 align-top text-right">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <x-copy-public-link :item="$post" />
                                        <x-content-trash-action :item="$post" kind="posts" />
                                        <button 
                                            type="button" 
                                            @click="openQuickView({{ $post->id }})"
                                            class="inline-flex items-center justify-center h-7 w-7 rounded-md border border-white/10 bg-white/5 hover:bg-white/10 text-gray-300"
                                            title="Vista Rápida"
                                        >
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                        </button>

                                        <a 
                                            href="{{ route('admin.posts.edit', $post) }}" 
                                            class="inline-flex items-center justify-center h-7 w-7 rounded-md border border-white/10 bg-white/5 hover:bg-white/10 text-gray-300"
                                            title="Editar Noticia Completa"
                                        >
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                                        </a>

                                        @if ($post->status === 'rejected')
                                            <form action="{{ route('admin.editorial.restore', $post) }}" method="POST" class="inline" onsubmit="return confirm('¿Devolver esta pieza rechazada a la pestaña Por revisar?')">
                                                @csrf
                                                <button
                                                    type="submit"
                                                    class="inline-flex items-center justify-center h-7 px-2.5 rounded-md border border-amber-500/30 bg-amber-500/10 text-amber-200 hover:bg-amber-500/20 text-xs font-medium cursor-pointer"
                                                    title="Devolver a revisión"
                                                >
                                                    ↩️ Devolver a revisión
                                                </button>
                                            </form>
                                        @elseif (!$post->is_published && $post->status !== 'published')
                                            @if (empty($post->featured_image) && !empty($meta?->image_candidate_url))
                                                <form action="{{ route('admin.editorial.reevaluate', $post) }}" method="POST" class="inline">
                                                    @csrf
                                                    <button
                                                        type="submit"
                                                        class="inline-flex items-center justify-center h-7 px-2 rounded-md border border-sky-500/30 bg-sky-500/10 text-sky-200 hover:bg-sky-500/20 text-xs font-medium cursor-pointer"
                                                        title="Reintentar descarga de imagen acreditada (no publica automáticamente)"
                                                    >
                                                        🔄 Reintentar imagen
                                                    </button>
                                                </form>
                                            @elseif ($meta && in_array($meta->image_recovery_status, ['pending_retry', 'exhausted'], true))
                                                <form action="{{ route('admin.editorial.reevaluate', $post) }}" method="POST" class="inline">
                                                    @csrf
                                                    <button
                                                        type="submit"
                                                        class="inline-flex items-center justify-center h-7 px-2 rounded-md border border-sky-500/30 bg-sky-500/10 text-sky-200 hover:bg-sky-500/20 text-xs font-medium cursor-pointer"
                                                        title="Reevaluar estado técnico de la pieza (no publica automáticamente)"
                                                    >
                                                        🔍 Reevaluar
                                                    </button>
                                                </form>
                                            @endif

                                            @if ($post->hasPendingSources())
                                                <button 
                                                    type="button" 
                                                    @click="openQuickView({{ $post->id }})"
                                                    class="inline-flex items-center justify-center h-7 px-2 rounded-md border border-amber-500/30 bg-amber-500/10 text-amber-300 hover:bg-amber-500/20 text-xs font-medium"
                                                    title="Revisar fuentes pendientes antes de publicar"
                                                >
                                                    Revisar Fuentes
                                                </button>
                                            @else
                                                <button 
                                                    type="button" 
                                                    @click="openSingleApprove({{ $post->id }}, '{{ addslashes($post->title) }}')"
                                                    class="inline-flex items-center justify-center h-7 px-2 rounded-md border border-emerald-500/30 bg-emerald-500/10 text-emerald-300 hover:bg-emerald-500/20 text-xs font-medium cursor-pointer"
                                                    title="Aprobar y Publicar Ahora"
                                                >
                                                    Publicar
                                                </button>
                                            @endif

                                            <button
                                                type="button"
                                                @click="openReject({{ $post->id }})"
                                                class="inline-flex items-center justify-center h-7 w-7 rounded-md border border-rose-900/40 bg-rose-950/30 hover:bg-rose-900/40 text-rose-300 cursor-pointer"
                                                title="Rechazar pieza"
                                            >
                                                ✕
                                            </button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="p-12 text-center text-gray-500">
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
            class="fixed inset-0 z-50 overflow-hidden bg-black/80 backdrop-blur-sm"
            @keydown.escape.window="quickViewOpen = false"
        >
            <div class="absolute inset-y-0 right-0 max-w-full flex pl-10">
                <div 
                    class="w-screen max-w-2xl border-l border-white/10 bg-[#101012] p-6 shadow-2xl overflow-y-auto space-y-5"
                    @click.away="quickViewOpen = false"
                >
                    <div class="flex items-center justify-between border-b border-white/10 pb-4">
                        <div>
                            <span class="text-[10px] uppercase font-bold tracking-widest text-[#c32720]">Bandeja Editorial</span>
                            <h2 class="font-display text-lg uppercase tracking-wider text-white mt-0.5">Vista Rápida de Noticia</h2>
                        </div>
                        <button type="button" @click="quickViewOpen = false" class="text-gray-400 hover:text-white text-lg">✕</button>
                    </div>

                    <template x-if="quickViewLoading">
                        <div class="py-16 text-center text-gray-400">
                            <div class="animate-spin inline-block w-6 h-6 border-2 border-current border-t-transparent text-[#c32720] rounded-full"></div>
                            <p class="mt-2 text-xs">Cargando detalles del comunicado...</p>
                        </div>
                    </template>

                    <template x-if="!quickViewLoading && quickViewData">
                        <div class="space-y-5 text-xs">
                            {{-- Pestañas del Drawer --}}
                            <div class="flex border-b border-white/10 text-xs font-medium">
                                <button type="button" @click="quickViewTab = 'summary'" :class="quickViewTab === 'summary' ? 'border-b-2 border-[#c32720] text-white' : 'text-gray-400 hover:text-white'" class="pb-2 px-3">Resumen</button>
                                <button type="button" @click="quickViewTab = 'content'" :class="quickViewTab === 'content' ? 'border-b-2 border-[#c32720] text-white' : 'text-gray-400 hover:text-white'" class="pb-2 px-3">Contenido</button>
                                <button type="button" @click="quickViewTab = 'media'" :class="quickViewTab === 'media' ? 'border-b-2 border-[#c32720] text-white' : 'text-gray-400 hover:text-white'" class="pb-2 px-3">Multimedia</button>
                                <button type="button" @click="quickViewTab = 'security'" :class="quickViewTab === 'security' ? 'border-b-2 border-[#c32720] text-white' : 'text-gray-400 hover:text-white'" class="pb-2 px-3 inline-flex items-center gap-1.5">
                                    <span>Auditoría & Fuentes</span>
                                    <template x-if="quickViewData.meta && quickViewData.meta.has_pending_sources">
                                        <span class="text-[10px] px-1.5 py-0.2 rounded font-mono font-bold bg-amber-500/20 text-amber-300 border border-amber-500/30" x-text="quickViewData.meta.pending_sources.length"></span>
                                    </template>
                                </button>
                            </div>

                            {{-- Pestaña 1: Resumen --}}
                            <div x-show="quickViewTab === 'summary'" class="space-y-4">
                                <div class="rounded-xl border border-white/10 bg-white/[0.02] p-4 space-y-2.5">
                                    <div class="flex flex-wrap items-center gap-2" x-show="quickViewData.classification">
                                        <span
                                            class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider border"
                                            :class="quickViewData.classification ? quickViewData.classification.badge_classes : ''"
                                        >
                                            <span x-text="quickViewData.classification ? quickViewData.classification.icon : ''"></span>
                                            <span x-text="quickViewData.classification ? quickViewData.classification.label : 'Sin clasificar'"></span>
                                        </span>
                                        <span class="text-[11px] text-gray-300">
                                            Sección de destino: <strong class="text-white" x-text="quickViewData.classification ? quickViewData.classification.destination : 'Sin sección asignada'"></strong>
                                        </span>
                                        <template x-if="quickViewData.classification && quickViewData.classification.type === 'efemeride' && quickViewData.classification.historical_year">
                                            <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold border border-amber-500/30 bg-amber-500/10 text-amber-200">
                                                Año histórico: <span x-text="quickViewData.classification.historical_year"></span>
                                            </span>
                                        </template>
                                    </div>

                                    <template x-if="quickViewData.classification && quickViewData.classification.has_conflict">
                                        <div class="rounded-lg border border-rose-500/30 bg-rose-500/10 p-2.5 text-[11px] text-rose-200" x-text="quickViewData.classification.conflict_reason"></div>
                                    </template>

                                    <div class="text-[10px] uppercase text-gray-400 font-semibold">Titular</div>
                                    <div class="text-base font-semibold text-white" x-text="quickViewData.title"></div>
                                    <div class="text-xs text-gray-300 mt-2" x-text="quickViewData.excerpt"></div>
                                </div>

                                <div class="grid grid-cols-2 gap-3 text-xs">
                                    <div class="rounded-xl border border-white/10 bg-white/[0.02] p-3">
                                        <div class="text-[10px] uppercase text-gray-400 font-semibold">Remitente</div>
                                        <div class="text-white mt-1" x-text="quickViewData.author_email"></div>
                                    </div>
                                    <div class="rounded-xl border border-white/10 bg-white/[0.02] p-3">
                                        <div class="text-[10px] uppercase text-gray-400 font-semibold">Estado</div>
                                        <div class="text-white mt-1 uppercase" x-text="quickViewData.status"></div>
                                    </div>
                                </div>

                                <template x-if="quickViewData.meta && quickViewData.meta.editorial_notes">
                                    <div class="rounded-xl border border-white/10 bg-white/[0.02] p-4">
                                        <div class="text-[10px] uppercase text-gray-400 font-semibold">Notas Editoriales</div>
                                        <div class="text-gray-300 mt-1" x-text="quickViewData.meta.editorial_notes"></div>
                                    </div>
                                </template>
                            </div>

                            {{-- Pestaña 2: Contenido --}}
                            <div x-show="quickViewTab === 'content'" class="space-y-4 text-xs">
                                <template x-if="quickViewData.featured_image">
                                    <div class="rounded-xl border border-white/10 overflow-hidden">
                                        <img :src="quickViewData.featured_image" class="w-full h-48 object-cover">
                                    </div>
                                </template>
                                <div class="rounded-xl border border-white/10 bg-white/[0.02] p-4 space-y-3">
                                    <div class="text-[10px] uppercase text-gray-400 font-semibold">Vista Previa de Redacción</div>
                                    <div class="text-gray-300 leading-relaxed whitespace-pre-line" x-text="quickViewData.content_preview"></div>
                                </div>
                            </div>

                            {{-- Pestaña 3: Multimedia & Enlaces --}}
                            <div x-show="quickViewTab === 'media'" class="space-y-4 text-xs">
                                <div class="grid grid-cols-2 gap-3">
                                    <div class="rounded-xl border border-white/10 p-3 bg-white/[0.02]">
                                        <div class="text-[10px] uppercase text-gray-400 font-semibold">Fotografías</div>
                                        <div class="text-white mt-1" x-text="(quickViewData.media_inventory.attached_photos_count !== null ? quickViewData.media_inventory.attached_photos_count : 'N/D') + ' adjuntas / ' + quickViewData.media_inventory.linked_photos_count + ' enlazadas'"></div>
                                    </div>
                                    <div class="rounded-xl border border-white/10 p-3 bg-white/[0.02]">
                                        <div class="text-[10px] uppercase text-gray-400 font-semibold">Audio / MP3</div>
                                        <div class="text-white mt-1" x-text="(quickViewData.media_inventory.attached_mp3s_count !== null ? quickViewData.media_inventory.attached_mp3s_count : 'N/D') + ' MP3 / ' + quickViewData.media_inventory.linked_music_count + ' enlaces'"></div>
                                    </div>
                                </div>

                                <div class="rounded-xl border border-white/10 p-4 bg-white/[0.02] space-y-3">
                                    <div class="flex items-center justify-between">
                                        <div class="text-[10px] uppercase text-gray-400 font-semibold">Material de Prensa Privado (Enlaces detectados)</div>
                                        <span class="text-[10px] px-2 py-0.5 rounded-full border border-white/10 bg-white/5 text-gray-200" x-text="(quickViewData.press_materials ? quickViewData.press_materials.length : 0) + ' enlaces'"></span>
                                    </div>

                                    <template x-if="!quickViewData.press_materials || quickViewData.press_materials.length === 0">
                                        <p class="text-[11px] text-gray-400">No hay enlaces privados de descarga o plataformas de prensa registrados para esta noticia.</p>
                                    </template>

                                    <div class="space-y-2.5" x-show="quickViewData.press_materials && quickViewData.press_materials.length > 0">
                                        <template x-for="pml in quickViewData.press_materials" :key="pml.id">
                                            <div class="rounded-lg border border-white/10 bg-black/40 p-3 space-y-2">
                                                <div class="flex flex-wrap items-center justify-between gap-2">
                                                    <div class="flex flex-wrap items-center gap-1.5">
                                                        <span class="font-semibold text-white uppercase text-[11px]" x-text="pml.provider_label"></span>
                                                        <span class="rounded border px-1.5 py-0.5 text-[10px] font-semibold" :class="pml.status_badge_classes" x-text="pml.status_label"></span>
                                                        <span class="rounded border border-white/10 bg-white/5 px-1.5 py-0.5 text-[10px] text-gray-300" x-text="pml.capability_label"></span>
                                                    </div>

                                                    <div class="flex items-center gap-1.5">
                                                        <template x-if="pml.can_download">
                                                            <a :href="pml.download_url" class="inline-flex items-center rounded bg-[#c32720] hover:bg-[#a8201a] px-2.5 py-1 text-[10px] font-semibold text-white" x-text="'Descargar (' + (pml.human_file_size || 'archivo') + ')'"></a>
                                                        </template>
                                                        <template x-if="pml.can_retry">
                                                            <form :action="pml.retry_url" method="POST" class="inline">
                                                                @csrf
                                                                <button type="submit" class="inline-flex items-center rounded border border-sky-500/30 bg-sky-500/10 hover:bg-sky-500/20 px-2.5 py-1 text-[10px] font-medium text-sky-200 cursor-pointer">Comprobar</button>
                                                            </form>
                                                        </template>
                                                    </div>
                                                </div>

                                                <div class="font-mono text-[10px] text-gray-300 break-all" x-text="pml.redacted_url"></div>
                                                <div class="text-[11px] text-gray-400" x-show="pml.last_result_reason" x-text="pml.last_result_reason"></div>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </div>

                            {{-- Pestaña 4: Auditoría & Telemetría IA --}}
                            <div x-show="quickViewTab === 'security'" class="space-y-4 text-xs">
                                <div class="rounded-xl border border-white/10 p-4 bg-white/[0.02] space-y-2">
                                    <div class="text-[10px] uppercase text-gray-400 font-semibold">Verificación del Remitente</div>
                                    <div>Agencia: <strong class="text-white" x-text="quickViewData.source.name"></strong></div>
                                    <div>Correo: <span class="text-gray-300" x-text="quickViewData.author_email"></span></div>
                                    <div>Estado: <span class="font-bold uppercase tracking-wider" x-text="quickViewData.source.status"></span></div>
                                </div>

                                <template x-if="quickViewData.meta && quickViewData.meta.sources && quickViewData.meta.sources.length > 0">
                                    <div class="rounded-xl border border-white/10 p-4 bg-white/[0.02] space-y-2">
                                        <div class="text-[10px] uppercase text-gray-400 font-semibold">Fuentes Consultadas y Aprobación Editorial</div>
                                        <ul class="space-y-1.5 mt-2">
                                            <template x-for="sourceUrl in quickViewData.meta.sources" :key="sourceUrl">
                                                <li class="flex items-center justify-between gap-2 p-1.5 rounded border border-white/5 bg-white/[0.01]">
                                                    <span class="text-gray-300 font-mono text-[11px] truncate" x-text="sourceUrl"></span>
                                                    <span 
                                                        class="text-[10px] px-1.5 py-0.5 rounded font-semibold shrink-0"
                                                        :class="(quickViewData.meta.approved_urls && quickViewData.meta.approved_urls.includes(sourceUrl)) ? 'bg-emerald-500/20 text-emerald-300 border border-emerald-500/30' : 'bg-amber-500/20 text-amber-300 border border-amber-500/30'"
                                                        x-text="(quickViewData.meta.approved_urls && quickViewData.meta.approved_urls.includes(sourceUrl)) ? 'Aprobada' : 'Pendiente'"
                                                    ></span>
                                                </li>
                                            </template>
                                        </ul>
                                        <template x-if="quickViewData.meta && quickViewData.meta.approved_at">
                                            <div class="text-[11px] text-emerald-400 pt-2 border-t border-white/5">
                                                Aprobadas por <strong x-text="quickViewData.meta.approved_by || 'Editor'"></strong> el <span x-text="quickViewData.meta.approved_at"></span>.
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>

                            {{-- Bloque visible de fuentes pendientes antes de confirmar --}}
                            <template x-if="quickViewData.meta && quickViewData.meta.has_pending_sources">
                                <div class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3.5 space-y-2">
                                    <div class="flex items-center justify-between">
                                        <span class="text-xs font-bold text-amber-300 uppercase tracking-wider flex items-center gap-1.5">
                                            <svg class="w-4 h-4 shrink-0 text-amber-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                                            Fuentes pendientes de aprobación expresa
                                        </span>
                                        <span class="text-[10px] px-2 py-0.5 rounded font-mono font-bold bg-amber-500/20 text-amber-200 border border-amber-500/30" x-text="quickViewData.meta.pending_sources.length + ' pendientes'"></span>
                                    </div>
                                    <p class="text-[11px] text-gray-300">
                                        Para publicar este artículo, verifica y autoriza las siguientes direcciones externas consultadas. La aprobación es solo para las URLs marcadas y solo para esta noticia.
                                    </p>
                                    <ul class="space-y-1.5 mt-2">
                                        <template x-for="url in quickViewData.meta.pending_sources" :key="url">
                                            <li class="flex items-center justify-between gap-2 p-2 rounded bg-black/40 border border-amber-500/20 text-[11px] font-mono text-amber-200/90 break-all">
                                                <label class="flex items-center gap-2 min-w-0 cursor-pointer">
                                                    <input type="checkbox" :value="url" x-model="selectedSourceUrls" class="shrink-0 rounded border-white/20 bg-black/40">
                                                    <a :href="url" target="_blank" rel="noopener noreferrer" class="hover:text-white underline hover:no-underline truncate" x-text="url"></a>
                                                </label>
                                                <span class="text-[10px] px-1.5 py-0.5 rounded font-semibold bg-amber-500/20 text-amber-300 border border-amber-500/30 shrink-0">Pendiente</span>
                                            </li>
                                        </template>
                                    </ul>

                                    {{-- Acción 1: guardar la aprobación de las URLs marcadas, SIN publicar ni programar --}}
                                    <form :action="'/admin/editorial/' + quickViewData.id + '/approve-urls'" method="POST" class="pt-2" @submit="if (selectedSourceUrls.length === 0) { $event.preventDefault(); }">
                                        @csrf
                                        <template x-for="url in selectedSourceUrls" :key="'sel-' + url">
                                            <input type="hidden" name="urls[]" :value="url">
                                        </template>
                                        <button type="submit" :disabled="selectedSourceUrls.length === 0" class="inline-flex items-center justify-center h-8 px-3 rounded-lg bg-amber-600 hover:bg-amber-500 text-white text-xs font-semibold disabled:opacity-50">
                                            💾 Guardar aprobación de estas fuentes
                                        </button>
                                        <p class="mt-1.5 text-[10px] text-gray-400" x-show="selectedSourceUrls.length === 0">Marca al menos una URL para guardar su aprobación.</p>
                                        <p class="mt-1.5 text-[10px] text-gray-400">Esto no publica la noticia. Publícala después con el botón de publicación.</p>
                                    </form>
                                </div>
                            </template>

                            {{-- Botones de Acción al pie del Drawer --}}
                            <div class="border-t border-white/10 pt-4 flex flex-wrap items-center justify-between gap-3">
                                <a :href="'/admin/posts/' + quickViewData.id + '/edit'" class="inline-flex items-center justify-center h-8 px-3 rounded-lg border border-white/10 bg-white/5 hover:bg-white/10 text-gray-200 text-xs font-medium">
                                    ✏️ Abrir Editor Completo
                                </a>

                                <div class="flex items-center gap-2">
                                    <template x-if="quickViewData.status === 'rejected'">
                                        <form :action="'/admin/editorial/' + quickViewData.id + '/restore'" method="POST" onsubmit="return confirm('¿Devolver esta pieza a Por revisar?')">
                                            @csrf
                                            <button type="submit" class="inline-flex items-center justify-center h-8 px-3 rounded-lg bg-amber-600 hover:bg-amber-500 text-white text-xs font-semibold">
                                                ↩️ Devolver a revisión
                                            </button>
                                        </form>
                                    </template>

                                    <template x-if="quickViewData.status !== 'rejected' && !quickViewData.is_published && quickViewData.status !== 'published'">
                                        <div class="flex items-center gap-2">
                                            {{-- Opción A: Si hay fuentes pendientes -> Acción explícita «Aprobar estas fuentes y publicar» --}}
                                            <template x-if="quickViewData.meta && quickViewData.meta.has_pending_sources">
                                                <form :action="'/admin/editorial/' + quickViewData.id + '/approve'" method="POST" onsubmit="return confirm('¿Aprobar explícitamente las fuentes mostradas y publicar ahora?')">
                                                    @csrf
                                                    <input type="hidden" name="approve_explicit_sources" value="1">
                                                    <template x-for="url in quickViewData.meta.pending_sources" :key="url">
                                                        <input type="hidden" name="sources_to_approve[]" :value="url">
                                                    </template>
                                                    <button type="submit" class="inline-flex items-center justify-center h-8 px-3 rounded-lg bg-amber-600 hover:bg-amber-500 text-white text-xs font-semibold">
                                                        ✅ Aprobar estas fuentes y publicar
                                                    </button>
                                                </form>
                                            </template>

                                            {{-- Opción B: Si las fuentes ya están aprobadas o no tiene fuentes pendientes -> Botón normal «Publicar Ahora» --}}
                                            <template x-if="!quickViewData.meta || !quickViewData.meta.has_pending_sources">
                                                <form :action="'/admin/editorial/' + quickViewData.id + '/approve'" method="POST" onsubmit="return confirm('¿Aprobar y publicar ahora?')">
                                                    @csrf
                                                    <button type="submit" class="inline-flex items-center justify-center h-8 px-3 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-semibold">
                                                        ✅ Publicar Ahora
                                                    </button>
                                                </form>
                                            </template>

                                            <button type="button" @click="quickViewOpen = false; openSchedule(quickViewData.id)" class="inline-flex items-center justify-center h-8 px-3 rounded-lg border border-white/10 bg-white/5 hover:bg-white/10 text-gray-200 text-xs font-medium">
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
        <div x-show="scheduleModalOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm">
            <div class="w-full max-w-md rounded-2xl border border-white/10 bg-[#101012] p-6 shadow-2xl space-y-4">
                <h3 class="font-display text-lg uppercase tracking-wider text-white">Programar Publicación</h3>
                <p class="text-xs text-gray-400">Selecciona la fecha y hora futura para publicar esta noticia automáticamente.</p>

                <form :action="'/admin/editorial/' + scheduleTargetId + '/schedule'" method="POST" class="space-y-4">
                    @csrf
                    <div>
                        <label class="block text-xs uppercase tracking-wider text-gray-400 mb-1">Fecha y Hora de Publicación</label>
                        <input type="datetime-local" name="scheduled_at" x-model="scheduleDate" required class="w-full rounded-lg border border-white/10 bg-black/40 px-3 py-2 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none">
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="scheduleModalOpen = false" class="inline-flex items-center justify-center h-8 px-3 rounded-lg border border-white/10 bg-white/5 text-gray-300 text-xs hover:bg-white/10">Cancelar</button>
                        <button type="submit" class="inline-flex items-center justify-center h-8 px-4 rounded-lg bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold">Confirmar Programación</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- MODAL INDIVIDUAL: RECHAZAR NOTICIA --}}
        <div x-show="rejectModalOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm">
            <div class="w-full max-w-md rounded-2xl border border-white/10 bg-[#101012] p-6 shadow-2xl space-y-4">
                <h3 class="font-display text-lg uppercase tracking-wider text-white">Rechazar Noticia</h3>
                <p class="text-xs text-gray-400">La noticia cambiará a estado rechazado sin eliminarse, garantizando trazabilidad.</p>

                <form :action="'/admin/editorial/' + rejectTargetId + '/reject'" method="POST" class="space-y-4">
                    @csrf
                    <div>
                        <label class="block text-xs uppercase tracking-wider text-gray-400 mb-1">Motivo del Rechazo</label>
                        <input type="text" name="reason" x-model="rejectReason" placeholder="Ej. Fuera de línea editorial, spam, información obsoleta..." required class="w-full rounded-lg border border-white/10 bg-black/40 px-3 py-2 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none">
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="rejectModalOpen = false" class="inline-flex items-center justify-center h-8 px-3 rounded-lg border border-white/10 bg-white/5 text-gray-300 text-xs hover:bg-white/10">Cancelar</button>
                        <button type="submit" class="inline-flex items-center justify-center h-8 px-4 rounded-lg bg-rose-900 hover:bg-rose-800 text-rose-200 text-xs font-semibold">Confirmar Rechazo</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- MODAL MASIVO: PROGRAMAR PUBLICACIÓN SELECCIONADAS --}}
        <div x-show="bulkScheduleOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm">
            <div class="w-full max-w-md rounded-2xl border border-white/10 bg-[#101012] p-6 shadow-2xl space-y-4">
                <h3 class="font-display text-lg uppercase tracking-wider text-white">Programar Selección Masiva</h3>
                <p class="text-xs text-gray-400">Se programarán <strong x-text="selectedPosts.length"></strong> noticias para la fecha especificada.</p>

                <form action="{{ route('admin.editorial.bulk-action') }}" method="POST" class="space-y-4">
                    @csrf
                    <input type="hidden" name="action" value="schedule">
                    <template x-for="id in selectedPosts" :key="id">
                        <input type="hidden" name="post_ids[]" :value="id">
                    </template>

                    <div>
                        <label class="block text-xs uppercase tracking-wider text-gray-400 mb-1">Fecha y Hora Programada</label>
                        <input type="datetime-local" name="scheduled_at" x-model="bulkScheduleDate" required class="w-full rounded-lg border border-white/10 bg-black/40 px-3 py-2 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none">
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="bulkScheduleOpen = false" class="inline-flex items-center justify-center h-8 px-3 rounded-lg border border-white/10 bg-white/5 text-gray-300 text-xs hover:bg-white/10">Cancelar</button>
                        <button type="submit" class="inline-flex items-center justify-center h-8 px-4 rounded-lg bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold">Programar Todas</button>
                    </div>
                </form>
            </div>
        </div>
        {{-- MODAL MASIVO: CONFIRMAR PUBLICACIÓN SELECCIONADAS --}}
        <div 
            x-show="bulkApproveConfirmOpen" 
            x-cloak 
            class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm"
            @keydown.escape.window="bulkApproveConfirmOpen = false"
        >
            <div 
                class="w-full max-w-lg rounded-2xl border border-white/10 bg-[#101012] p-6 shadow-2xl space-y-4"
                @click.away="bulkApproveConfirmOpen = false"
            >
                <div class="flex items-center justify-between border-b border-white/10 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="text-emerald-400 text-lg">🛡️</span>
                        <h3 class="font-display text-lg uppercase tracking-wider text-white">Confirmar Publicación</h3>
                    </div>
                    <button type="button" @click="bulkApproveConfirmOpen = false" class="text-gray-400 hover:text-white text-sm cursor-pointer">✕</button>
                </div>

                <div class="space-y-3 text-xs text-gray-300 leading-relaxed">
                    <p>
                        ¿Deseas procesar la publicación de las <strong class="text-white" x-text="selectedPosts.length"></strong> noticias seleccionadas?
                    </p>
                    <div class="rounded-xl border border-white/10 bg-white/[0.02] p-3 space-y-2 text-gray-400">
                        <div class="text-[11px] font-semibold text-gray-200 uppercase tracking-wider flex items-center gap-1.5">
                            <span>⚙️ Protocolo de Protección Editorial</span>
                        </div>
                        <ul class="space-y-1 text-[11px] text-gray-400 list-disc list-inside">
                            <li>Cada noticia se valida individualmente de forma aislada.</li>
                            <li>Noticias sin portada utilizable o con fuentes pendientes <strong class="text-amber-300">no se publicarán</strong> y quedarán a resguardo en borrador.</li>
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

                    <div class="flex items-center justify-end gap-2 pt-2 border-t border-white/10">
                        <button 
                            type="button" 
                            @click="bulkApproveConfirmOpen = false" 
                            class="inline-flex items-center justify-center h-8 px-3 rounded-lg border border-white/10 bg-white/5 text-gray-300 text-xs hover:bg-white/10 transition-colors cursor-pointer"
                        >
                            Cancelar
                        </button>
                        <button 
                            type="submit" 
                            :disabled="isSubmitting"
                            class="inline-flex items-center justify-center h-8 px-4 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-semibold shadow-md transition-colors disabled:opacity-50 cursor-pointer"
                        >
                            <span x-show="!isSubmitting">Publicar Seleccionadas</span>
                            <span x-show="isSubmitting" class="flex items-center gap-1.5">
                                <span class="animate-spin inline-block w-3.5 h-3.5 border-2 border-current border-t-transparent rounded-full"></span>
                                <span>Publicando...</span>
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- MODAL MASIVO: CONFIRMAR RECHAZO SELECCIONADAS --}}
        <div 
            x-show="bulkRejectConfirmOpen" 
            x-cloak 
            class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm"
            @keydown.escape.window="bulkRejectConfirmOpen = false"
        >
            <div 
                class="w-full max-w-lg rounded-2xl border border-white/10 bg-[#101012] p-6 shadow-2xl space-y-4"
                @click.away="bulkRejectConfirmOpen = false"
            >
                <div class="flex items-center justify-between border-b border-white/10 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="text-rose-400 text-lg">⚠️</span>
                        <h3 class="font-display text-lg uppercase tracking-wider text-white">Rechazar Selección Masiva</h3>
                    </div>
                    <button type="button" @click="bulkRejectConfirmOpen = false" class="text-gray-400 hover:text-white text-sm cursor-pointer">✕</button>
                </div>

                <div class="space-y-3 text-xs text-gray-300 leading-relaxed">
                    <p>
                        ¿Deseas rechazar las <strong class="text-white" x-text="selectedPosts.length"></strong> noticias seleccionadas?
                    </p>
                    <p class="text-[11px] text-gray-400">
                        Las noticias seleccionadas cambiarán a estado rechazado conservando su trazabilidad e historial en el sistema sin eliminarse de la base de datos.
                    </p>
                </div>

                <form action="{{ route('admin.editorial.bulk-action') }}" method="POST" @submit="isSubmitting = true">
                    @csrf
                    <input type="hidden" name="action" value="reject">
                    <template x-for="id in selectedPosts" :key="id">
                        <input type="hidden" name="post_ids[]" :value="id">
                    </template>

                    <div class="flex items-center justify-end gap-2 pt-2 border-t border-white/10">
                        <button 
                            type="button" 
                            @click="bulkRejectConfirmOpen = false" 
                            class="inline-flex items-center justify-center h-8 px-3 rounded-lg border border-white/10 bg-white/5 text-gray-300 text-xs hover:bg-white/10 transition-colors cursor-pointer"
                        >
                            Cancelar
                        </button>
                        <button 
                            type="submit" 
                            :disabled="isSubmitting"
                            class="inline-flex items-center justify-center h-8 px-4 rounded-lg bg-rose-900 hover:bg-rose-800 text-rose-200 text-xs font-semibold shadow-md transition-colors disabled:opacity-50 cursor-pointer"
                        >
                            <span x-show="!isSubmitting">Confirmar Rechazo</span>
                            <span x-show="isSubmitting" class="flex items-center gap-1.5">
                                <span class="animate-spin inline-block w-3.5 h-3.5 border-2 border-current border-t-transparent rounded-full"></span>
                                <span>Rechazando...</span>
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- MODAL INDIVIDUAL: CONFIRMAR PUBLICACIÓN DIRECTA --}}
        <div 
            x-show="singleApproveOpen" 
            x-cloak 
            class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm"
            @keydown.escape.window="singleApproveOpen = false"
        >
            <div 
                class="w-full max-w-md rounded-2xl border border-white/10 bg-[#101012] p-6 shadow-2xl space-y-4"
                @click.away="singleApproveOpen = false"
            >
                <div class="flex items-center justify-between border-b border-white/10 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="text-emerald-400 text-lg">🛡️</span>
                        <h3 class="font-display text-lg uppercase tracking-wider text-white">Publicar Noticia</h3>
                    </div>
                    <button type="button" @click="singleApproveOpen = false" class="text-gray-400 hover:text-white text-sm cursor-pointer">✕</button>
                </div>

                <div class="space-y-3 text-xs text-gray-300 leading-relaxed">
                    <p>
                        ¿Aprobar y publicar de inmediato la noticia: <strong class="text-white" x-text="singleApproveTitle"></strong>?
                    </p>
                    <p class="text-[11px] text-gray-400">
                        Se verificará la existencia y validez de su imagen de portada, ausencia de embargos activos y estado de sus fuentes de información.
                    </p>
                </div>

                <form :action="'/admin/editorial/' + singleApproveId + '/approve'" method="POST" @submit="isSubmitting = true">
                    @csrf
                    <div class="flex items-center justify-end gap-2 pt-2 border-t border-white/10">
                        <button 
                            type="button" 
                            @click="singleApproveOpen = false" 
                            class="inline-flex items-center justify-center h-8 px-3 rounded-lg border border-white/10 bg-white/5 text-gray-300 text-xs hover:bg-white/10 transition-colors cursor-pointer"
                        >
                            Cancelar
                        </button>
                        <button 
                            type="submit" 
                            :disabled="isSubmitting"
                            class="inline-flex items-center justify-center h-8 px-4 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-semibold shadow-md transition-colors disabled:opacity-50 cursor-pointer"
                        >
                            <span x-show="!isSubmitting">Publicar Ahora</span>
                            <span x-show="isSubmitting" class="flex items-center gap-1.5">
                                <span class="animate-spin inline-block w-3.5 h-3.5 border-2 border-current border-t-transparent rounded-full"></span>
                                <span>Publicando...</span>
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.admin>
