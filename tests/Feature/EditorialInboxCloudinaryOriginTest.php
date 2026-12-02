<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuthorizedImageOrigin;
use App\Models\EmailPostSanitizedMeta;
use App\Models\Post;
use App\Models\User;
use App\Services\EmailSafetyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EditorialInboxCloudinaryOriginTest extends TestCase
{
    use RefreshDatabase;

    private const ALLOWED_URL = 'https://res.cloudinary.com/dutx97jzy/image/upload/v1796200872/images_tzce56.jpg';

    private const UNAUTHORIZED_ACCOUNT_URL = 'https://res.cloudinary.com/otra-cuenta/image/upload/v1796200872/ajena.jpg';

    private const FAKE_JPEG_BYTES = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
        $role = Role::findOrCreate('Super Admin', 'web');
        $this->admin->assignRole($role);

        AuthorizedImageOrigin::query()->create([
            'label'         => 'Cloudinary Seven Rock Radio (dutx97jzy)',
            'host'          => 'res.cloudinary.com',
            'path_prefix'   => '/dutx97jzy/image/upload/',
            'require_https' => true,
            'is_active'     => true,
            'scope'         => AuthorizedImageOrigin::SCOPE_MANUAL_EDITORIAL,
        ]);

        Http::fake([
            'https://res.cloudinary.com/*' => Http::response(self::FAKE_JPEG_BYTES, 200, [
                'Content-Type'   => 'image/jpeg',
                'Content-Length' => (string) strlen(self::FAKE_JPEG_BYTES),
            ]),
        ]);
    }

    private function createEmailDraft(string $imageUrl, array $metaOverrides = []): Post
    {
        $post = Post::query()->create([
            'title'          => 'Noticia de correo ' . uniqid(),
            'slug'           => 'noticia-correo-' . uniqid(),
            'excerpt'        => 'Resumen editorial de prueba.',
            'content'        => [['type' => 'paragraph', 'value' => 'Contenido editorial seguro.']],
            'featured_image' => $imageUrl,
            'status'         => 'draft',
            'is_published'   => false,
            'source_subject' => '[DV-1] Nota de prensa oficial',
            'author_email'   => 'dark.vader.agent@gmail.com',
        ]);

        EmailPostSanitizedMeta::query()->create(array_merge([
            'post_id'           => $post->id,
            'source_message_id' => 'msg-' . $post->id,
            'sender_email'      => 'dark.vader.agent@gmail.com',
            'security_status'   => 'sanitized',
            'is_embargo_active' => false,
            'embargo_until'     => null,
            'sources'           => '[]',
            'approved_urls'     => [],
        ], $metaOverrides));

        return $post->fresh(['sanitizedMeta']);
    }

    public function test_editorial_inbox_manual_actions_allow_authorized_cloudinary_account_on_email_posts(): void
    {
        // 1. Revisión (quick-view)
        $reviewPost = $this->createEmailDraft(self::ALLOWED_URL);
        $this->actingAs($this->admin)
            ->getJson(route('admin.editorial.quick-view', $reviewPost))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.featured_image', self::ALLOWED_URL);

        // 2. Aprobación individual
        $approvePost = $this->createEmailDraft(self::ALLOWED_URL);
        $this->actingAs($this->admin)
            ->postJson(route('admin.editorial.approve', $approvePost))
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame('published', $approvePost->fresh()->status);
        $this->assertTrue((bool) $approvePost->fresh()->is_published);

        // 3. Programación individual
        $schedulePost = $this->createEmailDraft(self::ALLOWED_URL);
        $future = now()->addHours(4)->format('Y-m-d H:i:s');
        $this->actingAs($this->admin)
            ->postJson(route('admin.editorial.schedule', $schedulePost), ['scheduled_at' => $future])
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame('scheduled', $schedulePost->fresh()->status);

        // 4. Aprobación por lote
        $bulkApprovePost = $this->createEmailDraft(self::ALLOWED_URL);
        $this->actingAs($this->admin)
            ->postJson(route('admin.editorial.bulk-action'), [
                'action'   => 'approve',
                'post_ids' => [$bulkApprovePost->id],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'results.approved')
            ->assertJsonCount(0, 'results.blocked');
        $this->assertSame('published', $bulkApprovePost->fresh()->status);

        // 5. Programación por lote
        $bulkSchedulePost = $this->createEmailDraft(self::ALLOWED_URL);
        $this->actingAs($this->admin)
            ->postJson(route('admin.editorial.bulk-action'), [
                'action'       => 'schedule',
                'post_ids'     => [$bulkSchedulePost->id],
                'scheduled_at' => $future,
            ])
            ->assertOk()
            ->assertJsonCount(1, 'results.scheduled')
            ->assertJsonCount(0, 'results.blocked');
        $this->assertSame('scheduled', $bulkSchedulePost->fresh()->status);
    }

    public function test_editorial_inbox_rejects_unauthorized_cloudinary_account_across_all_actions(): void
    {
        $future = now()->addHours(4)->format('Y-m-d H:i:s');

        $approvePost = $this->createEmailDraft(self::UNAUTHORIZED_ACCOUNT_URL);
        $this->actingAs($this->admin)
            ->postJson(route('admin.editorial.approve', $approvePost))
            ->assertStatus(422)
            ->assertJsonPath('code', 'safety_violation');
        $this->assertSame('draft', $approvePost->fresh()->status);

        $schedulePost = $this->createEmailDraft(self::UNAUTHORIZED_ACCOUNT_URL);
        $this->actingAs($this->admin)
            ->postJson(route('admin.editorial.schedule', $schedulePost), ['scheduled_at' => $future])
            ->assertStatus(422)
            ->assertJsonPath('code', 'safety_violation');
        $this->assertSame('draft', $schedulePost->fresh()->status);

        $bulkApprovePost = $this->createEmailDraft(self::UNAUTHORIZED_ACCOUNT_URL);
        $this->actingAs($this->admin)
            ->postJson(route('admin.editorial.bulk-action'), [
                'action'   => 'approve',
                'post_ids' => [$bulkApprovePost->id],
            ])
            ->assertOk()
            ->assertJsonCount(0, 'results.approved')
            ->assertJsonCount(1, 'results.blocked');
        $this->assertSame('draft', $bulkApprovePost->fresh()->status);

        $bulkSchedulePost = $this->createEmailDraft(self::UNAUTHORIZED_ACCOUNT_URL);
        $this->actingAs($this->admin)
            ->postJson(route('admin.editorial.bulk-action'), [
                'action'       => 'schedule',
                'post_ids'     => [$bulkSchedulePost->id],
                'scheduled_at' => $future,
            ])
            ->assertOk()
            ->assertJsonCount(0, 'results.scheduled')
            ->assertJsonCount(1, 'results.blocked');
        $this->assertSame('draft', $bulkSchedulePost->fresh()->status);
    }

    public function test_automatic_default_context_still_rejects_manual_only_cloudinary_origin(): void
    {
        $post = $this->createEmailDraft(self::ALLOWED_URL);
        $validator = app(EmailSafetyValidator::class);

        $defaultResult = $validator->validatePublishableCoverImage($post);
        $manualResult = $validator->validatePublishableCoverImage($post, [
            'context' => AuthorizedImageOrigin::SCOPE_MANUAL_EDITORIAL,
        ]);

        $this->assertFalse($defaultResult['is_safe']);
        $this->assertTrue($manualResult['is_safe']);
    }

    public function test_security_hold_and_embargo_remain_enforced_even_with_authorized_cloudinary_cover(): void
    {
        $heldPost = $this->createEmailDraft(self::ALLOWED_URL, ['security_status' => 'held_security']);
        $this->actingAs($this->admin)
            ->postJson(route('admin.editorial.approve', $heldPost))
            ->assertStatus(422)
            ->assertJsonPath('code', 'security_held');
        $this->assertSame('draft', $heldPost->fresh()->status);

        $embargoedPost = $this->createEmailDraft(self::ALLOWED_URL, [
            'is_embargo_active' => true,
            'embargo_until'     => now()->addDays(2),
        ]);
        $this->actingAs($this->admin)
            ->postJson(route('admin.editorial.approve', $embargoedPost))
            ->assertStatus(422)
            ->assertJsonPath('code', 'active_embargo');
        $this->assertSame('draft', $embargoedPost->fresh()->status);
    }
}
