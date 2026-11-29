<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NewRelease;
use App\Models\Post;
use App\Services\ContentTrashService;
use App\Support\EditorialClassification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
}
