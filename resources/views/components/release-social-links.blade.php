@props(['release'])
@foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram'] as $network => $label)
    @php($normalizedSocial = app(\App\Services\ReleaseIntake\ReleaseSocialLinks::class)->normalize((string) $release->{$network.'_url'}, $network))
    @php($socialUrl = \App\Support\ReleasePublicContentPolicy::filterPlatformPublicUrl($normalizedSocial, $network))
    @if($socialUrl)
        <a href="{{ $socialUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex transition-transform duration-200 ease-out motion-safe:hover:scale-125 motion-safe:focus-visible:scale-125 motion-safe:active:scale-110 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-current {{ $network === 'facebook' ? 'text-info' : 'text-accent' }}" title="{{ $label }}" aria-label="{{ $label }} de {{ $release->artist_name }}">
            @if($network === 'facebook')
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M14 22v-9h3l.5-4H14V7c0-1 .3-2 2-2h2V1.5A24 24 0 0 0 15 1c-3 0-5 2-5 5v3H7v4h3v9z"/></svg>
            @else
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1" fill="currentColor" stroke="none"/></svg>
            @endif
        </a>
    @endif
@endforeach
