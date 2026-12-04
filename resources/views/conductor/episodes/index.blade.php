<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mis Entregas · Portal de Conductores · Seven Rock Radio</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-[#151515] text-[#dcdcdc] font-sans">
    <header class="border-b border-[#2b2b2b] bg-[#081a24] px-6 py-4">
        <div class="mx-auto flex max-w-5xl items-center justify-between gap-4">
            <div>
                <p class="text-[11px] uppercase tracking-[.22em] text-[#c32720]">Seven Rock Radio · Portal de Conductores</p>
                <h1 class="font-display text-xl uppercase tracking-[.12em] text-[#dcdcdc]">Entregas de Episodios</h1>
            </div>
            <div class="flex items-center gap-3">
                <span class="text-xs text-[#9a9a9a]">{{ $conductor->name }}</span>
                <a href="{{ route('conductor.episodes.deliveries.index') }}" class="lucille-button text-xs">Entregas y emisiones</a>
                <a href="{{ route('conductor.episodes.create') }}" class="lucille-button-solid text-xs">+ Nueva Entrega</a>
                <form action="{{ route('conductor.logout') }}" method="POST">
                    @csrf
                    <button type="submit" class="lucille-button text-xs">Salir</button>
                </form>
            </div>
        </div>
    </header>

    <main class="mx-auto max-w-5xl space-y-8 p-6">
        @if (session('status'))
            <div class="border border-emerald-500/40 bg-emerald-500/10 p-4 text-sm text-emerald-200">
                {{ session('status') }}
            </div>
        @endif

        <section class="border border-[#2b2b2b] bg-[#101012]" x-data="{ guideOpen: false }">
            <button
                type="button"
                @click="guideOpen = !guideOpen"
                :aria-expanded="guideOpen.toString()"
                aria-controls="conductor-delivery-guide"
                class="flex w-full items-center justify-between gap-4 px-6 py-4 text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-lucille-accent"
            >
                <div>
                    <span class="block text-[11px] uppercase tracking-[.22em] text-[#c32720]">Guía rápida</span>
                    <span class="font-display text-base uppercase tracking-[.12em] text-[#dcdcdc]">Cómo entregar tu programa</span>
                </div>
                <svg
                    class="h-5 w-5 shrink-0 text-[#9a9a9a] transition-transform duration-200"
                    :class="guideOpen ? 'rotate-180 text-[#c32720]' : ''"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                >
                    <polyline points="6 9 12 15 18 9"></polyline>
                </svg>
            </button>

            <div
                id="conductor-delivery-guide"
                x-show="guideOpen"
                x-cloak
                x-transition
                class="border-t border-[#242424] px-6 py-5 text-sm leading-relaxed text-[#b0b0b0] space-y-4"
            >
                <ol class="space-y-3">
                    <li>
                        <strong class="text-white">1. Completa los datos.</strong>
                        Pulsa «Nueva entrega» o «Entregar episodio», revisa el número y la fecha de emisión y completa la información solicitada.
                    </li>
                    <li>
                        <strong class="text-white">2. Selecciona el MP3.</strong>
                        Espera a que termine la subida antes de enviar la entrega. Respeta el plazo indicado para tu programa.
                    </li>
                    <li>
                        <strong class="text-white">3. Guarda o envía.</strong>
                        «Guardar borrador» conserva tu avance sin avisar al equipo. «Enviar a revisión editorial» entrega el episodio para su revisión.
                    </li>
                    <li>
                        <strong class="text-white">4. Consulta el estado.</strong>
                        Desde el historial puedes continuar un borrador, abrir «Ver estado» y atender las observaciones del equipo.
                    </li>
                </ol>

                <p class="border-l-2 border-[#c32720] bg-[#151515] px-4 py-3 text-xs font-semibold text-[#dcdcdc]">
                    Enviar a revisión no significa que el episodio esté aprobado ni programado para emisión.
                </p>
            </div>
        </section>

        {{-- Avisos privados en Telegram (@SevenRock_Bot) --}}
        @php
            $tgSessionData = session('telegram_link_token_data');
            $isTgLinked = isset($telegramLink) && $telegramLink && $telegramLink->isLinked();
        @endphp
        <section class="border border-[#2b2b2b] bg-[#101012] p-6" aria-labelledby="conductor-telegram-heading">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <p class="text-[11px] uppercase tracking-[.22em] text-[#c32720]">Notificaciones privadas</p>
                    <h2 id="conductor-telegram-heading" class="font-display text-lg uppercase tracking-[.12em] text-[#dcdcdc]">
                        Avisos por Telegram ({{ '@' . ($telegramBotUsername ?? 'SevenRock_Bot') }})
                    </h2>
                    <p class="mt-1 text-xs text-[#9a9a9a]">
                        Recibe únicamente avisos de transición confirmada sobre tus episodios (recepción, audio definitivo listo y publicación pública).
                    </p>
                </div>

                @if ($isTgLinked)
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded border border-emerald-500/40 bg-emerald-500/10 px-3 py-1 text-xs text-emerald-200">
                            Vinculado{{ $telegramLink->telegram_username ? ' (@' . $telegramLink->telegram_username . ')' : '' }}
                        </span>
                        <form action="{{ route('conductor.episodes.telegram.toggle') }}" method="POST">
                            @csrf
                            <input type="hidden" name="enabled" value="{{ $telegramLink->notifications_enabled ? '0' : '1' }}">
                            <button type="submit" class="lucille-button text-xs">
                                {{ $telegramLink->notifications_enabled ? 'Desactivar avisos' : 'Activar avisos' }}
                            </button>
                        </form>
                        <form action="{{ route('conductor.episodes.telegram.unlink') }}" method="POST">
                            @csrf
                            <button type="submit" class="lucille-button text-xs">Desvincular</button>
                        </form>
                    </div>
                @else
                    <form action="{{ route('conductor.episodes.telegram.generate-link') }}" method="POST">
                        @csrf
                        <button type="submit" class="lucille-button-solid text-xs">Conectar Telegram</button>
                    </form>
                @endif
            </div>

            @if (!empty($tgSessionData))
                <div class="mt-4 border border-[#2b2b2b] bg-[#151515] p-4 space-y-2 text-xs text-[#dcdcdc]">
                    <p class="font-semibold">Enlace único de vinculación (caduca el {{ $tgSessionData['expires_at'] }}):</p>
                    <div class="flex flex-wrap items-center gap-3">
                        <a href="{{ $tgSessionData['deep_link'] }}" target="_blank" rel="noopener noreferrer" class="lucille-button-solid text-xs">
                            Abrir {{ '@' . ($telegramBotUsername ?? 'SevenRock_Bot') }} en Telegram ↗
                        </a>
                        <code class="rounded bg-black/60 px-2.5 py-1 text-[11px] text-[#f0f0f0] select-all">{{ $tgSessionData['command'] }}</code>
                    </div>
                    <p class="text-[#9a9a9a]">Pulsa «Iniciar» en Telegram después de abrir el enlace para asociar este chat a tu cuenta.</p>
                </div>
            @endif
        </section>

        <section class="border border-[#2b2b2b] bg-[#101012] p-6">
            <h2 class="font-display text-lg uppercase tracking-[.12em] text-[#dcdcdc]">Mis Programas Autorizados</h2>
            <div class="mt-4 grid gap-4 md:grid-cols-2">
                @forelse ($authorizedPrograms as $program)
                    <div class="border border-[#242424] bg-[#151515] p-4 flex items-center justify-between gap-4">
                        <div>
                            <div class="font-display text-base uppercase tracking-[.1em] text-[#dcdcdc]">{{ $program->nombre }}</div>
                            <div class="text-xs text-[#7b7b7b]">{{ $program->dia_transmision }} · {{ substr((string) $program->hora_transmision, 0, 5) }} · {{ $program->genero }}</div>
                        </div>
                        <a href="{{ route('conductor.episodes.create', $program) }}" class="lucille-button text-xs">Entregar episodio</a>
                    </div>
                @empty
                    <p class="text-sm text-[#7b7b7b]">No tienes programas asignados actualmente.</p>
                @endforelse
            </div>
        </section>

        <section class="border border-[#2b2b2b] bg-[#101012] p-6">
            <h2 class="font-display text-lg uppercase tracking-[.12em] text-[#dcdcdc]">Historial de Entregas</h2>
            <div class="mt-4 space-y-3">
                @forelse ($episodes as $ep)
                    @php
                        $states = $ep->operationalStates();
                    @endphp
                    <div class="border border-[#242424] bg-[#151515] p-4 flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <div class="font-display text-sm uppercase tracking-[.1em] text-white">
                                Ep. {{ $ep->numero_episodio }} · {{ $ep->live_title ?: $ep->titulo_programa }}
                            </div>
                            <div class="mt-1 text-xs text-[#9a9a9a]">
                                {{ $ep->masterProgram?->nombre }} · Emisión: {{ optional($ep->fecha_emision)->format('d/m/Y') }} · Versión v{{ (int) ($ep->editorial_version ?: 1) }}
                            </div>
                            <div class="mt-2 text-xs text-amber-300">
                                @if ($ep->editorial_status === 'draft')
                                    <span class="text-sky-300">Borrador guardado (sin enviar a revisión)</span>
                                @elseif ($ep->editorial_status === 'pending_editorial_review')
                                    Recibido, pendiente de revisión editorial
                                @elseif ($ep->editorial_status === 'changes_requested')
                                    Observaciones editoriales pendientes de corrección
                                @elseif ($ep->editorial_status === 'retained_incident')
                                    Retenido para revisión editorial por incidencia
                                @elseif ($ep->editorial_status === 'approved')
                                    <span class="text-emerald-300">Aprobado editorialmente</span>
                                @elseif ($ep->editorial_status === 'cancelled')
                                    <span class="text-[#9a9a9a]">Cancelado (prueba retirada)</span>
                                @endif
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($ep->canConductorShareAndDownload())
                                <a href="{{ route('conductor.episodes.download', $ep) }}" class="lucille-button-solid text-xs" title="Descargar MP3 definitivo">Descargar MP3</a>
                                <a href="{{ $ep->publicShareUrl() }}" target="_blank" rel="noopener" class="lucille-button text-xs" title="Abrir ficha pública">Ficha pública</a>
                            @endif
                            <a href="{{ route('conductor.episodes.show', $ep) }}" class="lucille-button text-xs">Ver estado</a>
                            @if (! $ep->isCancelled() && ! $ep->isApproved() && ! $ep->isDelivered())
                                <a href="{{ route('conductor.episodes.edit', $ep) }}" class="lucille-button text-xs">{{ $ep->editorial_status === 'draft' ? 'Continuar borrador' : 'Modificar' }}</a>
                            @endif
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-[#7b7b7b]">Todavía no has enviado episodios.</p>
                @endforelse
            </div>
        </section>
    </main>
</body>
</html>

