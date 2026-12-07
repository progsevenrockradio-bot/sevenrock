<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePressSubmissionRequest;
use App\Models\PressSubmission;
use App\Services\PressSubmissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PressSubmissionController extends Controller
{
    public function store(StorePressSubmissionRequest $request, PressSubmissionService $service)
    {
        try {
            $s = $service->receive($request->validated(), $request->file('attachments', []));
        } catch (\Illuminate\Validation\ValidationException | \Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Do not leak signed URLs, credentials or payloads into a public error/log.
            \Illuminate\Support\Facades\Log::warning('Press submission storage failed', ['exception_type' => get_class($e)]);
            return back()->withInput($request->except(['attachments', '_token']))->withErrors(['submission' => 'No hemos podido guardar el material. No se ha confirmado el envío. Inténtalo de nuevo o escríbenos por correo.']);
        }
        return redirect()->route('news-submission-guide')->with('press_submission_received', $s->id);
    }

    public function verify(Request $request, PressSubmission $submission)
    {
        // The signed middleware validates both the reference and expiry; never changes editorial status.
        $submission->update(['email_verified_at' => $submission->email_verified_at ?? now()]);
        return redirect()->route('news-submission-guide')->with('press_email_verified', true);
    }

    public function index()
    {
        return view('admin.press-submissions.index', ['submissions' => PressSubmission::latest()->paginate(25)]);
    }

    public function show(PressSubmission $submission)
    {
        return view('admin.press-submissions.show', compact('submission'));
    }

    public function draft(PressSubmission $submission, PressSubmissionService $service, Request $request)
    {
        $target = $service->makeDraft($submission, $request->user()->id);
        return redirect()->route($target instanceof \App\Models\NewRelease ? 'admin.new-releases.edit' : 'admin.posts.edit', $target);
    }

    public function download(PressSubmission $submission, int $file)
    {
        $item = $submission->files[$file] ?? null;
        abort_unless(is_array($item) && str_starts_with($item['path'], $submission->storage_prefix.'/'), 404);
        return Storage::disk($submission->storage_disk)->download($item['path'], $item['name'], [
            'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
