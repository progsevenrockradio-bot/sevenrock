<x-layouts.admin title="Configuración de Segundo Factor (TOTP)">
<div class="mx-auto mt-10 max-w-xl">
    <div class="border border-[#2b2b2b] bg-[rgba(16,16,18,.88)] p-8 md:p-10 text-[#dcdcdc]">
        <h1 class="font-display text-2xl uppercase tracking-[.12em] text-[#dcdcdc]">Configuración de Segundo Factor (TOTP)</h1>

        @if (session('status'))
            <div class="mt-4 border border-[#1a4d1a] bg-[rgba(39,195,64,.08)] px-4 py-3 text-sm text-[#b1f3b6]">
                {{ session('status') }}
            </div>
        @endif

        @if (is_array($recoveryOnce) && count($recoveryOnce) > 0)
            <div class="mt-6 border border-[#2b2b2b] bg-black/50 p-4">
                <p class="font-semibold text-[#dcdcdc] mb-2">Códigos de recuperación de un solo uso (guárdalos ahora):</p>
                <ul class="grid grid-cols-2 gap-2 font-mono text-sm text-[#dcdcdc]">
                    @foreach ($recoveryOnce as $rc)
                        <li class="bg-black px-2 py-1">{{ $rc }}</li>
                    @endforeach
                </ul>
                <div class="mt-4">
                    <a href="{{ route('admin.dashboard') }}" class="inline-block px-4 py-2 bg-[#c32720] text-white text-sm font-semibold">Continuar al panel de administración</a>
                </div>
            </div>
        @else
            <p class="mt-3 text-sm text-[#9a9a9a]">
                Escanea o introduce la clave en tu aplicación autenticadora (Google Authenticator, 1Password, Authy, etc.). No compartas esta pantalla.
            </p>

            <div class="mt-4 p-4 bg-black/50 border border-[#2b2b2b]">
                <p class="text-xs text-[#9a9a9a] uppercase">Clave manual (Base32):</p>
                <p class="font-mono text-sm break-all select-all text-white mt-1">{{ $secret }}</p>
                <p class="text-xs text-[#9a9a9a] mt-2 break-all">URI: <span class="select-all">{{ $otpAuthUri }}</span></p>
            </div>

            <form method="POST" action="{{ route('admin.totp.setup.confirm') }}" class="mt-6 space-y-4">
                @csrf
                <div>
                    <label for="code" class="block text-sm mb-1">Código de 6 dígitos de tu app</label>
                    <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required
                        class="w-full px-3 py-2 bg-[#151515] border border-[#2b2b2b] text-white font-mono">
                    @error('code')
                        <p class="text-xs text-red-400 mt-1">{{ $message }}</p>
                    @enderror
                </div>
                <button type="submit" class="px-4 py-2 bg-[#c32720] text-white font-semibold text-sm">
                    Confirmar y activar TOTP
                </button>
            </form>
        @endif

        <form method="POST" action="{{ route('admin.logout') }}" class="mt-6 pt-4 border-t border-[#2b2b2b]">
            @csrf
            <button type="submit" class="text-xs text-[#9a9a9a] hover:text-white underline">Cerrar sesión</button>
        </form>
    </div>
</div>
</x-layouts.admin>
