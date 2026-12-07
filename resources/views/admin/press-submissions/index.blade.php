<x-layouts.admin title="Envíos de prensa">
    <h1 class="font-display text-3xl uppercase">Envíos de prensa</h1>
    <p class="mt-3 text-base-content/75">Material del formulario, pendiente de redacción y revisión. No se publica al recibirlo.</p>
    <div class="mt-8 space-y-4">
        @forelse($submissions as $submission)
            <a href="{{ route('admin.press-submissions.show', $submission) }}" class="block rounded-[var(--radius-box)] border border-base-300 p-5 focus-visible:outline-2 focus-visible:outline-primary">
                <h2 class="font-semibold">{{ $submission->artist }} — {{ $submission->title }}</h2>
                <p class="mt-2 text-sm text-base-content/75">{{ $submission->created_at->timezone('Europe/Madrid')->format('d/m/Y H:i') }} · {{ $submission->kind }} · {{ $submission->status }} · {{ count($submission->files) }} archivos</p>
            </a>
        @empty
            <p class="border-t border-base-300 py-8">Todavía no hay envíos de prensa desde el formulario.</p>
        @endforelse
    </div>
    <div class="mt-6">{{ $submissions->links() }}</div>
</x-layouts.admin>
