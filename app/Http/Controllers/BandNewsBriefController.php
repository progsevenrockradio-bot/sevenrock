<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\BandNewsBrief;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class BandNewsBriefController extends Controller
{
    public function show(string $slug): View|RedirectResponse
    {
        $brief = BandNewsBrief::query()
            ->where('slug', $slug)
            ->firstOrFail();

        // Si el aviso breve fue ampliado posteriormente a artículo publicado, redirigir al artículo
        if ($brief->promoted_post_id !== null && $brief->promotedPost && $brief->promotedPost->status === 'published' && $brief->promotedPost->is_published) {
            return redirect()->to($brief->promotedPost->url);
        }

        if (! $brief->isPubliclyVisible()) {
            abort(404);
        }

        return view('pages.band-news-brief-show', [
            'brief' => $brief,
        ]);
    }
}

