<x-layouts.admin width="standard" :title="'Nuevo programa de radio - '.(optional($themeSettings)->site_name ?? config('app.name'))">
    @include('admin.master-programs._form', [
        'formAction' => route('admin.master-programs.store'),
        'formMethod' => 'POST',
        'buttonLabel' => 'Crear programa',
        'masterProgram' => $masterProgram,
        'defaultNewsIdsText' => $defaultNewsIdsText,
        'liveNewsIdsText' => $liveNewsIdsText,
        'previewNewsIdsText' => $previewNewsIdsText,
    ])
</x-layouts.admin>
