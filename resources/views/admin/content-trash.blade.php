<x-layouts.admin title="Papelera de contenidos">
    <div class="space-y-lg">
        <h1 class="text-2xl font-semibold text-base-content">Papelera</h1>
        <p class="text-base-content">Los elementos de esta sección no se muestran en la web. Al restaurarlos volverán como borradores para revisión. Sus archivos e historial se conservan.</p>
        @if(session('status'))
            <p role="status" class="text-success">{{ session('status') }}</p>
        @endif
        <nav aria-label="Tipos de contenido en la papelera" class="flex flex-wrap gap-lg">
            <a class="text-primary underline" href="{{ route('admin.content-trash.index',['kind'=>'posts']) }}" @if($kind==='posts') aria-current="page" @endif>Noticias y Efemérides ({{ $counts['posts'] }})</a>
            <a class="text-primary underline" href="{{ route('admin.content-trash.index',['kind'=>'releases']) }}" @if($kind==='releases') aria-current="page" @endif>Nuevos lanzamientos ({{ $counts['releases'] }})</a>
            <a class="text-primary underline" href="{{ $kind==='releases'?route('admin.new-releases.index'):route('admin.editorial.index') }}">Volver a la bandeja</a>
        </nav>
        <form method="GET" class="flex flex-wrap items-end gap-md">
            <input type="hidden" name="kind" value="{{ $kind }}">
            <x-input name="q" label="Buscar por título" :value="$search" />
            @if($kind==='posts')
                <label class="text-base-content">Tipo
                    <select name="type" class="bg-base-200 text-base-content tune-border rounded-[var(--radius-box)] tune-input-md">
                        <option value="all" @selected($type==='all')>Todos</option>
                        <option value="noticia" @selected($type==='noticia')>Noticias</option>
                        <option value="efemeride" @selected($type==='efemeride')>Efemérides</option>
                    </select>
                </label>
            @endif
            <x-button type="submit" size="sm">Filtrar</x-button>
        </form>
        <x-card>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm text-base-content">
                    <thead><tr><th class="p-sm">Contenido</th><th class="p-sm">Enviado a papelera</th><th class="p-sm">Usuario</th><th class="p-sm">Acción</th></tr></thead>
                    <tbody>
                    @forelse($items as $item)
                        <tr>
                            <td class="p-sm break-words">{{ $item->title }}<br><span class="text-xs">{{ $kind==='releases'?$item->artist_name:(\App\Support\EditorialClassification::resolve($item)['label'] ?? 'Sin clasificar') }}</span></td>
                            <td class="p-sm">{{ $item->deleted_at->format('d/m/Y H:i') }}</td>
                            <td class="p-sm">{{ data_get($item->trash_snapshot,'actor_name') ?: 'Usuario no registrado' }}</td>
                            <td class="p-sm">
                                <form method="POST" action="{{ route('admin.content-trash.'.$kind.'.restore', $item) }}">
                                    @csrf
                                    <x-button size="sm" type="submit">Restaurar como borrador</x-button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-lg">La papelera está vacía para estos filtros.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            {{ $items->links() }}
        </x-card>
    </div>
</x-layouts.admin>
