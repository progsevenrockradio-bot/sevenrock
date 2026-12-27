<x-layouts.admin title="Material para radio">
<div class="mx-auto max-w-7xl px-4 py-6 text-base-content space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold">Material para radio</h1>
            <p class="text-sm text-base-content/70">Inventario histórico y actual de MP3, carpetas de prensa, enlaces de escucha y contactos verificados.</p>
        </div>
        <a href="{{ route('admin.radio-materials.export', request()->query()) }}" class="rounded-lg bg-primary px-4 py-2 text-xs font-semibold text-primary-content">
            Exportar CSV
        </a>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-success/40 bg-success/10 px-4 py-3 text-sm text-success">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="rounded-lg border border-error/40 bg-error/10 px-4 py-3 text-sm text-error">{{ session('error') }}</div>
    @endif

    <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 text-xs">
        <div class="rounded-lg border border-base-300 bg-base-200 p-3">
            <div class="text-base-content/60">Total inventario</div>
            <div class="text-lg font-bold">{{ $counts['total'] }}</div>
        </div>
        <div class="rounded-lg border border-base-300 bg-base-200 p-3">
            <div class="text-base-content/60">MP3 disponible</div>
            <div class="text-lg font-bold text-success">{{ $counts['mp3_available'] }}</div>
        </div>
        <div class="rounded-lg border border-base-300 bg-base-200 p-3">
            <div class="text-base-content/60">Carpeta pendiente</div>
            <div class="text-lg font-bold text-warning">{{ $counts['folder_pending'] }}</div>
        </div>
        <div class="rounded-lg border border-base-300 bg-base-200 p-3">
            <div class="text-base-content/60">Solo escucha (Spotify/YT)</div>
            <div class="text-lg font-bold">{{ $counts['listening'] }}</div>
        </div>
        <div class="rounded-lg border border-base-300 bg-base-200 p-3">
            <div class="text-base-content/60">Spam / Papelera</div>
            <div class="text-lg font-bold text-error">{{ $counts['spam_trash'] }}</div>
        </div>
    </div>

    <form method="GET" action="{{ route('admin.radio-materials.index') }}" class="grid grid-cols-1 sm:grid-cols-5 gap-3 rounded-lg border border-base-300 bg-base-200 p-4 text-xs">
        <input type="text" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Buscar banda, disco, correo..." class="rounded border border-base-300 bg-base-100 px-3 py-2 text-base-content">
        <select name="status" class="rounded border border-base-300 bg-base-100 px-3 py-2 text-base-content">
            <option value="">Todos los estados</option>
            <option value="mp3_available" @selected(($filters['status'] ?? '') === 'mp3_available')>MP3 disponible</option>
            <option value="folder_pending" @selected(($filters['status'] ?? '') === 'folder_pending')>Carpeta pendiente</option>
            <option value="listening_link" @selected(($filters['status'] ?? '') === 'listening_link')>Enlace de escucha</option>
            <option value="expired_link" @selected(($filters['status'] ?? '') === 'expired_link')>Enlace caducado</option>
            <option value="insufficient_material" @selected(($filters['status'] ?? '') === 'insufficient_material')>Material insuficiente</option>
        </select>
        <select name="scope" class="rounded border border-base-300 bg-base-100 px-3 py-2 text-base-content">
            <option value="">Recibidos / Archivados / Spam</option>
            <option value="inbox_archive" @selected(($filters['scope'] ?? '') === 'inbox_archive')>Recibidos y Archivados</option>
            <option value="spam_trash" @selected(($filters['scope'] ?? '') === 'spam_trash')>Spam / Papelera (revisión)</option>
        </select>
        <select name="mailbox" class="rounded border border-base-300 bg-base-100 px-3 py-2 text-base-content">
            <option value="">Ambos buzones</option>
            <option value="press.sevenrockradio@gmail.com" @selected(($filters['mailbox'] ?? '') === 'press.sevenrockradio@gmail.com')>press.sevenrockradio@gmail.com</option>
            <option value="sevenrockradio@gmail.com" @selected(($filters['mailbox'] ?? '') === 'sevenrockradio@gmail.com')>sevenrockradio@gmail.com</option>
        </select>
        <button type="submit" class="rounded bg-primary px-4 py-2 font-semibold text-primary-content">Filtrar</button>
    </form>

    <div class="overflow-x-auto rounded-lg border border-base-300 bg-base-200">
        <table class="w-full text-left text-xs">
            <thead class="border-b border-base-300 bg-base-300/40 uppercase text-base-content/70">
                <tr>
                    <th class="px-3 py-2">Banda / Pieza</th>
                    <th class="px-3 py-2">Contacto verificado</th>
                    <th class="px-3 py-2">Buzón / Fecha</th>
                    <th class="px-3 py-2">Estado / Formato</th>
                    <th class="px-3 py-2">Noticia / Permiso</th>
                    <th class="px-3 py-2">Acciones</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-base-300">
                @forelse ($items as $item)
                    <tr>
                        <td class="px-3 py-2 align-top">
                            <div class="font-semibold">{{ $item->artist_name ?: 'Sin banda' }}</div>
                            <div class="text-base-content/70">{{ $item->release_title ?: $item->subject }}</div>
                            @if ($item->folder_scope === 'spam_trash')
                                <span class="text-error font-semibold">[Spam/Papelera]</span>
                            @endif
                        </td>
                        <td class="px-3 py-2 align-top">
                            <div>{{ $item->verified_contact_email ?: 'Sin contacto humano' }}</div>
                            @if ($item->is_technical_sender)
                                <div class="text-warning">Remitente técnico: {{ $item->sender_email }}</div>
                            @endif
                        </td>
                        <td class="px-3 py-2 align-top">
                            <div>{{ implode(', ', $item->mailboxes ?? []) }}</div>
                            <div class="text-base-content/60">{{ $item->received_at?->format('d/m/Y H:i') }}</div>
                        </td>
                        <td class="px-3 py-2 align-top">
                            <div class="font-semibold">{{ $item->material_status }}</div>
                            <div class="text-base-content/70">Formato: {{ $item->file_format ?: '—' }}</div>
                            @if (!empty($item->public_links))
                                <div class="text-base-content/60">Escucha: {{ count($item->public_links) }}</div>
                            @endif
                        </td>
                        <td class="px-3 py-2 align-top">
                            <div>Noticia: {{ $item->post_id ? '#' . $item->post_id : '—' }}</div>
                            <div>Permiso: {{ $item->broadcast_permission }}</div>
                            <div>Radio: {{ $item->selected_for_radio ? 'Seleccionada' : 'No seleccionada' }}</div>
                        </td>
                        <td class="px-3 py-2 align-top space-y-1">
                            <form method="POST" action="{{ route('admin.radio-materials.select', $item) }}">
                                @csrf
                                <input type="hidden" name="selected" value="{{ $item->selected_for_radio ? '0' : '1' }}">
                                <button type="submit" class="rounded border border-base-300 bg-base-100 px-2 py-1 text-xs">
                                    {{ $item->selected_for_radio ? 'Quitar selección' : 'Seleccionar radio' }}
                                </button>
                            </form>
                            @if ($item->selected_for_radio && $item->selection_notice_status !== 'sent')
                                <form method="POST" action="{{ route('admin.radio-materials.send-selection-notice', $item) }}">
                                    @csrf
                                    <button type="submit" class="rounded bg-primary px-2 py-1 text-xs text-primary-content">Enviar aviso selección</button>
                                </form>
                            @endif
                            @if ($item->missing_request_status === 'none' && $item->material_status !== 'mp3_available')
                                <form method="POST" action="{{ route('admin.radio-materials.request-missing', $item) }}">
                                    @csrf
                                    <button type="submit" class="rounded border border-warning/50 bg-warning/10 px-2 py-1 text-xs text-warning">Solicitar faltante</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-3 py-6 text-center text-base-content/60">No hay registros en el inventario con los filtros actuales.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $items->links() }}</div>
</div>
</x-layouts.admin>