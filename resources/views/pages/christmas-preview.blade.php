<!doctype html>
<html lang="es" data-theme="pinion-dark" data-tune="modern">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Navidad con actitud · Vista previa aislada</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-base-100 text-base-content">
    <header class="mx-auto flex max-w-[1200px] flex-wrap items-center justify-between gap-3 px-6 py-5">
        <p class="font-display text-xl">Seven Rock Radio</p>
        <p class="text-sm">Vista previa aislada · Sin cambios en producción</p>
    </header>
    <main>
        <x-sections.hero-rocks
            :slides="[
                ['image' => 'assets/lucille/pedalboard-1511069_1920.jpg', 'role' => 'opening'],
                ['image' => 'assets/lucille/man-597179_1920.jpg', 'role' => 'closing'],
            ]"
            :daily-tribute="$snapshot['current']" :ambient-dev-controls="false" />
        <x-home.christmas-gallery :snapshot="$snapshot" />
        <p class="mx-auto max-w-[1200px] px-6 py-8 text-sm">La portada del día abre el carrusel. Las anteriores quedan en esta galería; las futuras permanecen ocultas. Calendario: hora de España.</p>
    </main>
</body>
</html>
