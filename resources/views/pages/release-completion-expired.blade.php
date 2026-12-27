<x-layouts.site
    title="Enlace caducado - Seven Rock Radio"
    description="El enlace temporal para completar este lanzamiento ha caducado."
>
    <section class="py-16 bg-base-100">
        <div class="mx-auto max-w-xl px-4 sm:px-6">
            <div class="rounded-[var(--radius-box)] border border-warning/35 bg-base-200/70 p-8 text-center space-y-4">
                <h1 class="font-display text-2xl uppercase tracking-wider text-base-content">
                    Enlace caducado
                </h1>
                <p class="text-sm text-base-content/75 leading-relaxed">
                    Este enlace privado para completar el lanzamiento (Ref. <strong>{{ $dataRequest->request_code }}</strong>) ya ha caducado y no admite nuevos envíos.
                </p>
                <p class="text-xs text-base-content/65">
                    Si necesitas aportar nuevos datos o materiales, responde al correo original o contacta con el equipo editorial de Seven Rock Radio.
                </p>
            </div>
        </div>
    </section>
</x-layouts.site>

