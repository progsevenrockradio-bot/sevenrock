<x-layouts.admin title="Respaldo de IA — Seven Rock Radio">
    <section data-theme="media-dark" data-tune="default" class="mx-auto w-full max-w-3xl space-y-lg p-lg text-base-content">
        <h1 class="text-2xl font-semibold">Respaldo para las noticias</h1>
        <p>OpenRouter y Groq pueden relevarse si un servicio falla. Si ninguno responde, el material queda pendiente para otro intento.</p>
        @if (session('status'))
            <p role="status" class="rounded-[var(--radius-box)] bg-success/10 p-md text-success">{{ session('status') }}</p>
        @endif
        <x-card>
            <x-slot:header><h2 class="text-xl font-semibold">Conectar Groq</h2></x-slot:header>
            <div class="space-y-lg">
                <p>{{ $groqConnected ? 'Clave guardada. Puedes sustituirla si lo necesitas.' : 'Todavía falta guardar la clave de tu cuenta gratuita.' }}</p>
                <p>Crea tu cuenta en <a class="text-primary underline" href="https://console.groq.com/keys" target="_blank" rel="noopener noreferrer">Groq y genera una clave</a>. Mantén el plan Free y la facturación desactivada.</p>
                <form method="POST" action="{{ route('admin.ai-providers.update') }}" class="space-y-lg" autocomplete="off">
                    @csrf
                    @method('PUT')
                    <x-input name="password" type="password" label="Clave privada de Groq" autocomplete="new-password" required :error="$errors->first('password')" hint="Pégala aquí, nunca en el chat. La guardaremos cifrada y no volverá a mostrarse." />
                    <x-checkbox name="free_plan" value="1" label="Confirmo que esta cuenta está en el plan gratuito y no he activado facturación." required :error="$errors->first('free_plan')" />
                    @error('free_plan')<p class="text-sm text-error">{{ $message }}</p>@enderror
                    <x-button type="submit">Guardar conexión privada</x-button>
                </form>
            </div>
        </x-card>
        <p class="text-sm text-base-content/70">OpenRouter queda limitado a modelos gratuitos. Groq depende del plan de tu cuenta. Los límites gratuitos pueden aplazar noticias; no se descarta material por una caída de la IA.</p>
    </section>
</x-layouts.admin>
