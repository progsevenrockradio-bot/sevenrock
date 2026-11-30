<x-layouts.admin :title="'Estadísticas de podcasts - '.config('app.name')">
    @php
        $fmt = static fn ($value) => $value === null ? 'Sin datos' : number_format((int) $value, 0, ',', '.');
        $periodLabel = \Illuminate\Support\Carbon::parse($filters['from'])->format('d/m/Y') . ' – ' . \Illuminate\Support\Carbon::parse($filters['to'])->format('d/m/Y');
        $sinceLabel = $trackingSince->format('d/m/Y');
    @endphp

    <div class="space-y-6">
        {{-- Cabecera --}}
        <header class="rounded-2xl border border-white/5 bg-[#101012] p-5 sm:p-6 shadow-xl">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                <div>
                    <div class="flex items-center gap-2 text-xs font-medium text-gray-400">
                        <a href="{{ route('admin.podcast-uploads.index') }}" class="hover:text-white transition-colors">Emisiones y podcasts</a>
                        <span class="text-gray-600">/</span>
                        <span class="text-[#c32720]">Estadísticas de podcasts</span>
                    </div>
                    <h1 class="mt-1 font-display text-2xl sm:text-3xl font-bold tracking-wide uppercase text-white">
                        Estadísticas de podcasts
                    </h1>
                    <p class="mt-1 max-w-3xl text-xs sm:text-sm text-gray-400 font-sans">
                        Interés del público en las fichas públicas de episodios: visitas, reproducciones iniciadas y solicitudes de descarga.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                    <a href="{{ route('admin.podcast-uploads.index') }}" class="h-9 px-3.5 rounded-lg border border-white/10 bg-white/5 hover:bg-white/10 text-xs font-medium text-gray-200 hover:text-white transition-colors inline-flex items-center gap-1.5">
                        <span>← Volver a Emisiones y podcasts</span>
                    </a>
                </div>
            </div>
        </header>

        {{-- Filtros --}}
        <section class="rounded-2xl border border-white/5 bg-[#101012] p-5 shadow-xl">
            <form method="GET" action="{{ route('admin.podcast-uploads.statistics') }}" class="space-y-4">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <label for="stats_program" class="block text-[11px] font-semibold uppercase tracking-wider text-gray-400 mb-1.5">Programa</label>
                        <select id="stats_program" name="master_program_id" class="w-full h-9 rounded-lg border border-white/10 bg-[#151518] px-3 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none">
                            <option value="">Todos los programas</option>
                            @foreach ($programs as $program)
                                <option value="{{ $program->id }}" @selected((int) ($filters['master_program_id'] ?? 0) === (int) $program->id)>{{ $program->nombre }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="stats_from" class="block text-[11px] font-semibold uppercase tracking-wider text-gray-400 mb-1.5">Desde</label>
                        <input id="stats_from" type="date" name="from" value="{{ $filters['from'] }}" class="w-full h-9 rounded-lg border border-white/10 bg-[#151518] px-3 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none">
                    </div>
                    <div>
                        <label for="stats_to" class="block text-[11px] font-semibold uppercase tracking-wider text-gray-400 mb-1.5">Hasta</label>
                        <input id="stats_to" type="date" name="to" value="{{ $filters['to'] }}" class="w-full h-9 rounded-lg border border-white/10 bg-[#151518] px-3 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none">
                    </div>
                    <div>
                        <label for="stats_sort" class="block text-[11px] font-semibold uppercase tracking-wider text-gray-400 mb-1.5">Ordenar por</label>
                        <select id="stats_sort" name="sort" class="w-full h-9 rounded-lg border border-white/10 bg-[#151518] px-3 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none">
                            @foreach ($sortOptions as $key => $label)
                                <option value="{{ $key }}" @selected($filters['sort'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <label class="flex items-center gap-2 cursor-pointer text-xs text-gray-300">
                        <input type="checkbox" name="show_all" value="1" @checked($filters['show_all']) class="h-4 w-4 rounded border-white/20 bg-zinc-900 accent-[#c32720]">
                        Incluir episodios sin actividad registrada
                    </label>
                    <div class="flex items-center gap-2">
                        <a href="{{ route('admin.podcast-uploads.statistics') }}" class="h-9 px-3.5 rounded-lg border border-white/10 bg-white/5 hover:bg-white/10 text-xs font-medium text-gray-200 hover:text-white transition-colors inline-flex items-center gap-1.5">Restablecer</a>
                        <button type="submit" class="h-9 px-3.5 rounded-lg border border-[#c32720]/50 bg-[#c32720] hover:bg-[#a9201a] text-xs font-semibold text-white transition-colors inline-flex items-center gap-1.5">Aplicar filtros</button>
                    </div>
                </div>
            </form>
        </section>

        {{-- Totales: período vs acumulado --}}
        <section class="grid gap-4 lg:grid-cols-2">
            <div class="rounded-2xl border border-white/5 bg-[#101012] p-5 shadow-xl">
                <h2 class="text-sm font-semibold text-white">En el período seleccionado</h2>
                <p class="mt-0.5 text-xs text-gray-400">{{ $periodLabel }}</p>
                <div class="mt-4 grid gap-3 sm:grid-cols-3">
                    <div class="rounded-lg border border-white/10 bg-white/[0.02] p-3">
                        <div class="text-[11px] uppercase tracking-wider text-gray-400">Visitas</div>
                        <div class="mt-1 text-2xl font-bold text-white">{{ $fmt($totals['views_period']) }}</div>
                    </div>
                    <div class="rounded-lg border border-white/10 bg-white/[0.02] p-3">
                        <div class="text-[11px] uppercase tracking-wider text-gray-400">Reproducciones</div>
                        <div class="mt-1 text-2xl font-bold text-white">{{ $fmt($totals['plays_period']) }}</div>
                        <div class="mt-0.5 text-[11px] text-gray-500">Desde {{ $sinceLabel }}</div>
                    </div>
                    <div class="rounded-lg border border-white/10 bg-white/[0.02] p-3">
                        <div class="text-[11px] uppercase tracking-wider text-gray-400">Solicitudes de descarga</div>
                        <div class="mt-1 text-2xl font-bold text-white">{{ $fmt($totals['downloads_period']) }}</div>
                        <div class="mt-0.5 text-[11px] text-gray-500">Solo con descarga activa</div>
                    </div>
                </div>
                @if (! $periodAvailable)
                    <p class="mt-3 text-xs text-amber-400">Sin datos: el registro por fecha comenzó el {{ $sinceLabel }} y el rango elegido es anterior.</p>
                @elseif ($periodPartial)
                    <p class="mt-3 text-xs text-amber-400">El registro por fecha comenzó el {{ $sinceLabel }}; los días anteriores no tienen datos y no se mezclan con el acumulado.</p>
                @endif
            </div>

            <div class="rounded-2xl border border-white/5 bg-[#101012] p-5 shadow-xl">
                <h2 class="text-sm font-semibold text-white">Acumulado histórico (no depende del rango)</h2>
                <p class="mt-0.5 text-xs text-gray-400">Contadores totales guardados en cada episodio desde su inicio.</p>
                <div class="mt-4 grid gap-3 sm:grid-cols-3">
                    <div class="rounded-lg border border-white/10 bg-white/[0.02] p-3">
                        <div class="text-[11px] uppercase tracking-wider text-gray-400">Visitas</div>
                        <div class="mt-1 text-2xl font-bold text-white">{{ $fmt($totals['views_total']) }}</div>
                        <div class="mt-0.5 text-[11px] text-gray-500">Desde 29/11/2026</div>
                    </div>
                    <div class="rounded-lg border border-white/10 bg-white/[0.02] p-3">
                        <div class="text-[11px] uppercase tracking-wider text-gray-400">Reproducciones</div>
                        <div class="mt-1 text-2xl font-bold text-white">{{ $fmt($totals['plays_total']) }}</div>
                        <div class="mt-0.5 text-[11px] text-gray-500">Desde {{ $sinceLabel }}</div>
                    </div>
                    <div class="rounded-lg border border-white/10 bg-white/[0.02] p-3">
                        <div class="text-[11px] uppercase tracking-wider text-gray-400">Solicitudes de descarga</div>
                        <div class="mt-1 text-2xl font-bold text-white">{{ $fmt($totals['downloads_total']) }}</div>
                        <div class="mt-0.5 text-[11px] text-gray-500">Desde 29/11/2026</div>
                    </div>
                </div>
            </div>
        </section>

        {{-- Significado --}}
        <section class="rounded-2xl border border-white/5 bg-[#101012] p-5 shadow-xl text-xs text-gray-400 space-y-1.5">
            <h2 class="text-sm font-semibold text-white mb-2">Cómo interpretar las cifras</h2>
            <p><strong class="text-gray-200">Visita:</strong> cada apertura de la ficha pública del episodio. No equivale a una persona única.</p>
            <p><strong class="text-gray-200">Reproducción:</strong> reproducción iniciada en la ficha (una por sesión cada 30 minutos; pausas y reanudaciones no cuentan). No significa escucha completa.</p>
            <p><strong class="text-gray-200">Solicitud de descarga:</strong> clic en «Descargar MP3» con enlace generado. No confirma que la descarga terminara. Solo existe en episodios con descarga pública habilitada.</p>
            <p><strong class="text-gray-200">Acceso en Archive.org:</strong> interacción registrada con la colección del programa en Archive.org (reproducción o descarga de cualquier episodio), con un máximo de un acceso por IP al día. Es un total por programa, no por episodio individual.</p>
            <p>Solo se cuentan episodios aprobados y publicados (actualmente {{ $publicEpisodesCount }} en esta selección). No se guardan IP, usuarios ni datos personales.</p>
        </section>

        {{-- Interés en Archive.org (por programa) --}}
        @if ($archiveStats->isNotEmpty())
            <section class="rounded-2xl border border-white/5 bg-[#101012] shadow-xl overflow-hidden">
                <div class="p-5 pb-3">
                    <h2 class="text-sm font-semibold text-white">Interés en Archive.org <span class="text-gray-400 font-normal">(por programa)</span></h2>
                    <p class="mt-1 max-w-4xl text-xs text-gray-400">
                        Accesos registrados en Archive.org para la colección completa de cada programa (todos los episodios).
                        Un acceso se cuenta cuando un oyente reproduce o descarga cualquier archivo del programa, con un máximo de uno por IP al día.
                        Este dato es independiente de las visitas y reproducciones en la web de Seven Rock Radio.
                    </p>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-white/10 text-left text-sm">
                        <thead class="bg-white/[0.02] text-xs font-semibold text-zinc-400">
                            <tr>
                                <th class="px-4 py-3">Programa</th>
                                <th class="px-4 py-3 text-right">Accesos en Archive.org</th>
                                <th class="px-4 py-3 text-right">Última sincronización</th>
                                <th class="px-4 py-3 text-right">Colección</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-white/5">
                            @foreach ($archiveStats as $archive)
                                @php
                                    $hasData = $archive->stats_updated_at !== null || ($archive->vistas_archive ?? 0) > 0;
                                @endphp
                                <tr class="align-middle transition hover:bg-white/[0.02]">
                                    <td class="px-4 py-3 text-xs text-zinc-200">{{ $archive->nombre }}</td>
                                    <td class="px-4 py-3 text-right text-xs {{ $hasData ? 'text-zinc-100' : 'text-zinc-500' }}">
                                        @if ($hasData)
                                            {{ number_format((int) $archive->vistas_archive, 0, ',', '.') }}
                                        @else
                                            Sin datos
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right text-xs text-zinc-400">
                                        @if ($archive->stats_updated_at)
                                            {{ $archive->stats_updated_at->format('d/m/Y H:i') }}
                                        @else
                                            <span class="text-zinc-500">—</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right text-xs">
                                        <a href="https://archive.org/details/{{ $archive->archive_identifier }}" target="_blank" rel="noopener" class="text-[#c32720] hover:underline">Ver en Archive.org</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        {{-- Tabla por episodio --}}
        <section class="rounded-2xl border border-white/5 bg-[#101012] shadow-xl overflow-hidden">
            @if ($rows->total() === 0)
                <div class="p-8 text-center">
                    <h2 class="text-sm font-semibold text-white">Todavía no hay datos de interés para esta selección</h2>
                    <p class="mx-auto mt-2 max-w-xl text-xs text-gray-400">
                        Las métricas se registran cuando el público abre la ficha pública de un episodio aprobado, inicia su reproducción o solicita la descarga.
                        @if ($publicEpisodesCount === 0)
                            Ahora mismo no hay episodios publicados en esta selección.
                        @endif
                        Marca «Incluir episodios sin actividad registrada» para ver todos los episodios.
                    </p>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-white/10 text-left text-sm">
                        <thead class="bg-white/[0.02] text-xs font-semibold text-zinc-400">
                            <tr>
                                <th class="px-4 py-3" rowspan="2">Programa</th>
                                <th class="px-4 py-3" rowspan="2">N.º</th>
                                <th class="px-4 py-3" rowspan="2">Título</th>
                                <th class="px-4 py-3" rowspan="2">Emisión</th>
                                <th class="px-4 py-3 text-center border-l border-white/10" colspan="3">Período</th>
                                <th class="px-4 py-3 text-center border-l border-white/10" colspan="3">Acumulado</th>
                                <th class="px-4 py-3 text-right" rowspan="2">Ficha</th>
                            </tr>
                            <tr>
                                <th class="px-4 py-2 text-right border-l border-white/10">Visitas</th>
                                <th class="px-4 py-2 text-right">Reprod.</th>
                                <th class="px-4 py-2 text-right">Descargas</th>
                                <th class="px-4 py-2 text-right border-l border-white/10">Visitas</th>
                                <th class="px-4 py-2 text-right">Reprod.</th>
                                <th class="px-4 py-2 text-right">Descargas</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-white/5">
                            @foreach ($rows as $row)
                                <tr class="align-middle transition hover:bg-white/[0.02]">
                                    <td class="px-4 py-3 text-xs text-zinc-200">{{ $row['program'] }}</td>
                                    <td class="px-4 py-3 text-xs text-zinc-200">{{ $row['number'] ?? '—' }}</td>
                                    <td class="px-4 py-3 text-xs text-zinc-100">{{ $row['title'] !== '' ? $row['title'] : '—' }}</td>
                                    <td class="px-4 py-3 text-xs text-zinc-400">{{ $row['emission'] ? $row['emission']->format('d/m/Y') : '—' }}</td>
                                    <td class="px-4 py-3 text-right text-xs text-zinc-100 border-l border-white/10">{{ $fmt($row['views_period']) }}</td>
                                    <td class="px-4 py-3 text-right text-xs text-zinc-100">{{ $fmt($row['plays_period']) }}</td>
                                    <td class="px-4 py-3 text-right text-xs text-zinc-100">{{ $fmt($row['downloads_period']) }}</td>
                                    <td class="px-4 py-3 text-right text-xs text-zinc-300 border-l border-white/10">{{ $fmt($row['views_total']) }}</td>
                                    <td class="px-4 py-3 text-right text-xs text-zinc-300">{{ $fmt($row['plays_total']) }}</td>
                                    <td class="px-4 py-3 text-right text-xs text-zinc-300">{{ $fmt($row['downloads_total']) }}</td>
                                    <td class="px-4 py-3 text-right text-xs">
                                        @if ($row['public_url'])
                                            <a href="{{ $row['public_url'] }}" target="_blank" rel="noopener" class="text-[#c32720] hover:underline">Ver ficha</a>
                                        @else
                                            <span class="text-zinc-500">No publicada</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($rows->hasPages())
                    <div class="border-t border-white/10 p-4">
                        {{ $rows->links() }}
                    </div>
                @endif
            @endif
        </section>
    </div>
</x-layouts.admin>

