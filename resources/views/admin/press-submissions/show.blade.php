<x-layouts.admin title="Revisar envío de prensa">
    @php($payload = $submission->payload)
    <a href="{{ route('admin.press-submissions.index') }}" class="underline underline-offset-4">Volver a envíos de prensa</a>
    <h1 class="mt-5 font-display text-3xl uppercase">{{ $submission->artist }} — {{ $submission->title }}</h1>
    @if($errors->any())<p role="alert" class="mt-5 text-error">{{ $errors->first() }}</p>@endif
    <dl class="mt-6 grid gap-5 sm:grid-cols-2">
        <div><dt class="text-sm text-base-content/70">Contacto</dt><dd>{{ $payload['contact_name'] }} · {{ $payload['email'] }}<br>{{ $payload['organization'] ?? '' }}</dd></div>
        <div><dt class="text-sm text-base-content/70">Referencia y estado</dt><dd class="break-all">{{ $submission->id }}<br>{{ $submission->status }} · Correo {{ $submission->email_verified_at ? 'confirmado' : 'sin confirmar' }}</dd></div>
        <div><dt class="text-sm text-base-content/70">Lanzamiento declarado</dt><dd>{{ $payload['released_at'] ?? 'Sin fecha confirmada' }} · {{ $payload['release_type'] ?? 'No indicado' }}</dd></div>
        <div><dt class="text-sm text-base-content/70">Embargo declarado</dt><dd>{{ $payload['embargo'] ?? 'Sin embargo declarado' }}</dd></div>
    </dl>
    <section class="mt-8 max-w-[80ch] border-t border-base-300 pt-6"><h2 class="text-xl font-semibold">Original recibido · material privado</h2><p class="mt-4 whitespace-pre-wrap break-words leading-relaxed">{{ $payload['body'] }}</p></section>
    @foreach(['public_links' => 'Enlaces públicos declarados', 'private_links' => 'Enlaces privados de prensa', 'original_publication' => 'Publicación que se corrige', 'image_credit' => 'Créditos de las imágenes'] as $key => $label)
        @if(!empty($payload[$key]))<section class="mt-6"><h2 class="font-semibold">{{ $label }}</h2><p class="mt-2 whitespace-pre-wrap break-all">{{ $payload[$key] }}</p></section>@endif
    @endforeach
    <section class="mt-8 border-t border-base-300 pt-6"><h2 class="text-xl font-semibold">Archivos privados en R2</h2>
        <ul class="mt-4 space-y-3">@forelse($submission->files as $index => $file)<li><a href="{{ route('admin.press-submissions.download', [$submission, $index]) }}" class="underline underline-offset-4">Descargar {{ $file['name'] }}</a> · {{ $file['size'] < 1024 ? $file['size'] . ' B (menos de 1 KB)' : number_format($file['size'] / 1024) . ' KB' }}</li>@empty<li>No se adjuntaron archivos. El texto y el inventario están guardados en R2.</li>@endforelse</ul>
    </section>
    <div class="mt-8 border-t border-base-300 pt-6">
        @if($submission->target)
            <x-button :href="route($submission->target instanceof \App\Models\NewRelease ? 'admin.new-releases.edit' : 'admin.posts.edit', $submission->target)">Abrir borrador editorial</x-button>
        @elseif($submission->kind !== 'correction')
            <p class="mb-4 max-w-[75ch] text-sm text-base-content/75">Se creará un borrador con el texto depurado. Revisa la redacción, hechos, fechas, permisos e imágenes en el editor habitual antes de publicarlo. No se envía ni publica nada con este botón.</p>
            <form method="POST" action="{{ route('admin.press-submissions.draft', $submission) }}">@csrf<x-button type="submit">Preparar borrador para revisión</x-button></form>
        @else
            <p>Rectificación: revisa la publicación original y corrige sus datos. No crees una noticia duplicada.</p>
        @endif
        @if(!empty($payload['embargo']) && $submission->status !== 'embargo_cleared')
            <form method="POST" action="{{ route('admin.press-submissions.embargo-cleared', $submission) }}" class="mt-5">@csrf<x-button type="submit" appearance="outline">Confirmar embargo resuelto para el aviso</x-button></form>
        @endif
        <p class="mt-5 text-sm text-base-content/75">Avisos: {{ config('press_submissions.notifications_enabled') ? 'activos' : 'desactivados' }} · Estado: {{ $submission->mail_state ?? 'sin envío' }}. Los resultados SMTP ambiguos requieren revisión; no se reenvían automáticamente.</p>
    </div>
</x-layouts.admin>
