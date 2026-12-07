<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PressMaterialLink;
use App\Services\AuditTrailService;
use App\Services\PressMaterials\PressMaterialDownloadService;
use App\Services\PressMaterials\PressMaterialProviderRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminPressMaterialController extends Controller
{
    public function __construct(
        protected AuditTrailService $auditTrail,
    ) {}

    public function index(Request $request, PressMaterialDownloadService $downloadService): View
    {
        abort_unless($request->user()?->is_admin, 403);

        $status = $request->string('status')->trim()->value();
        $provider = $request->string('provider')->trim()->value();
        $capability = $request->string('capability')->trim()->value();

        $query = PressMaterialLink::query()
            ->with('linkable')
            ->orderByDesc('id');

        if ($status !== '') {
            $query->where('status', $status);
        }
        if ($provider !== '') {
            $query->where('provider', $provider);
        }
        if ($capability !== '') {
            $query->where('provider_capability', $capability);
        }

        $links = $query->paginate(30)->withQueryString();
        $matrix = PressMaterialProviderRegistry::matrix();

        $counts = [
            'total' => PressMaterialLink::query()->count(),
            'downloaded' => PressMaterialLink::query()->where('status', PressMaterialLink::STATUS_DOWNLOADED_VERIFIED)->count(),
            'pending' => PressMaterialLink::query()->where('status', PressMaterialLink::STATUS_PENDING)->count(),
            'attention' => PressMaterialLink::query()->whereIn('status', [
                PressMaterialLink::STATUS_AUTH_OR_PASSWORD_REQUIRED,
                PressMaterialLink::STATUS_EXPIRED,
                PressMaterialLink::STATUS_INTEGRATION_PENDING,
                PressMaterialLink::STATUS_REJECTED_FORMAT_OR_SIZE,
            ])->count(),
        ];

        return view('admin.press-materials.index', [
            'links' => $links,
            'matrix' => $matrix,
            'counts' => $counts,
            'storageStatus' => $downloadService->checkPrivateStorageReadiness(),
            'activeStatus' => $status,
            'activeProvider' => $provider,
            'activeCapability' => $capability,
        ]);
    }

    public function download(Request $request, PressMaterialLink $pressMaterialLink): StreamedResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        // Conservar compatibilidad solo con registros históricos en 'local'; los nuevos usan 'r2_private' (nunca público).
        $diskName = trim((string) ($pressMaterialLink->storage_disk ?? ''));
        if (! in_array($diskName, ['r2_private', 'local'], true)) {
            abort(404, 'Almacenamiento privado no autorizado para descarga.');
        }

        $path = (string) ($pressMaterialLink->storage_path ?? '');

        if ($pressMaterialLink->status !== PressMaterialLink::STATUS_DOWNLOADED_VERIFIED
            || $path === ''
            || ! Storage::disk($diskName)->exists($path)) {
            abort(404, 'El archivo privado comprobado no está disponible.');
        }

        $this->auditTrail->recordModel('press_material.downloaded', $pressMaterialLink, after: [
            'provider' => $pressMaterialLink->provider,
            'filename' => $pressMaterialLink->original_filename,
            'mime' => $pressMaterialLink->detected_mime,
        ]);

        $downloadName = $pressMaterialLink->original_filename ?: ('material-prensa-' . $pressMaterialLink->id . '.bin');

        return Storage::disk($diskName)->download($path, $downloadName, [
            'Content-Type' => $pressMaterialLink->detected_mime ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
        ]);
    }

    public function retry(
        Request $request,
        PressMaterialLink $pressMaterialLink,
        PressMaterialDownloadService $downloadService
    ): RedirectResponse {
        abort_unless($request->user()?->is_admin, 403);

        $result = $downloadService->processLink($pressMaterialLink, force: true);

        $this->auditTrail->recordModel('press_material.retried', $pressMaterialLink->fresh() ?? $pressMaterialLink, after: [
            'provider' => $pressMaterialLink->provider,
            'status' => $result['status'],
        ]);

        return back()->with('success', 'Comprobación actualizada: ' . ($result['reason'] ?: $result['status']));
    }
}
