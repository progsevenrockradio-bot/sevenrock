<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Console\Commands\CleanupLocalPodcastsCommand;
use App\Events\PodcastProcessed;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessMp3Job;
use App\Jobs\UploadArchiveOrgJob;
use App\Jobs\UploadRadiobossJob;
use App\Models\ExternalProgramDelivery;
use App\Models\ExternalProgramSetting;
use App\Models\MasterProgram;
use App\Models\MasterProgramEmision;
use App\Models\RadioProgram;
use App\Models\ThemeSetting;
use App\Services\PodcastPipelineAuditService;
use App\Services\FileUploadService;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class PodcastUploadController extends Controller
{
    public function manual(): View
    {
        return view('admin.podcast-uploads-manual', $this->manualViewData());
    }

    public function manualPdf(): Response
    {
        $options = new Options();
        $options->setIsRemoteEnabled(true);
        $options->set('isHtml5ParserEnabled', true);

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('admin.podcast-uploads-manual-pdf', $this->manualViewData())->render());
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="seven-rock-radio-podcast-uploads-manual.pdf"',
        ]);
    }

    public function index(): View
    {
        $masterPrograms = MasterProgram::adminListing();
        $masterPrograms->loadMissing('emisiones');

        $dayTabs = [
            'LUNES' => 'Lunes',
            'MARTES' => 'Martes',
            'MIERCOLES' => 'Miércoles',
            'JUEVES' => 'Jueves',
            'VIERNES' => 'Viernes',
            'SABADO' => 'Sábado',
            'DOMINGO' => 'Domingo',
        ];

        $maxEpisodes = RadioProgram::query()
            ->excludingCancelled()
            ->select('master_program_id')
            ->selectRaw('MAX(numero_episodio) as max_ep')
            ->whereNotNull('master_program_id')
            ->groupBy('master_program_id')
            ->pluck('max_ep', 'master_program_id')
            ->toArray();

        $masterPrograms->each(static function (MasterProgram $program) use ($maxEpisodes): void {
            $program->next_episode_suggested = max(1, ($maxEpisodes[$program->id] ?? 0) + 1);
            $program->next_emission_info = $program->calculateNextEmission();
        });

        $programsByDay = collect($dayTabs)
            ->mapWithKeys(function (string $label, string $day) use ($masterPrograms): array {
                $dayEntries = collect();

                foreach ($masterPrograms as $program) {
                    $emisiones = $program->emisiones;

                    if ($emisiones->isNotEmpty()) {
                        // Si tiene emisiones configuradas, tomamos ÚNICAMENTE las activas del día correspondiente.
                        // Si todas las emisiones están inactivas, NO se recurre al horario base (emisión desactivada explícitamente).
                        $activePassesForDay = $emisiones->where('activo', true)
                            ->filter(fn ($em) => strtoupper(trim((string) $em->dia_semana)) === $day)
                            ->sortBy(fn ($em) => (string) ($em->hora_inicio ?? '99:99:99'))
                            ->values();

                        if ($activePassesForDay->isNotEmpty()) {
                            $earliestPass = $activePassesForDay->first();
                            $earliestTime = (string) ($earliestPass->hora_inicio ?? '99:99:99');

                            $dayEntries->push([
                                'program' => $program,
                                'sort_time' => $earliestTime,
                            ]);
                        }
                    } else {
                        // Retrocompatibilidad: programas históricos sin ninguna emisión configurada en master_program_emisiones
                        $baseDay = strtoupper(trim((string) $program->dia_transmision));
                        if ($baseDay === $day) {
                            $baseTime = (string) ($program->hora_transmision ?? '99:99:99');
                            $dayEntries->push([
                                'program' => $program,
                                'sort_time' => $baseTime,
                            ]);
                        }
                    }
                }

                // Ordenar por hora de pase del día (ascendente) y luego por nombre
                $sorted = $dayEntries->sortBy([
                    fn ($a, $b) => strcmp((string) $a['sort_time'], (string) $b['sort_time']),
                    fn ($a, $b) => strnatcasecmp((string) $a['program']->name, (string) $b['program']->name),
                ])->pluck('program')->values();

                return [
                    $day => $sorted,
                ];
            });

        $selectedProgramId = old('master_program_id');
        $suggestedEpisodeNumber = '';
        if ($selectedProgramId) {
            $suggestedEpisodeNumber = max(
                1,
                ((int) RadioProgram::query()->excludingCancelled()->where('master_program_id', (int) $selectedProgramId)->max('numero_episodio')) + 1
            );
        }

        $pendingExternalDeliveries = collect();
        $resolvedExternalDeliveries = collect();
        $pendingExternalDeliveriesCount = 0;

        if (Schema::hasTable('external_program_deliveries')) {
            $pendingExternalDeliveries = ExternalProgramDelivery::query()
                ->with(['masterProgram', 'resolvedByUser'])
                ->activePending()
                ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('expires_at', 'asc')
                ->orderByDesc('received_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get();

            $pendingExternalDeliveriesCount = $pendingExternalDeliveries->count();

            $resolvedExternalDeliveries = ExternalProgramDelivery::query()
                ->with(['masterProgram', 'resolvedByUser'])
                ->resolved()
                ->orderByDesc('resolved_at')
                ->orderByDesc('id')
                ->limit(40)
                ->get();
        }

        $externalReceptionSettings = [
            'mailbox_email' => ExternalProgramSetting::getValue('mailbox_email')
                ?: (string) config('services.external_programs.mailbox', ''),
            'telegram_chat_id' => ExternalProgramSetting::getValue('telegram_chat_id')
                ?: (string) config('services.external_programs.telegram_chat_id', ''),
            'since_date' => ExternalProgramSetting::getValue('since_date')
                ?: (string) config('services.external_programs.since_date', ''),
            'has_telegram_token' => filled(config('services.external_programs.telegram_bot_token')),
        ];

        return view('admin.podcast-uploads.index', [
            'dayTabs' => $dayTabs,
            'programsByDay' => $programsByDay,
            'activeDay' => $this->currentDayKey(),
            'suggestedEpisodeNumber' => $suggestedEpisodeNumber,
            'recentUploads' => $this->recentUploads(),
            'recentPublishedUploads' => $this->recentPublishedUploads(),
            'allMasterPrograms' => $masterPrograms,
            'pendingExternalDeliveries' => $pendingExternalDeliveries,
            'resolvedExternalDeliveries' => $resolvedExternalDeliveries,
            'pendingExternalDeliveriesCount' => $pendingExternalDeliveriesCount,
            'externalReceptionSettings' => $externalReceptionSettings,
        ]);
    }

    public function published(): View
    {
        return view('admin.podcast-uploads-published', [
            'recentPublishedUploads' => $this->recentPublishedUploads(),
        ]);
    }

    public function publishedPrint(): View
    {
        return view('admin.podcast-uploads-published-print', [
            'recentPublishedUploads' => $this->recentPublishedUploads(),
        ]);
    }

    public function toggleConductorPortal(Request $request): RedirectResponse
    {
        $current = filter_var(
            ExternalProgramSetting::getValue('conductor_portal_enabled', '1'),
            FILTER_VALIDATE_BOOLEAN
        );
        $next = ! $current;
        ExternalProgramSetting::setValue('conductor_portal_enabled', $next ? '1' : '0');

        return back()->with(
            'status',
            $next
                ? 'Portal de productores habilitado.'
                : 'Portal de productores desactivado. Las demás funciones (subida admin, recepción externa, RadioBOSS, Archive.org y DV-1) continúan operando con normalidad.'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function manualViewData(): array
    {
        $themeSettings = ThemeSetting::current();

        return [
            'themeSettings' => $themeSettings,
            'themeAppearance' => [
                'admin_texts' => $themeSettings->adminTexts(),
            ],
            'dayTabs' => [
                'LUNES' => 'Lunes',
                'MARTES' => 'Martes',
                'MIERCOLES' => 'Miércoles',
                'JUEVES' => 'Jueves',
                'VIERNES' => 'Viernes',
                'SABADO' => 'Sábado',
                'DOMINGO' => 'Domingo',
            ],
        ];
    }

    public function recentUploadsFragment(): View
    {
        return view('admin.podcast-uploads.partials.recent-uploads', [
            'recentUploads' => $this->recentUploads(),
        ]);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $data = $request->validate([
            'master_program_id' => ['required', 'integer', 'exists:master_programs,id'],
            'numero_episodio' => [
                'nullable',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || $value === '' || $value === []) {
                        return;
                    }
                    $clean = trim((string) $value);
                    if ($clean === '') {
                        return;
                    }
                    if (! preg_match('/^\\d+$/', $clean)) {
                        $fail('El n' . chr(250) . 'mero de episodio debe ser un n' . chr(250) . 'mero entero.');
                    }
                },
            ],
            'live_title' => ['required', 'string', 'max:255'],
            'fecha_emision' => ['nullable', 'date'],
            'fecha_emision_manual' => ['nullable', 'boolean'],
            'biografia_invitado' => ['nullable', 'string', 'max:255'],
            'resena' => ['nullable', 'string'],
            'imagen_episodio_url' => ['nullable', 'url', 'max:255'],
            'imagen_episodio_file' => ['nullable', 'file', 'image', 'max:10240'],
            'sync_archive_org' => ['nullable', 'boolean'],
            'download_processed_mp3' => ['nullable', 'boolean'],
            'r2_key' => ['nullable', 'string', 'max:255'],
            'chunked_key' => ['nullable', 'string', 'max:255'],
            'archivo_mp3' => [
                'required_without_all:r2_key,chunked_key',
                'nullable',
                'file',
                'max:512000',
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    if ($request->filled('r2_key') || $request->filled('chunked_key')) {
                        return;
                    }
                    if (! $value instanceof UploadedFile) {
                        $fail('El archivo MP3 no es válido.');

                        return;
                    }

                    $extension = strtolower((string) $value->getClientOriginalExtension());
                    $mimeType = strtolower((string) $value->getMimeType());

                    if ($extension !== 'mp3' && ! in_array($mimeType, ['audio/mpeg', 'audio/mp3'], true)) {
                        $fail('El archivo debe ser un MP3 válido.');
                    }
                },
            ],
        ], [
            'master_program_id.required' => 'Debes seleccionar un programa maestro.',
            'master_program_id.exists' => 'El programa maestro seleccionado ya no existe.',
            'live_title.required' => 'El título del episodio es obligatorio.',
            'live_title.max' => 'El título del episodio no puede superar 255 caracteres.',
            'fecha_emision.required' => 'La fecha de emisión es obligatoria.',
            'fecha_emision.date' => 'La fecha de emisión no tiene un formato válido.',
            'imagen_episodio_url.url' => 'La URL de la imagen no tiene un formato válido.',
            'imagen_episodio_url.max' => 'La URL de la imagen no puede superar 255 caracteres.',
            'imagen_episodio_file.image' => 'El archivo de imagen debe ser una imagen válida.',
            'imagen_episodio_file.max' => 'La imagen no puede superar 10 MB.',
            'archivo_mp3.required_without_all' => 'Debes seleccionar un archivo MP3.',
            'archivo_mp3.required_without' => 'Debes seleccionar un archivo MP3.',
            'archivo_mp3.file' => 'El archivo MP3 no es válido.',
            'archivo_mp3.max' => 'El archivo MP3 no puede superar 500 MB.',
        ]);

        $master = MasterProgram::query()->with('emisiones')->findOrFail((int) $data['master_program_id']);

        // Resolver fecha de emisión de forma coherente con el formulario:
        // - Si el usuario envió una fecha (manual o confirmada), se conserva.
        // - Si viene vacía, se calcula la próxima emisión prevista del programa maestro.
        // - Si falta configuración del horario, se informa explícitamente (nunca se sustituye por hoy).
        $rawFechaEmision = trim((string) ($data['fecha_emision'] ?? ''));
        if ($rawFechaEmision !== '') {
            $resolvedFechaEmision = Carbon::parse($rawFechaEmision)->toDateString();
        } else {
            $nextEmission = $master->calculateNextEmission();
            if (($nextEmission['status'] ?? '') !== 'ok' || empty($nextEmission['date'])) {
                return back()->withInput()->withErrors([
                    'fecha_emision' => (string) ($nextEmission['label'] ?? 'Falta configurar el horario del programa maestro. Indica la fecha de emisión manualmente.'),
                ]);
            }
            $resolvedFechaEmision = (string) $nextEmission['date'];
        }
        $data['fecha_emision'] = $resolvedFechaEmision;

        // Protección contra transferencias concurrentes del mismo programa
        $programLock = Cache::lock("podcast_upload_master_{$master->id}", 60);
        if (! $programLock->get()) {
            return back()->withInput()->withErrors([
                'archivo_mp3' => 'Ya hay una subida en curso para este programa. Espera a que finalice antes de iniciar otra.',
            ]);
        }

        try {
            $isR2 = $request->filled('r2_key');
            $isChunked = $request->filled('chunked_key');

            if ($isR2) {
                $rawPath = trim((string) $request->input('r2_key'));
                $disk = 'r2';
            } elseif ($isChunked) {
                $chunkedKey = trim((string) $request->input('chunked_key'));
                if (! Storage::disk('public')->exists($chunkedKey)) {
                    return back()->withInput()->withErrors(['archivo_mp3' => 'El archivo subido por partes no se encuentra en el servidor.']);
                }
                $rawPath = $chunkedKey;
                $disk = 'public';
            } else {
                $rawFileName = $this->buildRawFileName($data);
                $rawPath = $this->storeRawMp3(
                    $request->file('archivo_mp3'),
                    $rawFileName,
                );
                $disk = 'public';

                if ($rawPath === '') {
                    return back()->withInput()->withErrors(['archivo_mp3' => 'No se pudo guardar el archivo localmente.']);
                }
            }

            // Protección contra subidas duplicadas del mismo archivo exacto
            if ($rawPath !== '' && RadioProgram::query()->where('archivo_mp3', $rawPath)->exists()) {
                return back()->withInput()->withErrors([
                    'archivo_mp3' => 'Este archivo de audio ya fue subido y asignado a una emisión anteriormente.',
                ]);
            }

        $durationSeconds = 0;
        $realFileDurationSeconds = null;
        $localFilePath = null;

        if ($isChunked) {
            $localFilePath = Storage::disk('public')->path($rawPath);
        } elseif (! $isR2 && $request->hasFile('archivo_mp3')) {
            $localFilePath = $request->file('archivo_mp3')->getRealPath();
        }

        if ($localFilePath && file_exists($localFilePath)) {
            try {
                $className = class_exists('\\getID3') ? '\\getID3' : (class_exists('\\JamesHeinrich\\GetID3\\GetID3') ? '\\JamesHeinrich\\GetID3\\GetID3' : null);
                if ($className) {
                    /** @var mixed $getID3 */
                    $getID3 = new $className();
                    $fileInfo = $getID3->analyze($localFilePath);
                    if (isset($fileInfo['playtime_seconds']) && is_numeric($fileInfo['playtime_seconds'])) {
                        $realFileDurationSeconds = (int) round((float) $fileInfo['playtime_seconds']);
                        // Se suman 5 minutos (300 segundos) adicionales según solicitud del usuario para radio_programs.
                        $durationSeconds = $realFileDurationSeconds + 300;
                    }
                }
            } catch (Throwable) {
                // Ignore duration read failures
            }
        }

        if ($realFileDurationSeconds !== null && $realFileDurationSeconds > 0) {
            MasterProgramEmision::syncRealDurationForMaster($master, (string) ($data['fecha_emision'] ?? ''), $realFileDurationSeconds);
        }

        $imagePath = $this->resolveEpisodeImageValue($request, $master, $data);
        $manualEpisodeNumber = isset($data['numero_episodio']) && $data['numero_episodio'] !== ''
            ? max(1, (int) $data['numero_episodio'])
            : null;

        // Protección contra duplicados por número de episodio en el mismo programa
        if ($manualEpisodeNumber !== null) {
            $existingEpisode = RadioProgram::query()
                ->where('master_program_id', $master->id)
                ->where('numero_episodio', $manualEpisodeNumber)
                ->first();
            if ($existingEpisode) {
                return back()->withInput()->withErrors([
                    'numero_episodio' => "El episodio #{$manualEpisodeNumber} de {$master->nombre} ya existe en el sistema.",
                ]);
            }
        }

        $syncArchiveOrg = $request->boolean('sync_archive_org', $master->sync_archive_org ?? true);
        $pipelineAction = strtolower(trim((string) $request->input('pipeline_action', 'process')));
        $shouldProcessPipeline = $pipelineAction !== 'save';

        $authenticatedUserId = Auth::id();
        $authenticatedUserName = Auth::user()?->name;

        $radioProgram = RadioProgram::withoutEvents(function () use ($master, $data, $rawPath, $disk, $syncArchiveOrg, $imagePath, $manualEpisodeNumber, $shouldProcessPipeline, $durationSeconds, $authenticatedUserId): RadioProgram {
            $radioBossaStatus = $shouldProcessPipeline ? 'radioboss_pending' : 'skipped';
            $archiveStatus = $shouldProcessPipeline ? 'archive_pending' : 'skipped';
            $deliveryStatus = $shouldProcessPipeline ? 'delivery_pending' : 'skipped';
            $statusMessage = $shouldProcessPipeline
                ? 'Episodio recibido. Procesamiento en segundo plano.'
                : 'Episodio guardado como borrador. Pendiente de procesar.';

            return RadioProgram::query()->create([
                'master_program_id' => $master->id,
                'submitted_by_user_id' => $authenticatedUserId,
                'titulo_programa' => (string) $master->nombre,
                'conductor' => (string) $master->conductor,
                'numero_episodio' => $manualEpisodeNumber ?? $this->nextEpisodeNumber($master),
                'fecha_emision' => Carbon::parse($data['fecha_emision'])->toDateString(),
                'biografia_invitado' => trim((string) ($data['biografia_invitado'] ?? '')) ?: null,
                'resena' => trim((string) ($data['resena'] ?? '')) ?: null,
                'live_title' => (string) $data['live_title'],
                'live_description' => trim((string) ($data['resena'] ?? '')) ?: null,
                'comentario_episodio' => trim((string) ($data['resena'] ?? '')) ?: null,
                'duration_seconds' => $durationSeconds > 0 ? $durationSeconds : (int) ($master->duracion_minutos * 60),
                'archivo_mp3' => $rawPath,
                'archivo_mp3_disk' => $disk,
                'enviado_radioboss' => false,
                'radioboss_status' => $radioBossaStatus,
                'sync_archive_org' => $syncArchiveOrg,
                'editorial_status' => RadioProgram::EDITORIAL_STATUS_NOT_REQUIRED,
                'editorial_version' => 1,
                'editorial_approved_version' => 1,
                'archive_org_status' => $archiveStatus,
                'delivery_status' => $deliveryStatus,
                'status_message' => $statusMessage,
                'processing_started_at' => $shouldProcessPipeline ? now() : null,
                'processing_finished_at' => null,
                'radioboss_started_at' => null,
                'radioboss_finished_at' => null,
                'archive_started_at' => null,
                'archive_finished_at' => null,
                'radioboss_notification_sent_at' => null,
                'archive_notification_sent_at' => null,
                'imagen_episodio' => $imagePath,
                'caratula_programa' => (string) $master->caratula_url,
                'ruta_ftp_radioboss' => (string) $master->ruta_ftp,
                'dia_transmision' => (string) $master->dia_transmision,
                'genero_musical' => (string) $master->genero,
                'email_notificacion' => (string) ($master->email_notificacion ?? ''),
                'delivery_metadata' => [
                    'preserve_local_copy' => false,
                    'storage_folder' => $master->resolveStorageFolder(),
                    'pipeline' => $shouldProcessPipeline ? 'event-driven' : 'save-only',
                    'source' => 'admin-podcast-uploads',
                ],
            ]);
        });

        app(PodcastPipelineAuditService::class)->record(
            $radioProgram,
            'UPLOAD_RECEIVED',
            'El episodio fue recibido desde el panel administrativo.',
            [
                'source' => 'admin-podcast-uploads',
                'submitted_by_user_id' => $authenticatedUserId,
                'submitted_by_user_name' => $authenticatedUserName,
                'should_process_pipeline' => $shouldProcessPipeline,
                'sync_archive_org' => $syncArchiveOrg,
            ]
        );

        $message = 'Episodio guardado correctamente.';
        if ($shouldProcessPipeline) {
            $this->dispatchPodcastPipeline(
                radioProgram: $radioProgram->fresh(['masterProgram']) ?? $radioProgram,
                sourcePath: $rawPath,
                preserveLocalCopy: false,
                dispatchNextJobs: true,
            );

            $message = 'Episodio recibido. El procesamiento continúa en segundo plano.';
        } else {
            $message = 'Episodio guardado como borrador. El pipeline no se ha iniciado.';
        }

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => $message,
                    'redirect_url' => route('admin.podcast-uploads.index'),
                    'pipeline_action' => $shouldProcessPipeline ? 'process' : 'save',
                ], $shouldProcessPipeline ? 202 : 201);
            }

            return back()->with('status', $message);
        } finally {
            $programLock->release();
        }
    }

    public function retry(Request $request, RadioProgram $radioProgram): RedirectResponse
    {
        if (blank($radioProgram->archivo_mp3)) {
            return back()->with('status', 'Ese episodio no tiene un MP3 local asociado.');
        }

        try {
            Cache::put(
                CleanupLocalPodcastsCommand::activeAccessCacheKey((int) $radioProgram->id),
                now()->toIso8601String(),
                now()->addMinutes(15)
            );

            $target = (string) $request->input('target', 'all');

            if ($target === 'notifications') {
                $notificationsSent = [];
                if ($radioProgram->radioboss_status === 'radioboss_verified' && $radioProgram->radioboss_notification_sent_at === null) {
                    \App\Events\PodcastRadiobossUploaded::dispatch($radioProgram->id);
                    $notificationsSent[] = 'RadioBOSS';
                }
                if (in_array($radioProgram->archive_org_status, ['archive_verified', 'archive_pending_indexing'], true) && $radioProgram->archive_notification_sent_at === null) {
                    \App\Events\PodcastArchiveUploaded::dispatch($radioProgram->id);
                    $notificationsSent[] = 'Archive.org';
                }

                if ($notificationsSent !== []) {
                    return back()->with('status', 'Reintentando notificación para: ' . implode(', ', $notificationsSent) . '.');
                }

                return back()->with('status', 'Las notificaciones ya fueron aceptadas por el servidor de correo o no aplican.');
            }

            $retryPlan = $this->buildSelectiveRetryPlan($radioProgram, $target);

            if ($retryPlan['jobs'] === []) {
                return back()->with('status', $retryPlan['message'] ?: 'No hay tareas que reprocesar.');
            }

            // Actualizar estados a pendiente inmediatamente para reflejar el trabajo en la UI
            $updates = [];
            foreach ($retryPlan['jobs'] as $job) {
                if ($job instanceof ProcessMp3Job) {
                    $updates['processing_started_at'] = $radioProgram->processing_started_at ?? now();
                    $updates['processing_finished_at'] = null;
                    $updates['enviado_radioboss'] = false;
                    $updates['delivery_last_error'] = null;
                    if (in_array($target, ['all', 'radioboss'], true)) {
                        $updates['radioboss_last_error'] = null;
                    }
                    if (in_array($target, ['all', 'archive'], true)) {
                        $updates['archive_org_last_error'] = null;
                    }
                }
                if ($job instanceof UploadRadiobossJob) {
                    $updates['radioboss_status'] = 'radioboss_pending';
                    $updates['radioboss_last_error'] = null;
                    $updates['enviado_radioboss'] = false;
                }
                if ($job instanceof UploadArchiveOrgJob) {
                    $updates['archive_org_status'] = 'archive_pending';
                    $updates['archive_org_last_error'] = null;
                }
            }
            if ($updates !== []) {
                $updates['status_message'] = 'Procesando reintento solicitado desde el panel...';
                $updates['delivery_status'] = 'delivery_pending';
                // Preservar cualquier metadata que haya establecido buildSelectiveRetryPlan
                $freshMeta = $radioProgram->fresh()?->delivery_metadata;
                if ($freshMeta !== null) {
                    $updates['delivery_metadata'] = $freshMeta;
                }
                $radioProgram = $radioProgram->fresh() ?? $radioProgram;
                $radioProgram->forceFill($updates)->saveQuietly();
            }

            foreach ($retryPlan['jobs'] as $job) {
                app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch($job);
            }
        } catch (Throwable $exception) {
            return back()->with('status', 'El reintento falló: ' . $exception->getMessage());
        }

        return back()->with('status', $retryPlan['message']);
    }

    public function download(RadioProgram $radioProgram): Response|RedirectResponse
    {
        $path = trim((string) $radioProgram->archivo_mp3);
        if ($path === '') {
            return back()->with('status', 'No existe un MP3 local listo para descargar.');
        }

        Cache::put(
            CleanupLocalPodcastsCommand::activeAccessCacheKey((int) $radioProgram->id),
            now()->toIso8601String(),
            now()->addMinutes(15)
        );

        $downloadName = $radioProgram->readableDownloadFilename();
        $normalizedPath = ltrim(str_replace('\\', '/', $path), '/');
        $disk = app(FileUploadService::class)->detectDisk($normalizedPath, (string) $radioProgram->archivo_mp3_disk);

        if ($disk === 'public') {
            if (! Storage::disk('public')->exists($normalizedPath)) {
                return back()->with('status', 'No existe un MP3 local listo para descargar.');
            }

            return response()->download(Storage::disk('public')->path($normalizedPath), $downloadName);
        }

        $localPath = app(FileUploadService::class)->localPath($normalizedPath, $disk);
        if ($localPath === null || ! is_file($localPath)) {
            return back()->with('status', 'No existe un MP3 disponible para descargar.');
        }

        $isTemporaryDownload = str_starts_with($localPath, storage_path('app/tmp/'));

        if (PHP_OS_FAMILY === 'Windows' && ! is_readable($localPath)) {
            return response()->streamDownload(function () use ($localPath, $isTemporaryDownload) {
                $stream = @fopen($localPath, 'rb');
                if (is_resource($stream)) {
                    fpassthru($stream);
                    fclose($stream);
                }
                if ($isTemporaryDownload && is_file($localPath)) {
                    @unlink($localPath);
                }
            }, $downloadName, [
                'Content-Type' => 'audio/mpeg',
            ]);
        }

        return response()->download($localPath, $downloadName)->deleteFileAfterSend($isTemporaryDownload);
    }

    public function destroy(int $id): RedirectResponse
    {
        $radioProgram = RadioProgram::query()->findOrFail($id);

        try {
            $localCopyPath = $this->normalizeStoragePath(data_get($radioProgram->delivery_metadata, 'local_copy_path'));
            $pathsToDelete = array_values(array_unique(array_filter([
                $this->normalizeStoragePath($radioProgram->archivo_mp3),
                $localCopyPath,
                $this->normalizeStoragePath($radioProgram->imagen_episodio),
            ])));

            foreach ($pathsToDelete as $path) {
                app(FileUploadService::class)->delete($path, (string) $radioProgram->archivo_mp3_disk);
                if (Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            }

            $radioProgram->delete();
        } catch (Throwable $exception) {
            return back()->with('status', 'No se pudo eliminar el episodio: ' . $exception->getMessage());
        }

        return redirect()
            ->route('admin.podcast-uploads.index')
            ->with('status', 'Episodio eliminado correctamente.');
    }

    /**
     * Dispara la cadena de micro-tareas del podcast.
     */
    private function dispatchPodcastPipeline(
        RadioProgram $radioProgram,
        string $sourcePath,
        bool $preserveLocalCopy,
        bool $dispatchNextJobs,
    ): void {
        $audioSource = $radioProgram->fresh(['masterProgram']) ?? $radioProgram;

        ProcessMp3Job::dispatch(
            $audioSource,
            $sourcePath,
            $preserveLocalCopy,
            Auth::id(),
            Auth::user()?->name,
            Auth::user()?->email,
            $dispatchNextJobs,
        );
    }

    /**
     * @return array{jobs: array<int, object>, message: string}
     */
    private function buildSelectiveRetryPlan(RadioProgram $radioProgram, string $target = 'all'): array
    {
        $jobs = [];
        $labels = [];

        $storedPath = ltrim(str_replace('\\', '/', trim((string) ($radioProgram->archivo_mp3 ?? ''))), '/');
        $needsProcessing = $storedPath !== '' && ! $radioProgram->hasPreparedBroadcastAudio();

        if ($needsProcessing) {
            $normalizedTarget = in_array($target, ['all', 'process', 'radioboss', 'archive'], true) ? $target : 'all';
            $dispatchNextJobs = $normalizedTarget !== 'process';

            $radioProgram = $radioProgram->fresh() ?? $radioProgram;
            $metadata = (array) ($radioProgram->delivery_metadata ?? []);
            $metadata['requested_distribution_target'] = $dispatchNextJobs ? $normalizedTarget : 'none';
            \Illuminate\Support\Facades\DB::table('radio_programs')
                ->where('id', $radioProgram->id)
                ->update(['delivery_metadata' => json_encode($metadata)]);

            $audioSource = $radioProgram->fresh(['masterProgram']) ?? $radioProgram;
            $jobs[] = new ProcessMp3Job(
                $audioSource,
                $storedPath,
                false,
                Auth::id(),
                Auth::user()?->name,
                Auth::user()?->email,
                $dispatchNextJobs,
            );

            $targetLabel = match ($normalizedTarget) {
                'radioboss' => 'Etiquetado MP3, R2 y RadioBOSS',
                'archive' => 'Etiquetado MP3, R2 y Archive.org',
                'process' => 'Etiquetado MP3 y R2',
                default => 'Etiquetado MP3, R2, RadioBOSS, Archive.org',
            };

            return [
                'jobs' => $jobs,
                'message' => "Procesando reintento para: {$targetLabel}.",
            ];
        }

        $isAudioDistributed = $radioProgram->radioboss_status === 'radioboss_verified'
            && in_array($radioProgram->archive_org_status, ['archive_verified', 'archive_skipped'], true);

        if ($target === 'all' && $isAudioDistributed) {
            if ($radioProgram->radioboss_notification_sent_at === null || $radioProgram->archive_notification_sent_at === null) {
                if ($radioProgram->radioboss_notification_sent_at === null) {
                    \App\Events\PodcastRadiobossUploaded::dispatch($radioProgram->id);
                    $labels[] = 'correo RadioBOSS';
                }
                if ($radioProgram->archive_notification_sent_at === null) {
                    \App\Events\PodcastArchiveUploaded::dispatch($radioProgram->id);
                    $labels[] = 'correo Archive.org';
                }

                return [
                    'jobs' => [],
                    'message' => 'Audio ya verificado. Se reintentaron notificaciones pendientes: ' . implode(', ', $labels) . '.',
                ];
            }

            if ($radioProgram->delivery_status !== 'delivery_verified') {
                \App\Events\PodcastDeliveryVerified::dispatch($radioProgram->id);

                return [
                    'jobs' => [],
                    'message' => 'Audio y notificaciones verificadas. Finalizando entrega.',
                ];
            }

            return [
                'jobs' => [],
                'message' => 'El episodio ya se encuentra totalmente verificado y distribuido.',
            ];
        }

        $radiobossStatus = trim((string) ($radioProgram->radioboss_status ?? ''));
        $archiveStatus = trim((string) ($radioProgram->archive_org_status ?? ''));

        $retryRadioboss = ! in_array($radiobossStatus, ['radioboss_verified'], true);
        $retryArchive = ! in_array($archiveStatus, ['archive_verified'], true);

        // Lógica manual basada en target
        if ($target === 'radioboss') {
            $retryRadioboss = true;
            $retryArchive = false;
        } elseif ($target === 'archive') {
            $retryRadioboss = false;
            $retryArchive = true;
        } elseif ($target === 'all') {
            $retryRadioboss = true;
            $retryArchive = true;
        } elseif (! $retryRadioboss && ! $retryArchive) {
            // Fallback si no hay errores y no especificó target, forzamos ambos
            $retryRadioboss = true;
            $retryArchive = true;
        }

        if ($retryRadioboss) {
            $jobs[] = new UploadRadiobossJob($radioProgram->id);
            $labels[] = 'RadioBOSS';
        }

        if ($retryArchive) {
            $jobs[] = new UploadArchiveOrgJob($radioProgram->id);
            $labels[] = 'Archive.org';
        }

        $message = $labels !== []
            ? 'Procesando reintento para: ' . implode(', ', $labels) . '.'
            : 'No hay tareas que reprocesar.';

        return [
            'jobs' => $jobs,
            'message' => $message,
        ];
    }

    private function buildRawFileName(array $data): string
    {
        $date = Carbon::parse((string) $data['fecha_emision'])->format('Y-m-d');
        $slug = Str::slug((string) $data['live_title'], '-');
        if ($slug === '') {
            $slug = 'episode';
        }

        return trim(sprintf('%s-%s-%s.mp3', $date, $slug, Str::lower(Str::uuid()->toString())), '-');
    }

    private function storeRawMp3(?UploadedFile $file, string $fileName): string
    {
        if ($file === null || ! $file->isValid()) {
            return '';
        }

        $stored = Storage::disk('public')->putFileAs('podcast-inbox', $file, $fileName);

        return is_string($stored) ? trim($stored, '/') : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resolveEpisodeImageValue(Request $request, MasterProgram $master, array $data): ?string
    {
        if ($request->hasFile('imagen_episodio_file')) {
            $file = $request->file('imagen_episodio_file');
            if ($file !== null && $file->isValid()) {
                $date = Carbon::parse($data['fecha_emision'])->format('Y-m-d');
                $slug = Str::slug((string) $data['live_title'], '-');
                if ($slug === '') {
                    $slug = Str::slug((string) $master->nombre, '-');
                }

                $extension = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg'));
                $imageName = trim(sprintf('%s-%s-cover-%s.%s', $date, $slug !== '' ? $slug : 'cover', Str::lower(Str::uuid()->toString()), $extension), '-');
                $stored = Storage::disk('public')->putFileAs('podcast-inbox/covers', $file, $imageName);

                if (is_string($stored) && $stored !== '') {
                    return trim($stored, '/');
                }
            }
        }

        $imageUrl = trim((string) ($data['imagen_episodio_url'] ?? ''));

        return $imageUrl !== '' ? $imageUrl : null;
    }

    private function normalizeStoragePath(mixed $path): ?string
    {
        $path = trim((string) $path);
        if ($path === '' || str_contains($path, '://')) {
            return null;
        }

        return ltrim(str_replace('\\', '/', $path), '/');
    }

    private function nextEpisodeNumber(MasterProgram $master): int
    {
        $max = (int) RadioProgram::query()
            ->excludingCancelled()
            ->where('master_program_id', $master->id)
            ->max('numero_episodio');

        return max(1, $max + 1);
    }

    private function currentDayKey(): string
    {
        return match (Carbon::now(config('app.timezone'))->dayOfWeekIso) {
            1 => 'LUNES',
            2 => 'MARTES',
            3 => 'MIERCOLES',
            4 => 'JUEVES',
            5 => 'VIERNES',
            6 => 'SABADO',
            7 => 'DOMINGO',
            default => 'LUNES',
        };
    }

    /**
     * @return \Illuminate\Support\Collection<int, RadioProgram>
     */
    private function recentUploads()
    {
        $date = request('date');
        
        $query = RadioProgram::query()
            ->orderByRaw(
                "CASE
                    WHEN COALESCE(radioboss_status, '') = 'skipped'
                     AND COALESCE(archive_org_status, '') = 'skipped'
                     AND COALESCE(delivery_status, '') = 'skipped'
                    THEN 0
                    ELSE 1
                 END"
            )
            ->latest('id');

        if ($date) {
            $query->whereDate('created_at', $date)
                  ->orWhereDate('fecha_emision', $date);
        } else {
            // Default: last 2 days
            $query->where('created_at', '>=', Carbon::now()->subDays(2)->startOfDay());
        }

        $uploads = $query->paginate(20)->withQueryString();
        $uploads->setPath(route('admin.podcast-uploads.index'));

        if (Schema::hasTable('master_programs')) {
            $uploads->load('masterProgram');
            return $uploads;
        }

        $uploads->getCollection()->each(static function (RadioProgram $upload): void {
            $upload->setRelation('masterProgram', null);
        });

        return $uploads;
    }

    /**
     * @return \Illuminate\Support\Collection<int, RadioProgram>
     */
    private function recentPublishedUploads()
    {
        $uploads = RadioProgram::query()
            ->where('delivery_status', 'delivery_verified')
            ->orderByDesc('delivery_verified_at')
            ->orderByDesc('id')
            ->limit(6)
            ->get();

        if (Schema::hasTable('master_programs')) {
            $uploads->load('masterProgram');

            return $uploads;
        }

        return $uploads->each(static function (RadioProgram $upload): void {
            $upload->setRelation('masterProgram', null);
        });
    }
}
