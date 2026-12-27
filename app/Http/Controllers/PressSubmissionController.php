<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePressSubmissionRequest;
use App\Models\{NewRelease, Post, PressSubmission};
use App\Services\{PressSubmissionNotifications, PressSubmissionService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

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
        $isTestLink = $request->query('mode') === 'test';
        $isTestFixture = $submission->isTestFixture();
        abort_if($isTestLink !== $isTestFixture, 403);

        $payload = is_array($submission->payload) ? $submission->payload : [];
        $payloadEmail = strtolower(trim((string) ($payload['email'] ?? '')));

        if ($isTestFixture) {
            abort_unless($payloadEmail === PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 403);
            $expectedHash = hash('sha256', PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT);
            abort_unless(hash_equals($expectedHash, (string) $request->query('email_hash', '')), 403);
        } elseif ($request->has('email_hash')) {
            abort_unless(
                $payloadEmail !== '' && hash_equals(hash('sha256', $payloadEmail), (string) $request->query('email_hash', '')),
                403
            );
        }

        // The signed middleware validates both the reference and expiry; never changes editorial status.
        $submission->update(['email_verified_at' => $submission->email_verified_at ?? now()]);
        return redirect()->route('news-submission-guide')->with('press_email_verified', true);
    }

    public function index()
    {
        return view('admin.press-submissions.index', ['submissions' => PressSubmission::real()->latest()->paginate(25)]);
    }

    public function show(PressSubmission $submission)
    {
        return view('admin.press-submissions.show', compact('submission'));
    }

    public function draft(PressSubmission $submission, PressSubmissionService $service, Request $request)
    {
        abort_if($submission->isTestFixture(), 422, 'Los registros de prueba no generan borradores editoriales.');
        $target = $service->makeDraft($submission, $request->user()->id);
        return redirect()->route($target instanceof NewRelease ? 'admin.new-releases.edit' : 'admin.posts.edit', $target);
    }

    public function createTestFixture(Request $request, PressSubmissionNotifications $notifier)
    {
        $data = $request->validate([
            'post_id' => ['nullable', 'integer', 'exists:posts,id'],
            'release_id' => ['nullable', 'integer', 'exists:new_releases,id'],
            'contact_name' => ['nullable', 'string', 'max:120', 'not_regex:/[\r\n]/'],
        ]);

        if (empty($data['post_id']) === empty($data['release_id'])) {
            throw ValidationException::withMessages([
                'post_id' => 'Indica exactamente un post_id o un release_id para crear el registro de ensayo.',
            ]);
        }

        $target = ! empty($data['post_id'])
            ? Post::findOrFail((int) $data['post_id'])
            : NewRelease::findOrFail((int) $data['release_id']);

        $fixture = $notifier->createTestFixture(
            $target,
            (string) ($data['contact_name'] ?? 'José Font'),
            createdByAdminId: $request->user()?->id
        );

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $fixture->id,
                'is_test_fixture' => true,
                'recipient' => PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT,
            ], 201);
        }

        return back()->with('press_test_fixture_id', $fixture->id);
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
