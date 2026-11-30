<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Video;
use App\Services\FileUploadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Illuminate\Support\Str;

class VideoController extends Controller
{
    public function index(): View
    {
        return view('admin.videos.index', [
            'videos' => Video::query()->latest()->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.videos.create', [
            'video' => new Video(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $data['slug'] = $data['slug'] ?: Str::slug($data['title']);
        $data['image'] = $this->resolveImage($request, null, $data['image'] ?? null, 'catalog/videos');
        $data['is_manual'] = true;

        Video::query()->create($data);

        return redirect()->route('admin.videos.index')->with('status', 'Video created.');
    }

    public function edit(Video $video): View
    {
        return view('admin.videos.edit', compact('video'));
    }

    public function update(Request $request, Video $video): RedirectResponse
    {
        $data = $this->validated($request, $video->id);
        $data['slug'] = $data['slug'] ?: Str::slug($data['title']);
        $previousImage = (string) ($video->image ?? '');
        $data['image'] = $this->resolveImage($request, $video->image, $data['image'] ?? null, 'catalog/videos');
        $data['is_manual'] = true;

        if ($request->hasFile('image_file') || trim((string) $data['image']) !== trim($previousImage)) {
            $data['image_focal_mode'] = 'auto';
            $data['image_focal_x'] = null;
            $data['image_focal_y'] = null;
        }

        $video->update($data);

        return redirect()->route('admin.videos.index')->with('status', 'Video updated.');
    }

    public function destroy(Video $video): RedirectResponse
    {
        $this->deleteUploaded($video->image);
        $video->delete();

        return redirect()->route('admin.videos.index')->with('status', 'Video deleted.');
    }

    public function toggleManual(Video $video): RedirectResponse
    {
        $video->update(['is_manual' => !$video->is_manual]);

        return back()->with('status', 'Estado manual/automático actualizado.');
    }

    private function validated(Request $request, ?int $ignoreId = null): array
    {
        return tap($request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('videos', 'slug')->ignore($ignoreId),
            ],
            'image' => ['nullable', 'string', 'max:2048', 'required_without:image_file'],
            'image_file' => ['nullable', 'image', 'max:6144'],
            'image_focal_mode' => ['nullable', 'string', Rule::in(['auto', 'manual'])],
            'image_focal_x' => ['nullable', 'integer', 'min:0', 'max:100'],
            'image_focal_y' => ['nullable', 'integer', 'min:0', 'max:100'],
            'youtube_url' => ['nullable', 'url', 'max:2048'],
            'summary' => ['nullable', 'string'],
            'is_featured' => ['nullable', 'boolean'],
        ]), function (array &$validated): void {
            unset($validated['image_file']);
            $validated['is_featured'] = (bool) ($validated['is_featured'] ?? false);
            $focalMode = ($validated['image_focal_mode'] ?? 'auto') === 'manual' ? 'manual' : 'auto';
            $validated['image_focal_mode'] = $focalMode;
            if ($focalMode === 'manual') {
                $validated['image_focal_x'] = isset($validated['image_focal_x']) && $validated['image_focal_x'] !== ''
                    ? max(0, min(100, (int) $validated['image_focal_x']))
                    : 50;
                $validated['image_focal_y'] = isset($validated['image_focal_y']) && $validated['image_focal_y'] !== ''
                    ? max(0, min(100, (int) $validated['image_focal_y']))
                    : 10;
            } else {
                $validated['image_focal_x'] = null;
                $validated['image_focal_y'] = null;
            }
        });
    }

    private function resolveImage(Request $request, ?string $current, ?string $input, string $directory): string
    {
        if ($request->hasFile('image_file')) {
            $this->deleteUploaded($current);

            return app(FileUploadService::class)->upload($request->file('image_file'), $directory)['url'];
        }

        return trim((string) $input) !== '' ? trim((string) $input) : (string) $current;
    }

    private function deleteUploaded(?string $path): void
    {
        if (! $path || str_starts_with($path, 'assets/') || str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return;
        }

        app(FileUploadService::class)->delete($path);
    }
}
