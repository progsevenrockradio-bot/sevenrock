<x-layouts.admin title="Supervisor Editorial - {{ $themeSettings->site_name ?? 'Seven Rock Radio' }}">
    <div class="space-y-6 font-sans text-base-content">
        <header class="flex flex-col gap-4 border-b border-base-300 pb-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-base-content/60">
                    Supervisión Editorial Pasiva (Solo Lectura sobre Posts)
                </p>
                <h1 class="text-2xl font-bold tracking-tight text-base-content">
                    Supervisor Editorial Periódico
                </h1>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <form method="POST" action="{{ route('admin.editorial-supervisor.toggle') }}">
                    @csrf
                    <x-button type="submit" variant="{{ $state->enabled ? 'outline' : 'primary' }}" size="sm">
                        {{ $state->enabled ? 'Pausar supervisor' : 'Activar supervisor' }}
                    </x-button>
                </form>

                <form method="POST" action="{{ route('admin.editorial-supervisor.run') }}">
                    @csrf
                    <x-button type="submit" variant="primary" size="sm">
                        Ejecutar ronda ahora
                    </x-button>
                </form>
            </div>
        </header>

        @if (session('status'))
            <div class="rounded-[var(--radius-box)] border border-success/40 bg-success/10 px-4 py-3 text-sm text-success">
                {{ session('status') }}
            </div>
        @endif

        @if (! $configEnabled)
            <div class="rounded-[var(--radius-box)] border border-warning/40 bg-warning/10 px-4 py-3 text-sm text-warning">
                Interruptor de entorno inactivo (<code>EDITORIAL_SUPERVISOR_ENABLED=false</code>). Las rondas automáticas permanecerán detenidas.
            </div>
        @endif

        <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4">
                <div class="text-xs uppercase tracking-wider text-base-content/60">Última ejecución</div>
                <div class="mt-1 text-lg font-semibold text-base-content">
                    {{ $state->last_run_finished_at ? $state->last_run_finished_at->format('d/m/Y H:i') : 'Sin ejecuciones' }}
                </div>
                <div class="mt-1 text-xs text-base-content/70">
                    Estado: {{ $state->last_run_status ?? 'pendiente' }} · Revisados: {{ (int) ($state->last_run_summary['reviewed_count'] ?? 0) }}
                </div>
            </div>

            <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4">
                <div class="text-xs uppercase tracking-wider text-base-content/60">Abiertas / Revisadas</div>
                <div class="mt-1 text-lg font-semibold text-base-content">
                    {{ $counts['open'] }} abiertas · {{ $counts['reviewed'] }} revisadas
                </div>
                <div class="mt-1 text-xs text-base-content/70">
                    {{ $counts['resolved'] }} resueltas por nueva versión · {{ $counts['dismissed'] }} descartadas
                </div>
            </div>

            <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4">
                <div class="text-xs uppercase tracking-wider text-base-content/60">Cupo diario</div>
                <div class="mt-1 text-lg font-semibold text-base-content">
                    {{ $state->daily_date?->toDateString() === now()->toDateString() ? $state->daily_reviewed_count : 0 }} / {{ config('services.editorial_supervisor.daily_limit', 100) }}
                </div>
                <div class="mt-1 text-xs text-base-content/70">
                    Máx. {{ config('services.editorial_supervisor.max_per_round', 20) }} artículos por ronda
                </div>
            </div>

            <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4">
                <div class="text-xs uppercase tracking-wider text-base-content/60">Checkpoint</div>
                <div class="mt-1 text-sm font-semibold text-base-content">
                    {{ $state->checkpoint_updated_at ? $state->checkpoint_updated_at->format('d/m/Y H:i:s') : 'Ventana inicial 48h' }}
                </div>
                <div class="mt-1 text-xs text-base-content/70">
                    Post ID: {{ $state->checkpoint_post_id ?: 'N/A' }}
                </div>
            </div>
        </section>

        <form method="GET" action="{{ route('admin.editorial-supervisor.index') }}" class="flex flex-wrap items-end gap-3 rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4">
            <div>
                <label class="block text-xs font-medium text-base-content/70">Estado</label>
                <select name="status" class="mt-1 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 py-1.5 text-sm text-base-content">
                    <option value="open" @selected($filters['status'] === 'open')>Abiertas</option>
                    <option value="reviewed" @selected($filters['status'] === 'reviewed')>Revisadas</option>
                    <option value="resolved_by_new_version" @selected($filters['status'] === 'resolved_by_new_version')>Resueltas por nueva versión</option>
                    <option value="dismissed" @selected($filters['status'] === 'dismissed')>Descartadas</option>
                    <option value="all" @selected($filters['status'] === 'all')>Todas</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-medium text-base-content/70">Severidad</label>
                <select name="severity" class="mt-1 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 py-1.5 text-sm text-base-content">
                    <option value="">Todas</option>
                    <option value="confirmed_defect" @selected($filters['severity'] === 'confirmed_defect')>Defecto comprobado</option>
                    <option value="needs_review" @selected($filters['severity'] === 'needs_review')>Requiere revisión</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-medium text-base-content/70">Idioma</label>
                <select name="language" class="mt-1 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 py-1.5 text-sm text-base-content">
                    <option value="">Todos</option>
                    <option value="es" @selected($filters['language'] === 'es')>ES</option>
                    <option value="en" @selected($filters['language'] === 'en')>EN</option>
                    <option value="both" @selected($filters['language'] === 'both')>Ambos</option>
                </select>
            </div>

            <x-button type="submit" variant="outline" size="sm">Filtrar</x-button>
        </form>

        <section class="space-y-4">
            @forelse ($groupedFindings as $postId => $postFindings)
                @php
                    $post = $postFindings->first()?->post;
                @endphp
                <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4 space-y-3">
                    <div class="flex flex-col gap-2 border-b border-base-300 pb-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 class="text-base font-semibold text-base-content">
                                Post #{{ $postId }} — {{ $post?->title ?? 'Artículo eliminado' }}
                            </h2>
                            <p class="text-xs text-base-content/70">
                                Estado editorial: {{ $post?->status ?? 'N/A' }} ·
                                Última modificación: {{ $post?->updated_at?->format('d/m/Y H:i') ?? 'N/A' }}
                            </p>
                        </div>
                        @if ($post)
                            <a href="{{ route('admin.posts.edit', $post) }}" class="text-xs font-medium text-primary underline">
                                Abrir edición del artículo
                            </a>
                        @endif
                    </div>

                    <div class="space-y-3">
                        @foreach ($postFindings as $finding)
                            <div class="rounded-[var(--radius-field)] border border-base-300 bg-base-100 p-3 space-y-2">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex flex-wrap items-center gap-2 text-xs">
                                        <span class="rounded px-2 py-0.5 font-semibold {{ $finding->severity === 'confirmed_defect' ? 'bg-error/15 text-error' : 'bg-warning/15 text-warning' }}">
                                            {{ $finding->severity === 'confirmed_defect' ? 'Defecto comprobado' : 'Requiere revisión' }}
                                        </span>
                                        <span class="rounded bg-base-200 px-2 py-0.5 font-mono text-base-content/80">
                                            {{ strtoupper($finding->language) }} · {{ $finding->reason_code }}
                                        </span>
                                        <span class="text-base-content/60">
                                            Detectada: {{ $finding->detected_at?->format('d/m/Y H:i') }} · Versión: {{ \Illuminate\Support\Str::limit($finding->content_fingerprint, 10, '') }}
                                        </span>
                                    </div>
                                    <span class="text-xs font-medium text-base-content/70">
                                        Estado: {{ $finding->status }}
                                    </span>
                                </div>

                                <p class="text-sm font-medium text-base-content">{{ $finding->title }}</p>

                                @if ($finding->evidence)
                                    <p class="rounded bg-base-200 px-3 py-2 font-mono text-xs text-base-content/80">
                                        {{ $finding->evidence }}
                                    </p>
                                @endif

                                @if ($finding->private_suggestion)
                                    <p class="text-xs text-base-content/70">
                                        <strong>Sugerencia privada:</strong> {{ $finding->private_suggestion }}
                                    </p>
                                @endif

                                <form method="POST" action="{{ route('admin.editorial-supervisor.findings.review', $finding) }}" class="flex flex-col gap-2 pt-2 sm:flex-row sm:items-center">
                                    @csrf
                                    <select name="status" class="rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-2.5 py-1 text-xs text-base-content">
                                        <option value="reviewed" @selected($finding->status === 'reviewed')>Marcar revisada</option>
                                        <option value="dismissed" @selected($finding->status === 'dismissed')>Descartar</option>
                                        <option value="open" @selected($finding->status === 'open')>Reabrir</option>
                                    </select>
                                    <input type="text" name="review_note" value="{{ $finding->review_note }}" placeholder="Nota interna de revisión (no altera el Post)" class="flex-1 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-2.5 py-1 text-xs text-base-content" />
                                    <x-button type="submit" variant="outline" size="xs">Guardar seguimiento</x-button>
                                </form>
                            </div>
                        @endforeach
                    </div>
                </div>
            @empty
                <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-6 text-center text-sm text-base-content/70">
                    No hay incidencias registradas para los filtros seleccionados.
                </div>
            @endforelse

            <div>
                {{ $findings->links() }}
            </div>
        </section>

        <section class="rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-4">
            <h2 class="text-sm font-semibold text-base-content mb-3">Historial reciente de ejecuciones</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs text-base-content/80">
                    <thead>
                        <tr class="border-b border-base-300 text-base-content/60">
                            <th class="py-2 pr-3">ID</th>
                            <th class="py-2 pr-3">Inicio</th>
                            <th class="py-2 pr-3">Estado</th>
                            <th class="py-2 pr-3">Revisados</th>
                            <th class="py-2 pr-3">Incidencias</th>
                            <th class="py-2 pr-3">Omitidos</th>
                            <th class="py-2">Errores</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentRuns as $run)
                            <tr class="border-b border-base-300/60">
                                <td class="py-2 pr-3">#{{ $run->id }}</td>
                                <td class="py-2 pr-3">{{ $run->started_at?->format('d/m/Y H:i:s') }}</td>
                                <td class="py-2 pr-3">{{ $run->status }}</td>
                                <td class="py-2 pr-3">{{ $run->reviewed_count }}</td>
                                <td class="py-2 pr-3">{{ $run->findings_created_count }}</td>
                                <td class="py-2 pr-3">{{ $run->skipped_unchanged_count }}</td>
                                <td class="py-2">{{ $run->errors_count }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="py-3 text-center text-base-content/60">Aún no hay rondas registradas.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-layouts.admin>
