<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MasterProgram;
use App\Models\RadioProgram;
use App\Support\PublicMediaUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class PublicPodcastEpisodeController extends Controller
{
    public function show(string $programSlug, int $episodeNumber): View
    {
        $master = $this->resolveMasterProgramBySlug($programSlug);
        $episode = $this->resolvePublishedEpisode($master, $episodeNumber);

        $this->incrementPublicMetric($episode, 'views_count', 'last_viewed_at');

        $coverUrl = PublicMediaUrl::normalizePublicUrl(
            $episode->imagen_episodio ?: $episode->caratula_programa ?: $master->cover_url ?: asset('assets/lucille/logo.png')
        );

        // Solo exponer audio definitivo procesado (nunca archivos originales de recepción/inbox)
        $audioPlaybackUrl = $this->resolveApprovedAudioPlaybackUrl($episode);

        // Otros programas activos para sección de descubrimiento
        $otherPrograms = MasterProgram::query()
            ->where('activo', true)
            ->where('id', '!=', $master->id)
            ->orderBy('nombre')
            ->take(4)
            ->get();

        return view('pages.public-podcast-episode', [
            'master' => $master,
            'episode' => $episode,
            'coverUrl' => $coverUrl,
            'audioPlaybackUrl' => $audioPlaybackUrl,
            'allowPublicDownload' => $episode->isPublicDownloadAllowed(),
            'otherPrograms' => $otherPrograms,
        ]);
    }

    public function download(Request $request, string $programSlug, int $episodeNumber): RedirectResponse
    {
        $master = $this->resolveMasterProgramBySlug($programSlug);
        $episode = $this->resolvePublishedEpisode($master, $episodeNumber);

        // 1. Verificar permiso administrativo específico de descarga pública (desactivado por defecto)
        if (! $episode->allow_public_download) {
            abort(403, 'La descarga pública está deshabilitada por administración para este episodio.');
        }

        // 2. Verificar que exista el MP3 definitivo aprobado en Cloudflare R2 (nunca archivos de recepción/inbox)
        $normalizedPath = ltrim(str_replace('\\', '/', trim((string) $episode->archivo_mp3)), '/');
        if (! $episode->isProcessedInR2() || ! RadioProgram::isProcessedStoragePath($normalizedPath)) {
            return $this->downloadUnavailableResponse(
                $request,
                $master,
                $episodeNumber,
                'El archivo MP3 definitivo aún no está disponible para descarga pública.'
            );
        }

        try {
            if (! Storage::disk('r2')->exists($normalizedPath)) {
                return $this->downloadUnavailableResponse(
                    $request,
                    $master,
                    $episodeNumber,
                    'El archivo de audio definitivo no se encontró en el almacenamiento en la nube.'
                );
            }

            $downloadFilename = $this->sanitizeDownloadFilename($episode->readableDownloadFilename());

            // URL temporal firmada directamente desde Cloudflare R2 sin pasar el audio por PHP
            $temporaryUrl = Storage::disk('r2')->temporaryUrl(
                $normalizedPath,
                now()->addMinutes(10),
                [
                    'ResponseContentDisposition' => sprintf('attachment; filename="%s"', $downloadFilename),
                    'ResponseContentType' => 'audio/mpeg',
                ]
            );
        } catch (Throwable $e) {
            Log::warning('Public podcast R2 temporary download URL failed', [
                'episode_id' => $episode->id,
                'program_id' => $master->id,
                'episode_number' => $episodeNumber,
                'error' => $e->getMessage(),
            ]);

            return $this->downloadUnavailableResponse(
                $request,
                $master,
                $episodeNumber,
                'No fue posible generar el enlace temporal de descarga en este momento. Inténtalo nuevamente en unos minutos.'
            );
        }

        // Registrar solicitud de descarga (sin afirmar descarga completada)
        $this->incrementPublicMetric($episode, 'download_requests_count', 'last_download_requested_at');

        return redirect()->away($temporaryUrl);
    }

    /**
     * Resuelve únicamente la última versión editorialmente aprobada y publicada para el enlace estable.
     * Ignora borradores, pendientes de revisión, cambios solicitados, retenidos y cancelados,
     * incluso si tienen un ID superior o comparten número con una entrega cancelada.
     */
    private function resolvePublishedEpisode(MasterProgram $master, int $episodeNumber): RadioProgram
    {
        /** @var RadioProgram|null $episode */
        $episode = RadioProgram::query()
            ->with(['masterProgram', 'submittedBy'])
            ->where('master_program_id', $master->id)
            ->where('numero_episodio', $episodeNumber)
            ->whereIn('editorial_status', [
                RadioProgram::EDITORIAL_STATUS_APPROVED,
                RadioProgram::EDITORIAL_STATUS_APPROVED_AUTONOMOUS,
            ])
            ->orderByRaw('COALESCE(editorial_approved_version, editorial_version, 1) DESC')
            ->orderByRaw('COALESCE(editorial_approved_at, updated_at, created_at) DESC')
            ->orderByDesc('id')
            ->first();

        if (! $episode) {
            abort(404, 'El episodio solicitado no está disponible públicamente o se encuentra pendiente de revisión editorial.');
        }

        return $episode;
    }

    private function resolveApprovedAudioPlaybackUrl(RadioProgram $episode): string
    {
        if (! $episode->isApproved()) {
            return '';
        }

        $normalizedPath = ltrim(str_replace('\\', '/', trim((string) ($episode->archivo_mp3 ?? ''))), '/');
        if ($normalizedPath === '' || ! RadioProgram::isProcessedStoragePath($normalizedPath)) {
            return '';
        }

        return $episode->audioPlaybackUrl();
    }

    private function downloadUnavailableResponse(
        Request $request,
        MasterProgram $master,
        int $episodeNumber,
        string $message
    ): RedirectResponse {
        if ($request->expectsJson()) {
            abort(404, $message);
        }

        return redirect()
            ->route('public.podcasts.episode', [
                'programSlug' => $master->publicSlug(),
                'episodeNumber' => $episodeNumber,
            ])
            ->with('download_error', $message);
    }

    private function sanitizeDownloadFilename(string $filename): string
    {
        $clean = str_replace(['"', "\r", "\n", '\\', '/'], '', trim($filename));
        if ($clean === '') {
            return 'episodio-sevenrockradio.mp3';
        }

        return str_ends_with(strtolower($clean), '.mp3') ? $clean : ($clean . '.mp3');
    }

    private function incrementPublicMetric(RadioProgram $episode, string $counterKey, string $timestampKey): void
    {
        try {
            $metadata = is_array($episode->delivery_metadata) ? $episode->delivery_metadata : [];
            $metrics = is_array($metadata['public_metrics'] ?? null) ? $metadata['public_metrics'] : [];
            $metrics[$counterKey] = ((int) ($metrics[$counterKey] ?? 0)) + 1;
            $metrics[$timestampKey] = now()->toIso8601String();
            $metadata['public_metrics'] = $metrics;

            $episode->forceFill(['delivery_metadata' => $metadata])->saveQuietly();
        } catch (Throwable) {
            // La métrica nunca debe interrumpir la visualización ni la descarga pública
        }
    }

    private function resolveMasterProgramBySlug(string $slug): MasterProgram
    {
        $normalizedSlug = Str::slug($slug);

        /** @var MasterProgram|null $program */
        $program = MasterProgram::query()
            ->where('storage_folder', $slug)
            ->orWhere('storage_folder', $normalizedSlug)
            ->first();

        if (! $program) {
            $programs = MasterProgram::all();
            foreach ($programs as $p) {
                if ($p->publicSlug() === $normalizedSlug || Str::slug($p->nombre) === $normalizedSlug) {
                    return $p;
                }
            }
        }

        if (! $program && is_numeric($slug)) {
            $program = MasterProgram::query()->find((int) $slug);
        }

        if (! $program) {
            abort(404, 'Programa maestro no encontrado.');
        }

        return $program;
    }
}
