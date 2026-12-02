<x-layouts.site :title="$item['artist'].' · Navidad con actitud | Seven Rock Radio'">
    <article class="mx-auto max-w-6xl px-6 py-10 text-base-content">
        <a href="{{ route('home') }}#navidad-con-actitud" class="text-base-content underline">Volver a Navidad con actitud</a>
        <h1 class="mt-6 font-display text-3xl">{{ $item['artist'] }}</h1>
        <p class="mt-2">{{ $item['date_label'] }} · Homenaje ilustrado</p>
        <img src="{{ $item['image'] }}" alt="Homenaje navideño ilustrado a {{ $item['artist'] }}" width="1672" height="941" class="mt-6 h-auto w-full">
        <p class="mt-5">{{ $item['dedication'] }}</p>
        <blockquote class="mt-4">«{{ $item['quote'] }}»</blockquote>
        <p class="mt-2 text-sm">{{ $item['credit'] }}</p>
        <a href="{{ $item['source'] }}" target="_blank" rel="noopener noreferrer" class="mt-3 inline-block text-base-content underline">Consultar la fuente</a>
    </article>
</x-layouts.site>
