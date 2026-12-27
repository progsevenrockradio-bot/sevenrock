<x-layouts.site
    :title="'Completar lanzamiento - ' . $release->title"
    description="Formulario privado para completar datos y materiales pendientes de tu lanzamiento en Seven Rock Radio."
>
    <section class="py-12 bg-base-100">
        <div class="mx-auto max-w-2xl px-4 sm:px-6 space-y-6">
            <div class="rounded-[var(--radius-box)] border border-base-300 bg-base-200/70 p-6 space-y-2">
                <div class="text-xs uppercase tracking-widest text-primary font-semibold">
                    Solicitud privada · Ref. {{ $dataRequest->request_code }}
                </div>
                <h1 class="font-display text-2xl sm:text-3xl uppercase tracking-wider text-base-content">
                    {{ $release->title }}
                </h1>
                <p class="text-sm text-base-content/75">
                    Artista: <strong class="text-base-content">{{ $release->artist_name }}</strong>
                    @if ($dataRequest->expires_at)
                        · Enlace válido hasta {{ $dataRequest->expires_at->timezone(config('app.timezone', 'Europe/Madrid'))->format('d/m/Y H:i') }}
                    @endif
                </p>
            </div>

            @if (session('status'))
                <div class="rounded-[var(--radius-box)] border border-success/35 bg-success/10 px-4 py-3 text-sm text-success">
                    {{ session('status') }}
                </div>
            @endif

            @if ($errors->any())
                <div class="rounded-[var(--radius-box)] border border-error/35 bg-error/10 px-4 py-3 text-sm text-error space-y-1">
                    @foreach ($errors->all() as $error)
                        <div>{{ $error }}</div>
                    @endforeach
                </div>
            @endif

            @if (count($remainingMissing) > 0)
                <div class="rounded-[var(--radius-box)] border border-warning/35 bg-warning/10 p-4 text-xs text-warning space-y-1.5">
                    <div class="font-semibold uppercase tracking-wider">Datos o materiales todavía pendientes:</div>
                    <ul class="list-disc list-inside space-y-0.5 text-base-content/90">
                        @foreach ($remainingMissing as $label)
                            <li>{{ $label }}</li>
                        @endforeach
                    </ul>
                </div>
            @else
                <div class="rounded-[var(--radius-box)] border border-success/35 bg-success/10 p-4 text-xs text-success">
                    Todos los datos y materiales solicitados ya figuran en la ficha y quedan pendientes de revisión editorial por Seven Rock Radio.
                </div>
            @endif

            <form action="{{ $submitUrl }}" method="POST" enctype="multipart/form-data" class="rounded-[var(--radius-box)] border border-base-300 bg-base-200/50 p-6 space-y-5">
                @csrf

                @if (in_array('release_type', $requestedFields, true) || array_key_exists('release_type', $remainingMissing))
                    <div>
                        <label for="release_type" class="block text-xs font-semibold uppercase tracking-wider text-base-content/80 mb-1.5">Tipo de lanzamiento</label>
                        <select id="release_type" name="release_type" class="w-full h-10 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 text-sm text-base-content">
                            <option value="">-- Seleccionar --</option>
                            @foreach ($releaseTypes as $key => $label)
                                <option value="{{ $key }}" @selected(old('release_type', $release->release_type) === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                @if (in_array('released_at', $requestedFields, true) || array_key_exists('released_at', $remainingMissing))
                    <div>
                        <label for="released_at" class="block text-xs font-semibold uppercase tracking-wider text-base-content/80 mb-1.5">Fecha de lanzamiento musical</label>
                        <input id="released_at" type="date" name="released_at" value="{{ old('released_at', $release->released_at?->format('Y-m-d')) }}" class="w-full h-10 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 text-sm text-base-content">
                    </div>
                @endif

                @if (in_array('cover_image', $requestedFields, true) || array_key_exists('cover_image', $remainingMissing))
                    <div>
                        <label for="cover_image_file" class="block text-xs font-semibold uppercase tracking-wider text-base-content/80 mb-1.5">Portada oficial (JPG, PNG o WebP, máx. 6 MB)</label>
                        <input id="cover_image_file" type="file" name="cover_image_file" accept=".jpg,.jpeg,.png,.webp" class="w-full text-xs text-base-content/80">
                    </div>
                @endif

                @if (in_array('cover_permission_credit', $requestedFields, true) || array_key_exists('cover_permission_credit', $remainingMissing))
                    <div>
                        <label for="cover_permission_credit" class="block text-xs font-semibold uppercase tracking-wider text-base-content/80 mb-1.5">Permiso o crédito de portada</label>
                        <input id="cover_permission_credit" type="text" name="cover_permission_credit" value="{{ old('cover_permission_credit', $release->cover_permission_credit) }}" placeholder="Ej. Autorizado para difusión en prensa / Foto: ..." class="w-full h-10 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 text-sm text-base-content">
                    </div>
                @endif

                @if (in_array('listening_links', $requestedFields, true) || array_key_exists('listening_links', $remainingMissing) || in_array('spotify_url', $requestedFields, true) || in_array('youtube_url', $requestedFields, true) || in_array('official_url', $requestedFields, true) || array_key_exists('spotify_url', $remainingMissing) || array_key_exists('youtube_url', $remainingMissing) || array_key_exists('official_url', $remainingMissing))
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="spotify_url" class="block text-xs font-semibold uppercase tracking-wider text-base-content/80 mb-1.5">Enlace de Spotify</label>
                            <input id="spotify_url" type="url" name="spotify_url" value="{{ old('spotify_url', $release->spotify_url) }}" placeholder="https://open.spotify.com/..." class="w-full h-10 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 text-sm text-base-content">
                        </div>
                        <div>
                            <label for="youtube_url" class="block text-xs font-semibold uppercase tracking-wider text-base-content/80 mb-1.5">Enlace de YouTube</label>
                            <input id="youtube_url" type="url" name="youtube_url" value="{{ old('youtube_url', $release->youtube_url) }}" placeholder="https://www.youtube.com/watch?v=..." class="w-full h-10 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 text-sm text-base-content">
                        </div>
                    </div>

                    <div>
                        <label for="official_url" class="block text-xs font-semibold uppercase tracking-wider text-base-content/80 mb-1.5">Web o enlace oficial</label>
                        <input id="official_url" type="url" name="official_url" value="{{ old('official_url', $release->official_url) }}" placeholder="https://..." class="w-full h-10 rounded-[var(--radius-field)] border border-base-300 bg-base-100 px-3 text-sm text-base-content">
                    </div>
                @endif

                @if (in_array('audio_path', $requestedFields, true) || array_key_exists('audio_path', $remainingMissing))
                    <div>
                        <label for="audio_file" class="block text-xs font-semibold uppercase tracking-wider text-base-content/80 mb-1.5">Archivo de audio (solo MP3, máx. 20 MB)</label>
                        <input id="audio_file" type="file" name="audio_file" accept=".mp3,audio/mpeg" class="w-full text-xs text-base-content/80">
                    </div>
                @endif

                <div class="pt-2 border-t border-base-300 flex items-center justify-between gap-3">
                    <span class="text-xs text-base-content/65">Las reseñas editoriales las redacta nuestro equipo; no necesitas enviarlas.</span>
                    <x-button type="submit" color="primary">Enviar datos del lanzamiento</x-button>
                </div>
            </form>
        </div>
    </section>
</x-layouts.site>

