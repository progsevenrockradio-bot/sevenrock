<x-mail::message>
# Vista previa · Nuevos lanzamientos
Estas tres propuestas están preparadas para tu revisión. **Todavía no están publicadas.**

@foreach($releases as $release)
## {{ $release->artist_name }} — {{ $release->title }}

Lanzamiento musical: {{ $release->released_at?->format('d/m/Y') }} · {{ $release->releaseTypeLabel() }}

<img src="{{ $release->cover_image_url }}" alt="{{ $release->title }}" width="260" style="max-width:100%;height:auto">

{{ $release->description }}

@foreach(['facebook'=>'Facebook','instagram'=>'Instagram','youtube'=>'YouTube','spotify'=>'Spotify'] as $network=>$label)
@if($release->{$network.'_url'})
[{{ $label }}]({{ $release->{$network.'_url'} }})
@endif
@endforeach

<x-mail::button :url="route('admin.new-releases.edit', $release)">Revisar propuesta</x-mail::button>
---
@endforeach

Al aprobar y publicar, el promotor recibirá el aviso con el enlace público. Esta vista previa se envía únicamente a José.
</x-mail::message>
