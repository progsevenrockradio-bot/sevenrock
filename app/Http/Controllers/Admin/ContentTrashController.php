<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NewRelease;
use App\Models\Post;
use App\Services\ContentTrashService;
use App\Support\EditorialClassification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ContentTrashController extends Controller
{
    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->hasAdminAccess(), 403, 'Se requieren permisos administrativos.');
    }

    public function index(Request $request): View
    {
        $this->authorizeAdmin();
        $kind = $request->query('kind') === 'releases' ? 'releases' : 'posts';
        $type = in_array($request->query('type'), ['noticia', 'efemeride'], true) ? $request->query('type') : 'all';
        $q = $kind === 'releases' ? NewRelease::onlyTrashed() : Post::onlyTrashed()->with('taxonomies');
        if ($kind === 'posts' && $type !== 'all') {
            EditorialClassification::applyTypeFilter($q, $type);
        }
        if ($search = trim((string) $request->query('q', ''))) {
            $q->where('title', 'like', '%'.$search.'%');
        }

        return view('admin.content-trash', ['items' => $q->orderByDesc('deleted_at')->paginate(25)->withQueryString(), 'kind' => $kind, 'type' => $type, 'search' => $search ?? '', 'counts' => ['posts' => Post::onlyTrashed()->count(), 'releases' => NewRelease::onlyTrashed()->count()]]);
    }

    public function trashPost(Post $post, ContentTrashService $trash): RedirectResponse
    {
        $this->authorizeAdmin();
        $trash->move($post);

        return back()->with('status', 'Contenido enviado a la papelera. Puedes restaurarlo como borrador.');
    }

    public function trashRelease(NewRelease $newRelease, ContentTrashService $trash): RedirectResponse
    {
        $this->authorizeAdmin();
        $trash->move($newRelease);

        return back()->with('status', 'Lanzamiento enviado a la papelera. Puedes restaurarlo como borrador.');
    }

    public function bulkTrashPosts(Request $request, ContentTrashService $trash): JsonResponse|RedirectResponse
    {
        return $this->processBulkTrash($request, $trash, 'posts');
    }

    public function bulkTrashReleases(Request $request, ContentTrashService $trash): JsonResponse|RedirectResponse
    {
        return $this->processBulkTrash($request, $trash, 'releases');
    }

    public function restorePost(Post $post, ContentTrashService $trash): RedirectResponse
    {
        $this->authorizeAdmin();
        abort_unless($post->trashed(), 404);
        $trash->restore($post);

        return back()->with('status', 'Restaurado como borrador; no se ha publicado.');
    }

    public function restoreRelease(NewRelease $newRelease, ContentTrashService $trash): RedirectResponse
    {
        $this->authorizeAdmin();
        abort_unless($newRelease->trashed(), 404);
        $trash->restore($newRelease);

        return back()->with('status','Restaurado en Por revisar; no se ha publicado.');
    }

    private function processBulkTrash(Request $request, ContentTrashService $trash, string $kind): JsonResponse|RedirectResponse
    {
        $this->authorizeAdmin();

        if ($request->boolean('select_all') || $request->boolean('all_filtered')) {
            throw ValidationException::withMessages([
                'ids' => 'La selección masiva solo procesa los registros explícitos visibles en la página actual.',
            ]);
        }

        $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'scope' => ['nullable', 'string', 'in:editorial,all'],
        ], [
            'ids.required' => 'Selecciona al menos un registro de la página actual.',
            'ids.array' => 'El formato de los identificadores seleccionados no es válido.',
            'ids.min' => 'Selecciona al menos un registro de la página actual.',
            'ids.max' => 'Solo puedes procesar los registros visibles de una página a la vez.',
        ]);

        $scope = (string) $request->input('scope', 'all');
        $rawIds = (array) $request->input('ids', []);
        $seen = [];
        $moved = [];
        $failed = [];

        foreach ($rawIds as $rawId) {
            if (is_array($rawId) || is_object($rawId)) {
                $failed[] = [
                    'id' => '?',
                    'title' => 'Identificador no válido',
                    'reason' => 'Formato de identificador no permitido.',
                ];
                continue;
            }

            $rawKey = trim((string) $rawId);
            if ($rawKey === '' || isset($seen[$rawKey])) {
                continue;
            }
            $seen[$rawKey] = true;

            if (! ctype_digit($rawKey) || (int) $rawKey <= 0) {
                $failed[] = [
                    'id' => $rawKey,
                    'title' => 'Identificador #'.$rawKey,
                    'reason' => 'Identificador numérico no válido.',
                ];
                continue;
            }

            $id = (int) $rawKey;
            /** @var Post|NewRelease|null $record */
            $record = $kind === 'releases'
                ? NewRelease::withTrashed()->find($id)
                : Post::withTrashed()->find($id);

            if (! $record) {
                $failed[] = [
                    'id' => $id,
                    'title' => 'Registro #'.$id,
                    'reason' => 'No existe o no fue encontrado.',
                ];
                continue;
            }

            $label = trim((string) $record->title) !== '' ? (string) $record->title : 'Registro #'.$id;

            if ($record->trashed()) {
                $failed[] = [
                    'id' => $id,
                    'title' => $label,
                    'reason' => 'Ya se encontraba en la papelera.',
                ];
                continue;
            }

            if ($record instanceof Post && $scope === 'editorial' && ! $record->isFromEmailPipeline()) {
                $failed[] = [
                    'id' => $id,
                    'title' => $label,
                    'reason' => 'No pertenece a la Bandeja Editorial.',
                ];
                continue;
            }

            try {
                $trash->move($record);
                $moved[] = [
                    'id' => $record->id,
                    'title' => $label,
                ];
            } catch (\Throwable) {
                $failed[] = [
                    'id' => $id,
                    'title' => $label,
                    'reason' => 'No pudo moverse a la papelera en este momento.',
                ];
            }
        }

        $movedCount = count($moved);
        $failedCount = count($failed);

        if ($movedCount > 0 && $failedCount === 0) {
            $summary = $movedCount === 1
                ? 'Se movió 1 registro a la papelera. Puedes restaurarlo como borrador.'
                : "Se movieron {$movedCount} registros a la papelera. Puedes restaurarlos como borrador.";
        } elseif ($movedCount > 0) {
            $movedText = $movedCount === 1 ? 'Se movió 1 registro a la papelera' : "Se movieron {$movedCount} registros a la papelera";
            $failedText = $failedCount === 1 ? '1 no pudo moverse.' : "{$failedCount} no pudieron moverse.";
            $summary = "{$movedText}; {$failedText}";
        } else {
            $summary = $failedCount === 1
                ? 'No se movió ningún registro a la papelera (1 no pudo moverse).'
                : "No se movió ningún registro a la papelera ({$failedCount} no pudieron moverse).";
        }

        $results = [
            'kind' => $kind,
            'summary' => $summary,
            'moved_count' => $movedCount,
            'failed_count' => $failedCount,
            'moved' => $moved,
            'failed' => $failed,
            'trash_url' => route('admin.content-trash.index', ['kind' => $kind]),
        ];

        if ($request->wantsJson()) {
            return response()->json([
                'success' => $movedCount > 0,
                'message' => $summary,
                'results' => $results,
            ]);
        }

        $redirect = back()->with('trash_bulk_results', $results);

        return $movedCount > 0
            ? $redirect->with('status', $summary)
            : $redirect->with('error', $summary);
    }
}
