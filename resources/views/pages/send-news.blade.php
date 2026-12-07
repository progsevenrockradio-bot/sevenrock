<x-layouts.site title="Cómo enviarnos noticias y lanzamientos · Seven Rock Radio" description="Guía para bandas, artistas, agencias y sellos: cómo enviar noticias, lanzamientos, imágenes y enlaces a Seven Rock Radio.">
    @php
        $submissionTemplate = "Artista o banda:\nTipo de novedad:\nTítulo:\nFecha real de lanzamiento o evento:\nResumen y contexto:\nEnlaces oficiales:\nPersona de contacto y agencia/sello:\nEmbargo (si existe: fecha, hora y zona horaria):\nCrédito y autorización de las imágenes:\nAutorización de emisión (si adjuntas audio):";
    @endphp

    <article class="mx-auto max-w-[1200px] px-4 py-12 text-base-content sm:px-6 md:py-16 lg:pt-28" aria-labelledby="submission-guide-title">
        <header class="max-w-[72ch]">
            <h1 id="submission-guide-title" class="font-display text-3xl font-semibold uppercase leading-tight sm:text-4xl md:text-5xl">
                Cómo enviarnos noticias <span class="text-primary">y lanzamientos</span>
            </h1>
            <p class="mt-6 text-lg leading-relaxed text-base-content/85">
                Tu música, con la información que merece. Esta guía ayuda a bandas, artistas,
                agencias y sellos a preparar su material para Seven Rock Radio.
            </p>
            <p class="mt-3 leading-relaxed text-base-content/75">
                Puedes escribir en español o inglés. El formato es orientativo: seguimos recibiendo
                tus correos habituales, aunque no utilices esta plantilla.
            </p>
            <div class="mt-7 flex flex-wrap items-center gap-4">
                <x-button href="#enviar-material" size="lg">Utilizar el formulario</x-button>
                <x-button href="mailto:sevenrockradio@gmail.com?subject=Noticia%20o%20lanzamiento%20para%20Seven%20Rock%20Radio" size="lg">
                    Enviar material por correo
                </x-button>
                <a href="mailto:sevenrockradio@gmail.com" class="break-all underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary">sevenrockradio@gmail.com</a>
            </div>
            <p class="mt-3 text-sm leading-relaxed text-base-content/70">Una sola copia es suficiente. Si tienes varias novedades independientes, envíalas en correos separados cuando sea posible.</p>
        </header>

        <div class="mt-12 grid items-start gap-10 border-t border-base-300 pt-10 lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)] lg:gap-14">
            <div class="min-w-0 space-y-10">
                <section aria-labelledby="guide-information">
                    <h2 id="guide-information" class="font-display text-2xl font-semibold uppercase">La información esencial</h2>
                    <dl class="mt-5 space-y-5 leading-relaxed">
                        <div>
                            <dt class="font-semibold">Artista, título y novedad</dt>
                            <dd class="mt-1 text-base-content/80">Indica los nombres exactos y qué presentas: sencillo, álbum, videoclip, concierto u otra noticia. Distingue el sencillo de adelanto del álbum al que pertenece.</dd>
                        </div>
                        <div>
                            <dt class="font-semibold">Fecha real de lanzamiento</dt>
                            <dd class="mt-1 text-base-content/80">Escribe día, mes y año. Si el sencillo ya salió y el álbum llegará después, incluye ambas fechas con su título correspondiente. No confundas la fecha del correo con la del estreno.</dd>
                        </div>
                        <div>
                            <dt class="font-semibold">Resumen y contexto</dt>
                            <dd class="mt-1 text-base-content/80">Cuéntanos qué hace relevante la noticia, quién participa y qué detalles están confirmados. Incluye la información en el cuerpo del correo, no únicamente en una imagen o un documento adjunto.</dd>
                        </div>
                        <div>
                            <dt class="font-semibold">Enlaces y contacto</dt>
                            <dd class="mt-1 text-base-content/80">Añade los enlaces oficiales del lanzamiento y las redes de la banda. Comprueba que cada enlace corresponde al tema o disco correcto. Firma con tu nombre y la agencia, sello o artista al que representas.</dd>
                        </div>
                    </dl>
                </section>

                <section aria-labelledby="guide-media" class="border-t border-base-300 pt-8">
                    <h2 id="guide-media" class="font-display text-2xl font-semibold uppercase">Imágenes y audio</h2>
                    <p class="mt-4 leading-relaxed text-base-content/80">Adjunta la portada o fotografía en buena resolución, sin recortes que eliminen el título o el logo. Indica el crédito y la autorización para su uso promocional.</p>
                    <p class="mt-3 leading-relaxed text-base-content/80">Para presentar una noticia o un lanzamiento no es obligatorio enviar un MP3. Puedes facilitar los enlaces oficiales de Spotify, YouTube o la web del artista.</p>
                    <p class="mt-3 leading-relaxed text-base-content/80">Si envías audio para su posible emisión, indica expresamente la autorización y señala si hay una versión apta para radio. Diferencia el material privado para prensa de los enlaces que podemos compartir públicamente.</p>
                </section>

                <section aria-labelledby="guide-embargo" class="border-t border-base-300 pt-8">
                    <h2 id="guide-embargo" class="font-display text-2xl font-semibold uppercase">Embargos y correcciones</h2>
                    <p class="mt-4 leading-relaxed text-base-content/80">Si la información no puede publicarse todavía, señala claramente el embargo: fecha completa, hora y zona horaria. Si no hay embargo, puedes indicarlo también.</p>
                    <p class="mt-3 leading-relaxed text-base-content/80">¿Necesitas corregir un dato? Responde al correo original, añade <strong class="text-base-content">«CORRECCIÓN»</strong> al asunto y explica qué cambia y cuál es el dato correcto. Si la noticia ya está publicada, incluye su enlace en Seven Rock Radio.</p>
                </section>
            </div>

            <aside class="min-w-0 rounded-[var(--radius-box)] border border-base-300 bg-base-200 p-5 sm:p-7" aria-labelledby="guide-template"
                x-data="{ copied: false, manualCopy: false, async copyTemplate() { this.copied = false; this.manualCopy = false; try { await navigator.clipboard.writeText(this.$refs.template.value); this.copied = true; } catch (_) { this.manualCopy = true; this.$refs.template.focus(); this.$refs.template.select(); } } }">
                <h2 id="guide-template" class="font-display text-2xl font-semibold uppercase">Un formato sencillo</h2>
                <p class="mt-3 text-sm leading-relaxed text-base-content/80">Puedes copiar esta plantilla y completarla en tu correo. Esta plantilla se copia para enviarla por correo. También puedes utilizar el formulario de esta página.</p>
                <p class="mt-5 text-sm font-semibold">Asunto recomendado</p>
                <p class="mt-2 text-sm leading-relaxed text-base-content/80">Artista — Título — Tipo de novedad — Fecha real</p>
                <label for="news-submission-template" class="mt-6 block text-sm font-semibold">Cuerpo del correo</label>
                <textarea id="news-submission-template" x-ref="template" readonly rows="15"
                    class="mt-2 block w-full resize-y rounded-[var(--radius-field)] border border-base-300 bg-base-100 p-3 text-sm leading-relaxed text-base-content focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">{{ $submissionTemplate }}</textarea>
                <x-button type="button" appearance="outline" class="mt-4" @click="copyTemplate()">Copiar plantilla</x-button>
                <p class="mt-3 text-sm text-base-content/80" role="status" aria-live="polite">
                    <span x-show="copied" x-cloak>Plantilla copiada. Ya puedes pegarla en tu correo.</span>
                    <span x-show="manualCopy" x-cloak>Texto seleccionado. Usa la opción Copiar de tu dispositivo.</span>
                </p>
            </aside>
        </div>

        @include('pages.partials.press-submission-form')

        <footer class="mt-12 max-w-[75ch] border-t border-base-300 pt-6 text-sm leading-relaxed text-base-content/70">
            <p>Estas recomendaciones nos ayudan a presentar tu trabajo con precisión. El envío del material no garantiza su publicación ni su emisión en antena.</p>
            <p class="mt-3">Para otras consultas, visita <a href="{{ route('contact') }}" class="font-semibold text-base-content underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary">Contacto</a>.</p>
        </footer>
    </article>
</x-layouts.site>
