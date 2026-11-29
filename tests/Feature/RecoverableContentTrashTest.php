<?php

namespace Tests\Feature;

use App\Models\NewRelease;
use App\Models\Post;
use App\Models\ReleaseIntakeSender;
use App\Models\User;
use App\Services\ContentTrashService;
use App\Services\ReleaseIntake\ReleaseEmailIntakeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RecoverableContentTrashTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('content-trash-tests');
        Storage::set('public', Storage::disk('content-trash-tests'));
        config(['view.compiled' => sys_get_temp_dir().'/sevenrock-view-cache']);
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->admin->assignRole(Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']));
    }

    public function test_news_and_anniversaries_restore_as_drafts_with_files_and_classification_intact(): void
    {
        foreach (['Noticias Rock', 'Hoy en el Rock'] as $i => $category) {
            Storage::disk('public')->put('cover-'.$i.'.jpg', 'original');
            $post = Post::withoutEvents(fn () => Post::create(['title' => 'Pieza '.$i, 'slug' => 'pieza-'.$i, 'content' => 'Contenido conservado', 'source_subject' => '[DV-1] Pieza '.$i, 'categories' => [$category], 'is_published' => true, 'status' => 'published', 'published_at' => now()->subDay(), 'featured_image' => 'storage/cover-'.$i.'.jpg']));
            $this->assertTrue(Post::published()->whereKey($post->id)->exists());
            $this->actingAs($this->admin)->delete(route('admin.posts.destroy', $post))->assertRedirect();
            $this->assertSoftDeleted('posts', ['id' => $post->id]);
            $this->assertNull(Post::find($post->id));
            $this->assertFalse(Post::published()->whereKey($post->id)->exists());
            Storage::disk('public')->assertExists('cover-'.$i.'.jpg');
            $this->post(route('admin.content-trash.posts.restore', $post))->assertRedirect();
            $restored = Post::findOrFail($post->id);
            $this->assertFalse($restored->is_published);
            $this->assertSame('draft', $restored->status);
            $this->assertSame([$category], $restored->categories);
            $this->assertSame($post->content, $restored->content);
        }
        Mail::assertNothingSent();
    }

    public function test_release_trash_keeps_audio_identity_and_deduplication_without_notifying(): void
    {
        Storage::disk('public')->put('audio.mp3', 'audio original');
        $r = NewRelease::withoutEvents(fn () => NewRelease::create(['title' => 'Single', 'artist_name' => 'Band', 'slug' => 'trash-single', 'is_active' => true, 'review_status' => 'published', 'published_at' => now(), 'security_status' => 'passed', 'audio_path' => 'storage/audio.mp3', 'origin' => 'email', 'source_message_id' => 'trash-message@example.test']));
        $this->actingAs($this->admin)->delete(route('admin.new-releases.destroy', $r))->assertRedirect();
        $this->assertSoftDeleted('new_releases', ['id' => $r->id]);
        Storage::disk('public')->assertExists('audio.mp3');
        $this->assertFalse(NewRelease::withTrashed()->find($r->id)->isPubliclyAccessible());
        $sender = ReleaseIntakeSender::create(['email' => 'promo@example.test', 'entity_name' => 'Agency', 'entity_type' => 'agency', 'is_active' => true]);
        $result = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage(['message_id' => 'trash-message@example.test', 'received_at' => now()], $sender);
        $this->assertSame('duplicate', $result['outcome']);
        $this->assertSame(1, NewRelease::withTrashed()->count());
        $this->post(route('admin.content-trash.releases.restore', $r))->assertRedirect();
        $restored = NewRelease::findOrFail($r->id);
        $this->assertFalse($restored->is_active);
        $this->assertSame('pending_review', $restored->review_status);
        $this->assertSame('storage/audio.mp3', $restored->audio_path);
        $this->assertSame('trash-message@example.test', $restored->source_message_id);
        Mail::assertNothingSent();
    }

    public function test_trash_page_filters_types_and_contains_no_permanent_delete_action(): void
    {
        $p = Post::withoutEvents(fn () => Post::create(['title' => 'Efemeride conservada', 'slug' => 'efemeride-trash', 'content' => 'Texto', 'categories' => ['Hoy en el Rock'], 'status' => 'draft', 'is_published' => false]));
        $this->actingAs($this->admin);
        app(ContentTrashService::class)->move($p);
        $this->get(route('admin.content-trash.index', ['kind' => 'posts', 'type' => 'efemeride']))->assertOk()->assertSee('Efemeride conservada')->assertSee('Restaurar como borrador')->assertDontSee('Borrar definitivamente');
        $this->get(route('admin.content-trash.index', ['kind' => 'posts', 'type' => 'noticia']))->assertOk()->assertDontSee('Efemeride conservada');
        $this->get(route('admin.editorial.index'))->assertOk()->assertSee('Papelera de Noticias')->assertDontSee('Efemeride conservada');
        $this->get(route('admin.new-releases.index'))->assertOk()->assertSee('Papelera de lanzamientos');
    }

    public function test_non_admin_cannot_trash_or_restore_content(): void
    {
        $p = Post::withoutEvents(fn () => Post::create(['title' => 'Protected', 'slug' => 'protected-trash', 'content' => 'Texto', 'status' => 'draft']));
        $this->get(route('admin.content-trash.index'))->assertRedirect();
        $this->actingAs(User::factory()->create())->delete(route('admin.content-trash.posts.move', $p))->assertForbidden();
        $this->assertNotNull(Post::find($p->id));
        $this->assertNull(Post::find($p->id)->deleted_at);
    }
}
