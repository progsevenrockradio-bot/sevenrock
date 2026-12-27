<?php

namespace App\Http\Controllers;

use App\Models\Post;
use Illuminate\Http\RedirectResponse;

final class LegacyPostRedirectController extends Controller
{
    public function show(string $legacySlug): RedirectResponse
    {
        $post = Post::query()->where('is_published', true)->whereNotNull('published_at')->where('published_at', '<=', now())->where('slug', $legacySlug)->firstOrFail();

        return redirect()->to($post->url, 301);
    }
}
