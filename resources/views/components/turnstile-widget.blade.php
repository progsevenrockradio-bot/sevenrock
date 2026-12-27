@props([
    'action' => 'login',
])

@php
    $turnstile = app(\App\Services\TurnstileService::class);
    $enabled = $turnstile->isEnabled();
    $siteKey = $turnstile->siteKey();
    $widgetId = 'turnstile-' . \Illuminate\Support\Str::slug($action, '-') . '-' . \Illuminate\Support\Str::random(6);
@endphp

@if ($enabled)
    <div
        class="space-y-2"
        data-turnstile-wrapper
        data-turnstile-id="{{ $widgetId }}"
        data-turnstile-sitekey="{{ $siteKey }}"
        data-turnstile-action="{{ $action }}"
    >
        <div
            id="{{ $widgetId }}-loading"
            class="flex items-center gap-2 rounded-sm border border-base-300/30 bg-base-200/10 px-3 py-2 text-xs text-base-content/70"
        >
            <span>Cargando verificación de seguridad…</span>
        </div>

        <div id="{{ $widgetId }}" class="min-h-[65px] max-w-full overflow-x-auto"></div>

        <p
            id="{{ $widgetId }}-status"
            class="hidden text-xs text-error"
            role="alert"
        ></p>

        <button
            type="button"
            id="{{ $widgetId }}-retry"
            class="hidden text-xs underline text-base-content/80 hover:text-base-content"
        >
            Reintentar verificación
        </button>

        @error('cf-turnstile-response')
            <p class="text-xs text-error" role="alert">{{ $message }}</p>
        @enderror
    </div>

    @once
        <script>
            (function () {
                if (window.__srrTurnstileInit) {
                    return;
                }
                window.__srrTurnstileInit = true;
                window.__srrTurnstileWidgets = window.__srrTurnstileWidgets || {};

                function setStatus(id, message, showRetry) {
                    var statusEl = document.getElementById(id + '-status');
                    var retryEl = document.getElementById(id + '-retry');
                    var loadingEl = document.getElementById(id + '-loading');

                    if (loadingEl) {
                        loadingEl.classList.add('hidden');
                    }
                    if (statusEl) {
                        if (message) {
                            statusEl.textContent = message;
                            statusEl.classList.remove('hidden');
                        } else {
                            statusEl.textContent = '';
                            statusEl.classList.add('hidden');
                        }
                    }
                    if (retryEl) {
                        if (showRetry) {
                            retryEl.classList.remove('hidden');
                        } else {
                            retryEl.classList.add('hidden');
                        }
                    }
                }

                function renderWrapper(wrapper) {
                    var id = wrapper.getAttribute('data-turnstile-id');
                    var sitekey = wrapper.getAttribute('data-turnstile-sitekey');
                    var action = wrapper.getAttribute('data-turnstile-action');
                    var container = document.getElementById(id);

                    if (!id || !container) {
                        return;
                    }

                    if (!sitekey) {
                        setStatus(id, 'La verificación de seguridad no está configurada correctamente.', false);
                        return;
                    }

                    if (typeof window.turnstile === 'undefined') {
                        setStatus(id, 'No se pudo cargar la verificación de seguridad. Comprueba tu conexión e inténtalo de nuevo.', true);
                        return;
                    }

                    if (window.__srrTurnstileWidgets[id] !== undefined) {
                        window.turnstile.reset(window.__srrTurnstileWidgets[id]);
                        return;
                    }

                    try {
                        var widgetInstanceId = window.turnstile.render(container, {
                            sitekey: sitekey,
                            action: action,
                            theme: 'dark',
                            language: 'es',
                            size: 'flexible',
                            callback: function () {
                                setStatus(id, '', false);
                            },
                            'error-callback': function () {
                                setStatus(id, 'Ocurrió un error al validar la verificación de seguridad. Puedes reintentar.', true);
                            },
                            'expired-callback': function () {
                                setStatus(id, 'La verificación de seguridad ha caducado. Obtén una nueva antes de enviar.', true);
                            },
                            'timeout-callback': function () {
                                setStatus(id, 'La verificación de seguridad tardó demasiado. Inténtalo de nuevo.', true);
                            }
                        });

                        window.__srrTurnstileWidgets[id] = widgetInstanceId;
                        var loadingEl = document.getElementById(id + '-loading');
                        if (loadingEl) {
                            loadingEl.classList.add('hidden');
                        }
                    } catch (e) {
                        setStatus(id, 'No se pudo iniciar la verificación de seguridad. Recarga la página e inténtalo de nuevo.', true);
                    }
                }

                window.__srrOnTurnstileLoad = function () {
                    document.querySelectorAll('[data-turnstile-wrapper]').forEach(renderWrapper);
                };

                window.__srrOnTurnstileError = function () {
                    document.querySelectorAll('[data-turnstile-wrapper]').forEach(function (wrapper) {
                        var id = wrapper.getAttribute('data-turnstile-id');
                        if (id) {
                            setStatus(id, 'No se pudo cargar el script de verificación de seguridad. Comprueba tu conexión o bloqueadores.', true);
                        }
                    });
                };

                document.addEventListener('click', function (event) {
                    var retryBtn = event.target.closest('[id$="-retry"]');
                    if (!retryBtn) {
                        return;
                    }
                    var id = retryBtn.id.replace(/-retry$/, '');
                    var wrapper = document.querySelector('[data-turnstile-id="' + id + '"]');
                    if (!wrapper) {
                        return;
                    }
                    if (typeof window.turnstile !== 'undefined' && window.__srrTurnstileWidgets[id] !== undefined) {
                        setStatus(id, '', false);
                        window.turnstile.reset(window.__srrTurnstileWidgets[id]);
                    } else {
                        window.location.reload();
                    }
                });
            })();
        </script>
        <script
            src="https://challenges.cloudflare.com/turnstile/v0/api.js?onload=__srrOnTurnstileLoad&render=explicit"
            async
            defer
            onerror="window.__srrOnTurnstileError && window.__srrOnTurnstileError()"
        ></script>
    @endonce
@endif

