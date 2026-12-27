<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\NewRelease;
use App\Models\ReleaseDataRequest;
use App\Services\ReleaseIntake\ReleaseDataRequestService;
use App\Services\ReleaseIntake\ReleaseSocialLinks;
use App\Support\ReleasePublicContentPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ReleaseCompletionController extends Controller
{
    public function edit(Request $request, string $token): View|Response
    {
        $dataRequest = ReleaseDataRequest::query()
            ->with('newRelease')
            ->where('token_hash', ReleaseDataRequest::hashToken($token))
            ->firstOrFail();

        if ($dataRequest->isCancelled() || $dataRequest->isExpired()) {
            if ($dataRequest->isExpired() && ! $dataRequest->isCancelled() && $dataRequest->status !== ReleaseDataRequest::STATUS_EXPIRED) {
                $dataRequest->update(['status' => ReleaseDataRequest::STATUS_EXPIRED]);
            }

            return response()->view('pages.release-completion-expired', [
                'dataRequest' => $dataRequest,
            ], 410);
        }

        $release = $dataRequest->newRelease;
        abort_if($release === null, 404);

        return view('pages.release-completion', [
            'dataRequest' => $dataRequest,
            'release' => $release,
            'requestedFields' => (array) $dataRequest->requested_fields,
            'remainingMissing' => $release->missingDataForRequest(),
            'releaseTypes' => NewRelease::RELEASE_TYPES,
            'submitUrl' => $request->fullUrl(),
        ]);
    }

    public function update(Request $request, string $token, ReleaseDataRequestService $service): RedirectResponse|Response
    {
        $dataRequest = ReleaseDataRequest::query()
            ->with('newRelease')
            ->where('token_hash', ReleaseDataRequest::hashToken($token))
            ->firstOrFail();

        if ($dataRequest->isCancelled() || $dataRequest->isExpired()) {
            if ($dataRequest->isExpired() && ! $dataRequest->isCancelled() && $dataRequest->status !== ReleaseDataRequest::STATUS_EXPIRED) {
                $dataRequest->update(['status' => ReleaseDataRequest::STATUS_EXPIRED]);
            }

            return response()->view('pages.release-completion-expired', [
                'dataRequest' => $dataRequest,
            ], 410);
        }

        $validated = $request->validate([
            'release_type' => ['nullable', Rule::in(array_keys(NewRelease::RELEASE_TYPES))],
            'released_at' => ['nullable', 'date'],
            'cover_permission_credit' => ['nullable', 'string', 'max:255'],
            'official_url' => ['nullable', 'url', 'max:1000'],
            'spotify_url' => ['nullable', 'url', 'max:2048'],
            'youtube_url' => ['nullable', 'url', 'max:2048'],
            'facebook_url' => ['nullable', 'url', 'max:2048'],
            'instagram_url' => ['nullable', 'url', 'max:2048'],
            'cover_image_file' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:6144'],
            'audio_file' => ['nullable', 'file', 'mimes:mp3,mpga,mpeg', 'max:20480'],
        ]);

        foreach (['spotify', 'youtube', 'facebook', 'instagram'] as $network) {
            $field = $network.'_url';
            if (filled($validated[$field] ?? null)) {
                $normalized = app(ReleaseSocialLinks::class)->normalize((string) $validated[$field], $network);
                if ($normalized === null) {
                    throw ValidationException::withMessages([$field => "Introduce un enlace directo válido de {$network}."]);
                }
                $validated[$field] = $normalized;
            }
        }

        if (filled($validated['official_url'] ?? null)) {
            $safeOfficial = ReleasePublicContentPolicy::filterOfficialPublicUrl((string) $validated['official_url']);
            if ($safeOfficial === null) {
                throw ValidationException::withMessages(['official_url' => 'El enlace oficial no es válido o apunta a un repositorio privado no admitido.']);
            }
            $validated['official_url'] = $safeOfficial;
        }

        $result = $service->applySubmission(
            $dataRequest,
            $validated,
            $request->file('cover_image_file'),
            $request->file('audio_file'),
            'web_form'
        );

        if (! ($result['ok'] ?? false)) {
            $status = (string) ($result['status'] ?? '');
            if (in_array($status, ['cancelled', 'expired'], true)) {
                return response()->view('pages.release-completion-expired', [
                    'dataRequest' => $dataRequest->fresh() ?? $dataRequest,
                ], 410);
            }

            return redirect()->to($request->fullUrl())
                ->withInput()
                ->withErrors(['submission' => $result['message'] ?? 'No se pudo procesar la información enviada.']);
        }

        $remainingCount = count((array) ($result['remaining_missing'] ?? []));
        $message = $remainingCount === 0
            ? '¡Gracias! Hemos recibido los datos y materiales solicitados. Nuestro equipo editorial revisará tu lanzamiento antes de publicarlo.'
            : "Hemos registrado la información enviada. Quedan {$remainingCount} dato(s) pendiente(s) que también puedes completar aquí antes de que caduque el enlace.";

        return redirect()->to($request->fullUrl())->with('status', $message);
    }
}

