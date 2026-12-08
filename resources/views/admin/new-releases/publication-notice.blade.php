<x-layouts.admin width="reading" title="Vista previa del aviso al promotor">
    <h1 class="text-2xl font-semibold">Correo de publicación — vista previa</h1>
    <p>Para: <strong>{{ $recipient ?: 'Sin destinatario verificado: envío bloqueado' }}</strong></p>
    <p>Desde: {{ $sender }}</p>
    <p>Esta pantalla no envía correos. El mensaje se enviará cuando el lanzamiento esté publicado y los avisos estén activos.</p>
    <p><a class="text-primary underline" href="{{ route('admin.new-releases.edit', $newRelease) }}">Volver al lanzamiento</a></p>
    <iframe title="Contenido del correo al promotor" sandbox srcdoc="{{ $mailHtml }}" class="w-full h-[75vh]"></iframe>
</x-layouts.admin>
