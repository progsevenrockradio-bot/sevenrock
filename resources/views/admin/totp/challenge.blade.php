<x-layouts.admin title="Verificación en dos pasos">
<div class="mx-auto mt-10 max-w-xl">
    <div class="border border-[#2b2b2b] bg-[rgba(16,16,18,.88)] p-8 md:p-10 text-[#dcdcdc]">
        <h1 class="font-display text-2xl uppercase tracking-[.12em] text-[#dcdcdc]">Verificación en dos pasos</h1>
        <p class="mt-3 text-sm text-[#9a9a9a]">Introduce el código TOTP de 6 dígitos o un código de recuperación.</p>

        <form method="POST" action="{{ route('admin.totp.challenge.verify') }}" class="mt-6 space-y-4">
            @csrf
            <div>
                <label for="code" class="block text-sm mb-1">Código</label>
                <input id="code" name="code" type="text" autocomplete="one-time-code" autofocus required
                    class="w-full px-3 py-2 bg-[#151515] border border-[#2b2b2b] text-white font-mono">
                @error('code')
                    <p class="text-xs text-red-400 mt-1">{{ $message }}</p>
                @enderror
            </div>
            <button type="submit" class="px-4 py-2 bg-[#c32720] text-white font-semibold text-sm">
                Verificar acceso
            </button>
        </form>

        <form method="POST" action="{{ route('admin.logout') }}" class="mt-6 pt-4 border-t border-[#2b2b2b]">
            @csrf
            <button type="submit" class="text-xs text-[#9a9a9a] hover:text-white underline">Cerrar sesión</button>
        </form>
    </div>
</div>
</x-layouts.admin>
