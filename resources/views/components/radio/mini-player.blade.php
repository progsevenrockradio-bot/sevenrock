@once
        <style>
            .srr-mini { position:fixed; left:var(--spacing-lg,24px); bottom:calc(var(--radio-player-lift,0px) + 16px + env(safe-area-inset-bottom,0px)); z-index:95; width:min(248px,calc(100vw - 48px)); height:248px; display:grid; grid-template-columns:64px minmax(0,1fr); grid-template-rows:minmax(0,1fr) 92px; gap:var(--spacing-sm,12px); padding:var(--spacing-sm,12px); border-radius:var(--radius-box); box-shadow:0 12px 32px color-mix(in srgb,var(--color-base-content) 15%,transparent); }
            .srr-mini__cover { width:64px; height:64px; align-self:center; object-fit:cover; border-radius:var(--radius-field); }
            .srr-mini__copy { min-width:0; align-self:center; }
            .srr-mini__status { font-size:11px; line-height:1.5; margin:0; }
            .srr-mini__title { font-size:14px; line-height:1.4; font-weight:700; overflow:hidden; display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow-wrap:anywhere; margin:0; }
            .srr-mini__artist { font-size:12px; line-height:1.5; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; margin:0; }
            .srr-mini__actions { grid-column:1/-1; display:grid; grid-template-columns:1.1fr 1fr; grid-template-rows:repeat(2,minmax(44px,1fr)); gap:var(--spacing-2xs,4px); }
            .srr-mini__actions > :first-child { grid-row:1 / 3; height:100%; }
            .srr-mini .srr-mini__action { min-width:44px; min-height:44px; padding:0 6px; gap:5px; font-size:11px; }
            .srr-mini svg { width:17px; height:17px; flex:none; }
            .srr-mini--resting { height:124px; grid-template-columns:48px minmax(0,1fr) 44px; grid-template-rows:minmax(0,1fr); gap:8px; align-items:center; }
            .srr-mini--resting .srr-mini__cover { width:48px; height:48px; }
            .srr-mini--resting .srr-mini__status,.srr-mini--resting .srr-mini__label { display:none; }
            .srr-mini--resting .srr-mini__title { font-size:12px; -webkit-line-clamp:2; }
            .srr-mini--resting .srr-mini__artist { font-size:11px; }
            .srr-mini--resting .srr-mini__actions { display:contents; }
            .srr-mini--resting .srr-mini__actions > :first-child { grid-row:auto; height:44px; }
            .srr-mini--resting .srr-mini__actions > :not(:first-child) { display:none; }
            @media(max-width:600px) {
                .srr-mini { left:8px; width:calc(100vw - 16px); height:auto; transition:none; bottom:calc(var(--radio-player-lift,0px) + 8px + env(safe-area-inset-bottom,0px)); grid-template-columns:40px minmax(0,1fr) repeat(3,44px); grid-template-rows:auto; gap:4px; padding:8px; align-items:center; }
                .srr-mini__cover { width:40px; height:40px; }
                .srr-mini__actions { display:contents; }
                .srr-mini__actions > :first-child { grid-row:auto; height:auto; }
                .srr-mini__label { display:none; }
                .srr-mini__title { font-size:12px; display:block; white-space:nowrap; text-overflow:ellipsis; overflow-wrap:normal; }
                .srr-mini__artist,.srr-mini__status { font-size:10px; }
            }
        </style>
@endonce

<section x-ref="miniPlayer" x-cloak
    x-show="mode === 'dock' && !dockVisible && !miniKeyboardHidden && !miniConsentVisible"
    :class="{ 'srr-mini--resting': miniIdleCompact && miniAutoCompactAvailable }"
    @pointerenter="miniPointerEnter($event)" @pointerleave="miniPointerLeave($event)"
    @pointerdown="wakeMini()" @focusin="miniFocusIn($event)" @focusout="miniFocusOut($event)"
    class="srr-mini bg-base-200 text-base-content" aria-label="Radio en directo">
    <img class="srr-mini__cover" :src="cleanCover(coverVisible)" alt="" width="56" height="56"
        x-on:error="if ($el.getAttribute('src') !== logoUrl) $el.src = logoUrl">
    <div class="srr-mini__copy">
        <p class="srr-mini__status text-base-content/80" x-text="loading ? 'Conectando…' : (playing ? (muted || volume === 0 ? 'Reproduciendo · silenciado' : 'Escuchando en directo') : (track.is_live ? 'En la radio ahora' : 'Audio en pausa'))"></p>
        <p class="srr-mini__title" x-text="tituloVisible || 'Seven Rock Radio'" :title="tituloVisible"></p>
        <p class="srr-mini__artist text-base-content/80" x-text="subtituloVisible || 'Tu radio de rock'" :title="subtituloVisible"></p>
    </div>
    <div class="srr-mini__actions">
        <x-button type="button" class="srr-mini__action" x-on:click="toggleMiniPlayback()"
            x-bind:disabled="loading" x-bind:aria-label="playing ? 'Pausar la radio' : 'Escuchar la radio'" x-bind:title="playing ? 'Pausar' : 'Escuchar'">
            <svg x-show="!playing" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
            <svg x-show="playing" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6 5h4v14H6zm8 0h4v14h-4z"/></svg>
            <span class="srr-mini__label" x-text="playing ? 'Pausar' : 'Escuchar'"></span>
        </x-button>
        <x-button type="button" appearance="ghost" class="srr-mini__action" x-on:click="expandMini()" aria-label="Ampliar reproductor" title="Ampliar reproductor">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M8 3H3v5m13-5h5v5M3 16v5h5m8 0h5v-5M3 3l6 6m12-6-6 6M3 21l6-6m12 6-6-6"/></svg>
            <span class="srr-mini__label">Ampliar</span>
        </x-button>
        <x-button type="button" appearance="ghost" class="srr-mini__action" x-on:click="openPopout()" aria-label="Abrir reproductor en otra ventana" title="Abrir otra ventana">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M14 3h7v7m0-7L10 14M10 3H3v18h18v-7"/></svg>
            <span class="srr-mini__label">Ventana</span>
        </x-button>
    </div>
</section>
