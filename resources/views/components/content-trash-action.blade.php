@props(['item', 'kind', 'appearance' => 'outline'])
<form action="{{ route('admin.content-trash.'.$kind.'.move', $item) }}" method="POST" onsubmit="return confirm('¿Enviar a la papelera? Si está publicado, también se retirará de la web. Podrás restaurarlo como borrador.')" class="inline-flex">
    @csrf
    @method('DELETE')
    <x-button type="submit" size="sm" color="error" :appearance="$appearance">A papelera</x-button>
</form>
