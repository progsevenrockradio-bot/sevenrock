@push('styles')
<style>
    @media (max-width: 767px), (pointer: coarse) {
        .back-to-top-button,
        button.fixed[aria-label="Escuchar en vivo"] { display: none !important; }
    }
</style>
@endpush
<section id="enviar-material" aria-labelledby="press-form-heading" class="mt-12 border-t border-base-300 pt-10 scroll-mt-28"
    x-data="{ stopWatching: null, init() { const observer = new IntersectionObserver(([entry]) => document.documentElement.classList.toggle('press-form-in-view', entry.isIntersecting)); observer.observe(this.$el); this.stopWatching = () => observer.disconnect(); }, destroy() { this.stopWatching?.(); document.documentElement.classList.remove('press-form-in-view'); } }">
    <h2 id="press-form-heading" class="font-display text-2xl font-semibold uppercase sm:text-3xl">Envía tu noticia <span class="text-primary">desde aquí</span></h2>
    <p class="mt-4 max-w-[72ch] leading-relaxed text-base-content/80">Una novedad por envío. El equipo editorial revisará el material y decidirá si lo publica; si lo hace, redactará su propio texto. Los archivos adjuntos y los enlaces privados son solo para el equipo editorial y no se publican.</p>
    @if(session('press_submission_received'))
        <div role="status" class="mt-6 rounded-[var(--radius-box)] border border-success bg-success/10 p-5 text-base-content">
            <p class="font-semibold">Material recibido y guardado.</p>
            <p class="mt-2 break-all">Tu referencia: {{ session('press_submission_received') }}.</p>
            <p class="mt-2">Está pendiente de revisión editorial. El envío no garantiza publicación ni emisión. Si necesitas corregir algo, escríbenos con esta referencia.</p>
        </div>
    @endif
    @if(session('press_email_verified'))
        <p role="status" class="mt-6 text-success">Correo confirmado. Podremos avisarte cuando tu material se publique.</p>
    @endif
    @if($errors->any())
        <div role="alert" tabindex="-1" class="mt-6 rounded-[var(--radius-box)] border border-error p-5 text-error">
            <p class="font-semibold">Revisa estos datos antes de enviar:</p>
            <ul class="mt-2 list-disc space-y-1 pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            <p class="mt-3">Por seguridad, vuelve a seleccionar los archivos adjuntos.</p>
        </div>
    @endif
    @php($pressService = app(\App\Services\PressSubmissionService::class))
    @unless($pressService->ready())
        <p class="mt-6 border border-base-300 bg-base-200 p-4 leading-relaxed">Estamos preparando la recepción privada de archivos. Mientras tanto, envía tu material a <a href="mailto:sevenrockradio@gmail.com" class="font-semibold underline underline-offset-4">sevenrockradio@gmail.com</a>. Este formulario todavía no admite envíos.</p>
    @endunless
    <form method="POST" action="{{ route('press-submissions.store') }}" enctype="multipart/form-data" class="mt-8 max-w-[880px]" x-data="{ sending: false }" x-on:submit="sending = true">
        @csrf
        <input type="hidden" name="submission_token" value="{{ old('submission_token', $pressService->token()) }}">
        <div hidden aria-hidden="true"><label>Deja vacío este campo<input name="website" tabindex="-1" autocomplete="off"></label></div>
        <fieldset @disabled(!$pressService->ready()) class="min-w-0 space-y-8">
            <legend class="sr-only">Información para enviar a la redacción</legend>
            <div class="grid gap-5 sm:grid-cols-2">
                <x-pn::input name="contact_name" label="Tu nombre" :value="old('contact_name')" :error="$errors->first('contact_name')" autocomplete="name" maxlength="150" required />
                <x-pn::input type="email" name="email" label="Correo de contacto" :value="old('email')" :error="$errors->first('email')" autocomplete="email" maxlength="254" required />
                <x-pn::input name="organization" label="Agencia, sello o banda (opcional)" :value="old('organization')" maxlength="200" />
                <div>
                    <label for="press-kind" class="block text-sm font-semibold">¿Qué nos envías?</label>
                    <select id="press-kind" name="kind" required class="mt-2 block w-full min-w-0 rounded-[var(--radius-field)] border border-base-300 bg-base-100 p-3 text-base-content">
                        @foreach(['news' => 'Noticia', 'release' => 'Lanzamiento', 'correction' => 'Corrección de una publicación'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('kind', 'news') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <x-pn::input name="artist" label="Artista o banda" :value="old('artist')" :error="$errors->first('artist')" maxlength="200" required />
                <x-pn::input name="title" label="Título de la noticia o lanzamiento" :value="old('title')" :error="$errors->first('title')" maxlength="200" required />
                <div>
                    <label for="press-release-type" class="block text-sm font-semibold">Formato del lanzamiento (si corresponde)</label>
                    <select id="press-release-type" name="release_type" class="mt-2 block w-full min-w-0 rounded-[var(--radius-field)] border border-base-300 bg-base-100 p-3 text-base-content">
                        <option value="">No corresponde</option>
                        @foreach(['single' => 'Sencillo', 'ep' => 'EP', 'album' => 'Álbum', 'other' => 'Otro'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('release_type') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <x-pn::input type="date" name="released_at" label="Fecha real del lanzamiento (si está confirmada)" :value="old('released_at')" :error="$errors->first('released_at')" />
            </div>
            <x-pn::textarea name="body" label="La noticia y su contexto" hint="Hechos confirmados, información musical verificable (temas, sello, fechas) y créditos. Para correcciones, indica qué dato cambia y cuál es el correcto. Mínimo 80 caracteres. No incluyas contraseñas." :rows="7" :maxlength="30000" :error="$errors->first('body')" required>{{ old('body') }}</x-pn::textarea>
            <div class="grid gap-5 sm:grid-cols-2">
                <x-pn::textarea name="public_links" label="Enlaces públicos (opcional)" hint="Web oficial, YouTube, Spotify o redes. Uno por línea. Son los únicos enlaces que podrían aparecer en la reseña." :rows="4" :maxlength="5000">{{ old('public_links') }}</x-pn::textarea>
                <x-pn::textarea name="private_links" label="Material privado de prensa (opcional)" hint="Dropbox, Drive u otros servicios para que el equipo descargue audio o fotos en alta. Nunca se publican en la reseña. No envíes contraseñas personales." :rows="4" :maxlength="5000">{{ old('private_links') }}</x-pn::textarea>
            </div>
            <x-pn::input name="embargo" label="Embargo (opcional)" hint="Fecha, hora y zona horaria: indica hasta cuándo debemos esperar para publicarlo." :value="old('embargo')" maxlength="500" />
            <x-pn::input name="original_publication" type="url" label="Enlace de la publicación que quieres corregir" hint="Solo para fe de erratas de una noticia ya publicada en Seven Rock Radio. Para corregir un envío aún no publicado, escríbenos por correo con tu referencia." :value="old('original_publication')" :error="$errors->first('original_publication')" maxlength="2000" />
            <div class="border-t border-base-300 pt-6">
                <label for="press-attachments" class="block font-semibold">Imágenes o documento de prensa (opcional)</label>
                <p id="press-attachments-help" class="mt-2 text-sm leading-relaxed text-base-content/75">Hasta 3 archivos JPG, PNG, WebP o PDF; máximo 8 MB cada uno. Adjunta solo portadas o fotos que puedas ceder para uso promocional. El formulario no admite audio: para audio y archivos grandes utiliza el material privado de prensa.</p>
                <input id="press-attachments" name="attachments[]" type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf" aria-describedby="press-attachments-help" class="mt-4 block w-full min-w-0 text-sm file:mr-3 file:rounded-[var(--radius-field)] file:border file:border-base-300 file:bg-base-200 file:px-3 file:py-2 file:text-base-content">
                <div class="mt-5"><x-pn::input name="image_credit" label="Crédito de las imágenes (fotógrafo o diseñador, opcional)" :value="old('image_credit')" maxlength="500" /></div>
            </div>
            <div class="space-y-4 text-sm leading-relaxed">
                <label class="flex items-start gap-3"><input name="image_permission" value="1" type="checkbox" required @checked(old('image_permission')) class="mt-1 shrink-0 accent-primary"><span>Estoy autorizado para enviar este material para su revisión y uso promocional. El envío de audio no concede automáticamente permisos de emisión.</span></label>
                <label class="flex items-start gap-3"><input name="contact_consent" value="1" type="checkbox" required @checked(old('contact_consent')) class="mt-1 shrink-0 accent-primary"><span>Acepto que Seven Rock Radio utilice estos datos para gestionar el envío y contactar conmigo sobre su revisión y publicación. No es una suscripción a publicidad.</span></label>
            </div>
            @if(config('press_submissions.notifications_enabled'))
                <p class="text-sm leading-relaxed text-base-content/75">Te enviaremos un correo para confirmar tu dirección y, si publicamos el material, otro con el enlace a nuestra web.</p>
            @else
                <p class="text-sm leading-relaxed text-base-content/75">Los avisos por correo están en preparación: no recibirás un correo automático. Guarda la referencia que aparecerá al completar tu envío.</p>
            @endif
            <x-button type="submit" size="lg" x-bind:disabled="sending"><span x-show="!sending">Enviar a revisión</span><span x-show="sending" x-cloak>Guardando material…</span></x-button>
        </fieldset>
    </form>
</section>
