<x-layouts.admin width="standard" :title="'Editar Lanzamiento - '.$themeSettings->site_name">
    <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <a href="{{ route('admin.new-releases.index') }}" class="inline-flex items-center gap-1.5 text-xs text-gray-400 hover:text-white transition-colors mb-2">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/></svg>
                <span>Volver a lanzamientos</span>
            </a>
            <h1 class="font-display text-2xl sm:text-3xl uppercase tracking-wider text-[#dcdcdc]">Editar Lanzamiento</h1>
            <p class="mt-1 text-sm text-gray-400">Actualiza la información del lanzamiento destacado.</p>
        </div>
    </div>

    <div class="rounded-xl border border-white/10 bg-[#101012] p-6 sm:p-8 shadow-xl">
        <form action="{{ route('admin.new-releases.update', $newRelease) }}" method="POST" enctype="multipart/form-data">
            @csrf
            @method('PUT')
            @include('admin.new-releases._form', ['newRelease' => $newRelease])
        </form>

        @if ($newRelease->manual_approved_at)
            <div class="mt-6 rounded-[var(--radius-box)] border border-warning/35 bg-warning/10 p-4 text-xs text-warning space-y-1.5">
                <div class="font-semibold uppercase tracking-wider">Registro de aprobación manual con advertencias</div>
                <div>
                    Aprobado por <strong>{{ $newRelease->manualApprover?->name ?? $newRelease->reviewer?->name ?? 'Administrador' }}</strong>
                    el {{ $newRelease->manual_approved_at->format('d/m/Y H:i') }}.
                </div>
                @if (! empty($newRelease->manual_approval_warnings))
                    <ul class="list-disc list-inside space-y-0.5 text-base-content/90">
                        @foreach ($newRelease->manual_approval_warnings as $acceptedWarning)
                            <li>{{ $acceptedWarning }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif

        @if ($newRelease->effectiveReviewStatus() !== \App\Models\NewRelease::REVIEW_PUBLISHED)
            @php
                $missingRequestData = $newRelease->missingDataForRequest();
                $dataRequestService = app(\App\Services\ReleaseIntake\ReleaseDataRequestService::class);
                $verifiedRequestEmail = $dataRequestService->resolveVerifiedContactEmail($newRelease);
                $latestDataRequest = \Illuminate\Support\Facades\Schema::hasTable('release_data_requests')
                    ? $newRelease->dataRequests()->latest('id')->first()
                    : null;
            @endphp
            @if ($missingRequestData !== [] || $latestDataRequest !== null || $verifiedRequestEmail !== null)
                @php
                    $confirmableFieldLabels = array_intersect_key(
                        \App\Models\ReleaseDataRequest::FIELD_LABELS,
                        array_flip(\App\Models\ReleaseDataRequest::CONFIRMABLE_FIELDS)
                    );
                    $existingConfirmable = array_diff_key($confirmableFieldLabels, $missingRequestData);
                @endphp
                <div
                    x-data="{
                        selectedConfirm: @js(array_values((array) old('confirm_fields', []))),
                        autoFields: @js($missingRequestData),
                        labels: @js($confirmableFieldLabels),
                        get previewItems() {
                            const items = Object.entries(this.autoFields).map(([k, v]) => ({ key: k, label: v }));
                            for (const key of this.selectedConfirm) {
                                if (! this.autoFields[key] && this.labels[key]) {
                                    items.push({ key, label: 'Confirmar o corregir: ' + this.labels[key] });
                                }
                            }
                            return items;
                        }
                    }"
                    class="mt-6 rounded-[var(--radius-box)] border border-base-300 bg-base-200/70 p-4 space-y-3"
                >
                    <div class="text-xs font-semibold uppercase tracking-wider text-base-content">
                        Solicitud personalizada de datos faltantes
                    </div>
                    @if ($latestDataRequest)
                        <div class="text-xs text-base-content/80 space-y-1">
                            <div>
                                Estado: <strong>{{ $latestDataRequest->status }}</strong> · Ref. <span class="font-mono">{{ $latestDataRequest->request_code }}</span>
                                · Contacto: <strong>{{ $latestDataRequest->recipient_email }}</strong>
                            </div>
                            @if ($latestDataRequest->responded_at)
                                <div class="text-success">
                                    Respuesta recibida el {{ $latestDataRequest->responded_at->format('d/m/Y H:i') }} ({{ $latestDataRequest->response_channel }}).
                                </div>
                            @endif
                            @if (! empty(data_get($latestDataRequest->received_payload, 'conflicting_proposals')))
                                <div class="rounded-[var(--radius-field)] border border-warning/35 bg-warning/10 p-2.5 text-warning space-y-1">
                                    <div class="font-semibold">Propuestas recibidas que no sobrescribieron tu edición manual:</div>
                                    <ul class="list-disc list-inside">
                                        @foreach (data_get($latestDataRequest->received_payload, 'conflicting_proposals', []) as $propField => $propVal)
                                            <li>{{ $propField }}: {{ $propVal }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>
                    @elseif ($verifiedRequestEmail)
                        <form action="{{ route('admin.new-releases.request-missing-data', $newRelease) }}" method="POST" class="space-y-3">
                            @csrf
                            <div class="text-xs text-base-content/75">
                                Contacto verificado: <strong class="text-base-content">{{ $verifiedRequestEmail }}</strong>
                            </div>

                            @if ($existingConfirmable !== [])
                                <div class="space-y-1.5">
                                    <div class="text-[11px] font-semibold uppercase tracking-wider text-base-content/75">
                                        Campos existentes que requieren confirmación o corrección:
                                    </div>
                                    <div class="grid gap-1.5 sm:grid-cols-2 text-xs text-base-content/85">
                                        @foreach ($existingConfirmable as $fieldKey => $fieldLabel)
                                            <label class="inline-flex items-center gap-2 cursor-pointer">
                                                <input type="checkbox" name="confirm_fields[]" value="{{ $fieldKey }}" x-model="selectedConfirm" class="rounded border-base-300 bg-base-100 accent-primary">
                                                <span>{{ $fieldLabel }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            <div class="rounded-[var(--radius-field)] border border-base-300 bg-base-100 p-3 text-xs space-y-1">
                                <div class="font-semibold text-base-content/85">Vista previa de lo que se pedirá al contacto:</div>
                                <template x-if="previewItems.length === 0">
                                    <div class="text-base-content/60">No hay datos pendientes ni campos marcados para confirmar.</div>
                                </template>
                                <ul class="list-disc list-inside space-y-0.5 text-base-content/80" x-show="previewItems.length > 0">
                                    <template x-for="item in previewItems" :key="'req-preview-' + item.key">
                                        <li x-text="item.label"></li>
                                    </template>
                                </ul>
                            </div>

                            <x-button type="submit" size="sm" color="primary" appearance="outline" x-bind:disabled="previewItems.length === 0">
                                Solicitar datos faltantes al contacto
                            </x-button>
                        </form>
                    @else
                        <div class="text-xs text-base-content/65">
                            Sin contacto verificado disponible para solicitar datos automáticamente.
                        </div>
                    @endif
                </div>
            @endif
        @endif

        @if ($newRelease->effectiveReviewStatus() !== \App\Models\NewRelease::REVIEW_PUBLISHED)
            @php
                $editApprovalWarnings = $newRelease->editorialApprovalWarnings();
            @endphp
            <div class="mt-6 rounded-[var(--radius-box)] border border-base-300 bg-base-200/70 p-4 space-y-3">
                <div class="text-xs font-semibold uppercase tracking-wider text-base-content">
                    Aprobación manual directa
                </div>
                @if (count($editApprovalWarnings) > 0)
                    <div class="rounded-[var(--radius-field)] border border-warning/35 bg-warning/10 p-3 text-xs text-warning space-y-1">
                        <div class="font-semibold">Advertencias que se aceptarán al publicar tal como está:</div>
                        <ul class="list-disc list-inside space-y-0.5 text-base-content/90">
                            @foreach ($editApprovalWarnings as $editWarning)
                                <li>{{ $editWarning }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                <form action="{{ route('admin.new-releases.approve', $newRelease) }}" method="POST" class="inline-flex">
                    @csrf
                    @if (count($editApprovalWarnings) > 0)
                        <input type="hidden" name="accept_editorial_warnings" value="1">
                    @endif
                    <x-button type="submit" size="sm" :color="count($editApprovalWarnings) > 0 ? 'warning' : 'success'">
                        {{ count($editApprovalWarnings) > 0 ? 'Aprobar y publicar con advertencias' : 'Aprobar y publicar' }}
                    </x-button>
                </form>
            </div>
        @endif
    </div>

    <div class="mt-6">
        @include('admin.partials.press-material-links-panel', [
            'links' => \Illuminate\Support\Facades\Schema::hasTable('press_material_links')
                ? $newRelease->pressMaterialLinks()->orderBy('id')->get()
                : collect(),
            'deliveryLabel' => 'este lanzamiento',
        ])
    </div>
</x-layouts.admin>
