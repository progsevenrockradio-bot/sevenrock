<?php

namespace Tests\Feature;

use App\Models\{PressSubmission, User, Post};
use App\Services\{PressSubmissionService, PressSubmissionNotifications};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Cache, DB, Http, Mail, Storage, URL};
use Tests\TestCase;

class PressSubmissionFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'press_submissions.enabled' => true, 'press_submissions.private_bucket_verified' => true,
            'press_submissions.notifications_enabled' => false,
            'filesystems.disks.r2_private.bucket' => 'private-test',
            'filesystems.disks.r2_private.key' => 'test', 'filesystems.disks.r2_private.secret' => 'test',
            'filesystems.disks.r2_private.endpoint' => 'https://test.r2.cloudflarestorage.com',
            'filesystems.disks.r2_private.url' => null, 'filesystems.disks.r2.bucket' => 'public-test',
            'cache.default' => 'array',
        ]);
        Cache::flush();
        Mail::fake();
        Http::preventStrayRequests();
        Storage::fake('r2_private');
    }

    private function payload(array $extra = []): array
    {
        return array_replace([
            'submission_token' => app(PressSubmissionService::class)->token(),
            'contact_name' => 'Ana', 'email' => 'ana@example.com', 'kind' => 'news',
            'artist' => 'Banda de prueba', 'title' => 'Un sencillo nuevo',
            'body' => 'La banda presenta un nuevo sencillo grabado durante este año. La formación está integrada por Ana a la voz y Luis a la guitarra. El estreno está previsto para diciembre.',
            'image_permission' => '1', 'contact_consent' => '1',
        ], $extra);
    }

    public function test_private_r2_delivery_is_durable_encrypted_and_repeated_submission_deduplicates(): void
    {
        $data = $this->payload(['private_links' => 'https://www.dropbox.com/scl/fi/example/file.pdf?rlkey=secret']);
        $this->post(route('press-submissions.store'), $data)->assertRedirect(route('news-submission-guide'))->assertSessionHas('press_submission_received');
        $s = PressSubmission::sole();
        Storage::disk('r2_private')->assertExists($s->storage_prefix.'/submission.json');
        $this->assertStringStartsWith('prensa/envios/', $s->storage_prefix);
        $this->assertSame('pending_review', $s->status);
        $this->assertNull($s->target_id);
        $this->assertStringNotContainsString('secret', DB::table('press_submissions')->value('payload'));
        $this->post(route('press-submissions.store'), $data)->assertRedirect();
        $this->assertSame(1, PressSubmission::count());
        $this->assertSame(0, Post::count());
        Mail::assertNothingSent();
    }

    public function test_private_bucket_must_be_verified_and_different_from_public_bucket(): void
    {
        config(['filesystems.disks.r2_private.bucket' => 'public-test']);
        $this->post(route('press-submissions.store'), $this->payload())->assertStatus(503);
        config(['filesystems.disks.r2_private.bucket' => 'private-test', 'press_submissions.private_bucket_verified' => false]);
        $this->post(route('press-submissions.store'), $this->payload())->assertStatus(503);
        $this->assertSame(0, PressSubmission::count());
    }

    public function test_validation_rejects_spam_and_executables_even_with_misleading_extension(): void
    {
        $this->post(route('press-submissions.store'), $this->payload(['website' => 'spam']))->assertSessionHasErrors('website');
        $this->post(route('press-submissions.store'), $this->payload(['attachments' => [UploadedFile::fake()->createWithContent('photo.jpg', '<?php echo "bad";')]]))->assertSessionHasErrors();
        $this->assertSame(0, PressSubmission::count());
        Mail::assertNothingSent();
    }

    public function test_image_upload_uses_random_private_path_and_admin_download_needs_authorization(): void
    {
        $file = UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0c0AAAAASUVORK5CYII='));
        $this->post(route('press-submissions.store'), $this->payload(['attachments' => [$file]]))->assertSessionHasNoErrors();
        $s = PressSubmission::sole();
        $this->assertCount(1, $s->files);
        Storage::disk('r2_private')->assertExists($s->files[0]['path']);
        $url = route('admin.press-submissions.download', [$s, 0]);
        $this->get($url)->assertRedirect();
        $ordinary = User::factory()->create(['is_admin' => false]);
        $this->actingAs($ordinary)->get($url)->assertForbidden();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get($url)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->actingAs($admin)->get(route('admin.press-submissions.download', [$s, 999]))->assertNotFound();
    }

    public function test_r2_write_failure_does_not_confirm_or_leave_a_db_record(): void
    {
        Storage::shouldReceive('disk')->with('r2_private')->andReturn(new class {
            public function put(...$args) { return false; }
        });
        $this->post(route('press-submissions.store'), $this->payload())->assertSessionHasErrors('submission')->assertSessionMissing('press_submission_received');
        $this->assertSame(0, PressSubmission::count());
    }

    public function test_editor_prepares_one_unpublished_draft_and_private_links_are_not_copied_into_public_content(): void
    {
        $data = $this->payload(['body' => $this->payload()['body']."\nDescarga de prensa: https://dropbox.com/s/secret/file.zip"]);
        $s = app(PressSubmissionService::class)->receive($data, []);
        $admin = User::factory()->create(['is_admin' => true]);
        $target = app(PressSubmissionService::class)->makeDraft($s, $admin->id);
        $this->assertSame('draft', $target->status);
        $this->assertFalse($target->is_published);
        $this->assertStringNotContainsString('dropbox', strtolower(json_encode($target->content)));
        $again = app(PressSubmissionService::class)->makeDraft($s->fresh(), $admin->id);
        $this->assertSame($target->id, $again->id);
        $this->assertSame(1, Post::count());
        Mail::assertNothingSent();
    }

    public function test_confirmation_and_publication_notice_require_activation_verified_email_live_link_and_never_repeat(): void
    {
        $s = app(PressSubmissionService::class)->receive($this->payload(), []);
        $notifier = app(PressSubmissionNotifications::class);
        $this->assertSame('disabled', $notifier->process($s));
        config(['press_submissions.notifications_enabled' => true]);
        $this->assertSame('sent', $notifier->process($s));
        $this->assertSame('waiting_or_already_notified', $notifier->process($s));
        $url = URL::temporarySignedRoute('press-submissions.verify', now()->addHour(), ['submission' => $s->id]);
        $this->get($url.'&changed=1')->assertForbidden();
        $this->get($url)->assertRedirect();
        $this->assertNotNull($s->fresh()->email_verified_at);
        $admin = User::factory()->create(['is_admin' => true]);
        $target = app(PressSubmissionService::class)->makeDraft($s, $admin->id);
        $this->assertSame('not_published', $notifier->process($s));
        Post::withoutEvents(fn () => $target->update(['status' => 'published', 'is_published' => true, 'published_at' => now()->subMinute()]));
        Http::fake(['*' => Http::sequence()->push('not yet', 503)->push('public page', 200)]);
        $this->assertSame('public_link_pending', $notifier->process($s));
        $this->assertNull($s->fresh()->publication_notified_at);
        $this->assertSame('sent', $notifier->process($s));
        $this->assertSame('waiting_or_already_notified', $notifier->process($s));
        $this->assertNotNull($s->fresh()->publication_notified_at);
        Mail::assertSentCount(2);
    }

    public function test_release_submission_preserves_original_but_draft_is_inactive_and_embargo_held(): void
    {
        $s = app(PressSubmissionService::class)->receive($this->payload(['kind' => 'release', 'release_type' => 'single', 'embargo' => '10 diciembre 2026 a las 12:00 Madrid']), []);
        $target = app(PressSubmissionService::class)->makeDraft($s, 1);
        $this->assertInstanceOf(\App\Models\NewRelease::class, $target);
        $this->assertFalse($target->is_active);
        $this->assertFalse($target->show_in_feed);
        $this->assertTrue($target->is_embargo_active);
        $this->assertNull($target->embargo_until);
        $this->assertFalse($target->isPubliclyAccessible());
        $this->assertNull($target->audio_path);
        Mail::assertNothingSent();
    }

    public function test_expired_tokens_and_modified_token_replays_never_overwrite_an_original(): void
    {
        $s = app(PressSubmissionService::class)->receive($data = $this->payload(), []);
        $this->post(route('press-submissions.store'), array_replace($data, ['title' => 'Otra noticia']))->assertSessionHasErrors('submission_token');
        $this->assertSame('Un sencillo nuevo', $s->fresh()->title);
        $expired = \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['id' => (string) \Illuminate\Support\Str::uuid(), 'at' => time()-90000]));
        $this->post(route('press-submissions.store'), $this->payload(['submission_token' => $expired]))->assertSessionHasErrors('submission_token');
        $this->assertSame(1, PressSubmission::count());
    }

    public function test_admin_submission_views_and_editorial_entry_link_render_without_leaking_private_material_publicly(): void
    {
        $s = app(PressSubmissionService::class)->receive($this->payload(['private_links' => 'https://dropbox.com/s/secret/download.zip']), []);
        $this->get(route('news-submission-guide'))->assertOk()->assertDontSee('download.zip');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(route('admin.press-submissions.index'))->assertOk()->assertSee($s->title);
        $this->get(route('admin.press-submissions.show', $s))->assertOk()->assertSee('Original recibido')->assertSee('download.zip');
        $this->get(route('admin.editorial.index'))->assertOk()->assertSee('Revisar envíos del formulario de prensa');
    }
}
