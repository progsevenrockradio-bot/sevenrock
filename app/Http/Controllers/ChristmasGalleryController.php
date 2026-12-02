<?php

namespace App\Http\Controllers;

use App\Services\ChristmasGallery;

final class ChristmasGalleryController extends Controller
{
    public function preview(ChristmasGallery $gallery)
    {
        abort_unless(app()->environment('local'), 404);

        return response()->view('pages.christmas-preview', ['snapshot' => $gallery->snapshot()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function state(ChristmasGallery $gallery)
    {
        return response()->json($gallery->snapshot())->header('Cache-Control', 'private, no-store');
    }

    public function image(string $id, string $size, ChristmasGallery $gallery)
    {
        abort_unless(in_array($size, ['full', 'thumb'], true), 404);
        $item = $gallery->findReleased($id);
        abort_unless($item, 404);

        return response()->file($gallery->path($item, $size === 'thumb'), [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    public function show(string $id, ChristmasGallery $gallery)
    {
        abort_unless($gallery->findReleased($id), 404);
        $item = collect($gallery->snapshot()['items'])->firstWhere('id', $id);

        return response()->view('pages.christmas-tribute', compact('item'))
            ->header('Cache-Control', 'private, no-store');
    }
}
