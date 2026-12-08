<?php

namespace Tests\Feature\Admin;

use App\Models\NewRelease;
use App\Models\Post;
use App\Models\User;
use App\Services\ContentTrashService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminInboxLayoutAndBulkTrashTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('admin-bulk-trash-public');
        Storage::set('public', Storage::disk('admin-bulk-trash-public'));
        config(['view.compiled' => sys_get_temp_dir().'/sevenrock-admin-ui-views']);

        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->admin->assignRole(Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']));
    }

    public function test_page_selection_only_exposes_and_moves_visible_current_page_records_for_editorial_and_releases(): void
    {
        $editorialPosts = collect();
        for ($i = 1; $i <= 18; $i++) {
            $editorialPosts->push(Post::withoutEvents(fn () => Post::create([
                'title' => sprintf('Editorial Page Item %02d', $i),
                'slug' => sprintf('editorial-page-item-%02d', $i),
                'content' => 'Contenido editorial de prueba para paginación.',
                'source_subject' => sprintf('[DV-1] Editorial %02d', $i),
                'categories' => ['Noticias Rock'],
                'status' => 'draft',
                'is_published' => false,
                'created_at' => now()->subMinutes(30 - $i),
            ])));
        }

        $page1Response = $this->actingAs($this->admin)->get(route('admin.editorial.index', ['tab' => 'review', 'per_page' => 15]));
        $page1Response->assertOk()
            ->assertSee('Seleccionar página (15 visibles en página 1)')
            ->assertSee('Enviar seleccionados a la papelera');

        preg_match('/data-visible-page-ids="(\[[0-9,\s]*\])"/', $page1Response->getContent(), $editorialMatches);
        $this->assertNotEmpty($editorialMatches[1] ?? null);
        $visibleEditorialIds = json_decode($editorialMatches[1], true);
        $this->assertCount(15, $visibleEditorialIds);

        $hiddenEditorialIds = $editorialPosts->pluck('id')->diff($visibleEditorialIds)->values()->all();
        $this->assertCount(3, $hiddenEditorialIds);

        // El servidor rechaza cualquier intento de expandir la selección a todos los resultados filtrados.
        $this->actingAs($this->admin)
            ->post(route('admin.content-trash.posts.bulk-move'), [
                'ids' => $visibleEditorialIds,
                'select_all' => '1',
            ])
            ->assertSessionHasErrors('ids');
        $this->assertSame(0, Post::onlyTrashed()->count());

        // Mover la selección de la página 1 afecta exclusivamente a esos 15 IDs visibles; los 3 de la página 2 quedan intactos.
        $this->actingAs($this->admin)
            ->from(route('admin.editorial.index', ['tab' => 'review']))
            ->post(route('admin.content-trash.posts.bulk-move'), [
                'scope' => 'editorial',
                'ids' => $visibleEditorialIds,
            ])
            ->assertRedirect(route('admin.editorial.index', ['tab' => 'review']))
            ->assertSessionHas('trash_bulk_results.moved_count', 15)
            ->assertSessionHas('trash_bulk_results.failed_count', 0);

        $this->assertSame(15, Post::onlyTrashed()->count());
        foreach ($hiddenEditorialIds as $remainingId) {
            $this->assertNotNull(Post::find($remainingId));
        }

        // Lo mismo para Nuevos Lanzamientos (25 por página: 28 creados => 25 en página 1 y 3 en página 2).
        $releases = collect();
        for ($i = 1; $i <= 28; $i++) {
            $releases->push(NewRelease::withoutEvents(fn () => NewRelease::create([
                'title' => sprintf('Release Page Item %02d', $i),
                'artist_name' => 'Test Rock Band',
                'slug' => sprintf('release-page-item-%02d', $i),
                'release_type' => 'single',
                'is_active' => false,
                'review_status' => NewRelease::REVIEW_PENDING,
                'origin' => 'email',
                'received_at' => now()->subMinutes(40 - $i),
            ])));
        }

        $relPage1 = $this->actingAs($this->admin)->get(route('admin.new-releases.index', ['tab' => 'pending_review']));
        $relPage1->assertOk()
            ->assertSee('Seleccionar página (25 visibles en página 1)')
            ->assertSee('Enviar seleccionados a la papelera');

        preg_match('/data-visible-page-ids="(\[[0-9,\s]*\])"/', $relPage1->getContent(), $releaseMatches);
        $this->assertNotEmpty($releaseMatches[1] ?? null);
        $visibleReleaseIds = json_decode($releaseMatches[1], true);
        $this->assertCount(25, $visibleReleaseIds);

        $hiddenReleaseIds = $releases->pluck('id')->diff($visibleReleaseIds)->values()->all();
        $this->assertCount(3, $hiddenReleaseIds);

        $this->actingAs($this->admin)
            ->post(route('admin.content-trash.releases.bulk-move'), [
                'ids' => $visibleReleaseIds,
                'all_filtered' => '1',
            ])
            ->assertSessionHasErrors('ids');
        $this->assertSame(0, NewRelease::onlyTrashed()->count());

        $this->actingAs($this->admin)
            ->from(route('admin.new-releases.index', ['tab' => 'pending_review']))
            ->post(route('admin.content-trash.releases.bulk-move'), [
                'ids' => $visibleReleaseIds,
            ])
            ->assertRedirect(route('admin.new-releases.index', ['tab' => 'pending_review']))
            ->assertSessionHas('trash_bulk_results.moved_count', 25)
            ->assertSessionHas('trash_bulk_results.failed_count', 0);

        $this->assertSame(25, NewRelease::onlyTrashed()->count());
        foreach ($hiddenReleaseIds as $remainingReleaseId) {
            $this->assertNotNull(NewRelease::find($remainingReleaseId));
        }

        Mail::assertNothingSent();
    }

    public function test_bulk_trash_is_reversible_reports_partial_failures_and_never_publishes_or_sends_notices(): void
    {
        Storage::disk('public')->put('covers/bulk-news.jpg', 'img-bytes');
        Storage::disk('public')->put('audio/bulk-single.mp3', 'mp3-bytes');

        $publishedPost = Post::withoutEvents(fn () => Post::create([
            'title' => 'Noticia Publicada Para Papelera',
            'slug' => 'noticia-publicada-papelera',
            'content' => 'Texto íntegro conservado.',
            'source_subject' => '[DV-1] Noticia Publicada',
            'categories' => ['Noticias Rock'],
            'status' => 'published',
            'is_published' => true,
            'published_at' => now()->subHour(),
            'featured_image' => 'storage/covers/bulk-news.jpg',
        ]));

        $efemerideDraft = Post::withoutEvents(fn () => Post::create([
            'title' => 'Efeméride 1980 En Borrador',
            'slug' => 'efemeride-1980-borrador',
            'content' => 'Efeméride conservada.',
            'source_subject' => '[DV-1] Efeméride 1980',
            'categories' => ['Hoy en el Rock'],
            'status' => 'draft',
            'is_published' => false,
        ]));

        $alreadyTrashedPost = Post::withoutEvents(fn () => Post::create([
            'title' => 'Noticia Ya En Papelera',
            'slug' => 'noticia-ya-en-papelera',
            'content' => 'Ya borrada.',
            'source_subject' => '[DV-1] Ya En Papelera',
            'status' => 'draft',
            'is_published' => false,
        ]));
        $this->actingAs($this->admin);
        app(ContentTrashService::class)->move($alreadyTrashedPost);

        $manualOutsideEditorial = Post::withoutEvents(fn () => Post::create([
            'title' => 'Artículo Manual Fuera De Bandeja',
            'slug' => 'articulo-manual-fuera-bandeja',
            'content' => 'No proviene de correo.',
            'status' => 'draft',
            'is_published' => false,
        ]));

        // Usuarios sin permisos no pueden usar el borrado masivo.
        $ordinaryUser = User::factory()->create(['is_admin' => false]);
        $this->actingAs($ordinaryUser)
            ->post(route('admin.content-trash.posts.bulk-move'), ['ids' => [$publishedPost->id]])
            ->assertForbidden();
        $this->assertNotNull(Post::find($publishedPost->id));

        // Envío masivo con mezcla de válidos e inválidos.
        $this->actingAs($this->admin)
            ->from(route('admin.editorial.index'))
            ->post(route('admin.content-trash.posts.bulk-move'), [
                'scope' => 'editorial',
                'ids' => [$publishedPost->id, $efemerideDraft->id, $alreadyTrashedPost->id, $manualOutsideEditorial->id, 999999],
            ])
            ->assertRedirect(route('admin.editorial.index'))
            ->assertSessionHas('trash_bulk_results.moved_count', 2)
            ->assertSessionHas('trash_bulk_results.failed_count', 3);

        $followUpEditorial = $this->actingAs($this->admin)->get(route('admin.editorial.index'));
        $followUpEditorial->assertOk()
            ->assertSee('Resultado del envío a la papelera')
            ->assertSee('Noticia Ya En Papelera')
            ->assertSee('Artículo Manual Fuera De Bandeja')
            ->assertSee('#999999');

        $this->assertSoftDeleted('posts', ['id' => $publishedPost->id]);
        $this->assertSoftDeleted('posts', ['id' => $efemerideDraft->id]);
        $this->assertNotNull(Post::find($manualOutsideEditorial->id));
        $this->assertFalse(Post::published()->whereKey($publishedPost->id)->exists());
        Storage::disk('public')->assertExists('covers/bulk-news.jpg');

        // Restauración desde la papelera como borrador (nunca republica automáticamente).
        $this->actingAs($this->admin)
            ->get(route('admin.content-trash.index', ['kind' => 'posts']))
            ->assertOk()
            ->assertSee('Noticia Publicada Para Papelera')
            ->assertSee('Efeméride 1980 En Borrador');

        $this->actingAs($this->admin)->post(route('admin.content-trash.posts.restore', $publishedPost))->assertRedirect();
        $this->actingAs($this->admin)->post(route('admin.content-trash.posts.restore', $efemerideDraft))->assertRedirect();

        $restoredPublished = Post::findOrFail($publishedPost->id);
        $this->assertFalse($restoredPublished->is_published);
        $this->assertSame('draft', $restoredPublished->status);
        $this->assertSame(['Noticias Rock'], $restoredPublished->categories);

        // Ahora verificamos Nuevos Lanzamientos con fallo parcial + restauración reversible.
        $publishedRelease = NewRelease::withoutEvents(fn () => NewRelease::create([
            'title' => 'Single Publicado Papelera',
            'artist_name' => 'Iron Riff',
            'slug' => 'single-publicado-papelera',
            'release_type' => 'single',
            'is_active' => true,
            'review_status' => NewRelease::REVIEW_PUBLISHED,
            'published_at' => now()->subHour(),
            'security_status' => 'passed',
            'audio_path' => 'storage/audio/bulk-single.mp3',
            'origin' => 'email',
            'source_message_id' => 'bulk-release-msg@example.test',
        ]));

        $pendingRelease = NewRelease::withoutEvents(fn () => NewRelease::create([
            'title' => 'EP Pendiente Papelera',
            'artist_name' => 'Stone Echo',
            'slug' => 'ep-pendiente-papelera',
            'release_type' => 'ep',
            'is_active' => false,
            'review_status' => NewRelease::REVIEW_PENDING,
            'origin' => 'manual',
        ]));

        $this->actingAs($ordinaryUser)
            ->post(route('admin.content-trash.releases.bulk-move'), ['ids' => [$publishedRelease->id]])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->from(route('admin.new-releases.index'))
            ->post(route('admin.content-trash.releases.bulk-move'), [
                'ids' => [$publishedRelease->id, $pendingRelease->id, 888888],
            ])
            ->assertRedirect(route('admin.new-releases.index'))
            ->assertSessionHas('trash_bulk_results.moved_count', 2)
            ->assertSessionHas('trash_bulk_results.failed_count', 1);

        $this->actingAs($this->admin)
            ->get(route('admin.new-releases.index'))
            ->assertOk()
            ->assertSee('Resultado del envío a la papelera')
            ->assertSee('#888888');

        $this->assertSoftDeleted('new_releases', ['id' => $publishedRelease->id]);
        $this->assertSoftDeleted('new_releases', ['id' => $pendingRelease->id]);
        $this->assertFalse(NewRelease::withTrashed()->findOrFail($publishedRelease->id)->isPubliclyAccessible());
        Storage::disk('public')->assertExists('audio/bulk-single.mp3');

        $this->actingAs($this->admin)
            ->get(route('admin.content-trash.index', ['kind' => 'releases']))
            ->assertOk()
            ->assertSee('Single Publicado Papelera')
            ->assertSee('EP Pendiente Papelera');

        $this->actingAs($this->admin)->post(route('admin.content-trash.releases.restore', $publishedRelease))->assertRedirect();
        $restoredRelease = NewRelease::findOrFail($publishedRelease->id);
        $this->assertFalse($restoredRelease->is_active);
        $this->assertSame(NewRelease::REVIEW_PENDING, $restoredRelease->review_status);
        $this->assertSame('storage/audio/bulk-single.mp3', $restoredRelease->audio_path);
        $this->assertSame('bulk-release-msg@example.test', $restoredRelease->source_message_id);

        Mail::assertNothingSent();
    }

    public function test_admin_layout_applies_wide_container_to_dense_views_and_comfortable_widths_to_forms(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.editorial.index'))
            ->assertOk()
            ->assertSee('data-theme="pinion-dark"', false)
            ->assertSee('max-w-[96rem]', false);

        $this->actingAs($this->admin)
            ->get(route('admin.new-releases.index'))
            ->assertOk()
            ->assertSee('max-w-[96rem]', false);

        $this->actingAs($this->admin)
            ->get(route('admin.songs.create'))
            ->assertOk()
            ->assertSee('max-w-4xl', false)
            ->assertDontSee('max-w-[96rem]', false);

        $this->actingAs($this->admin)
            ->get(route('admin.posts.create'))
            ->assertOk()
            ->assertSee('max-w-7xl', false)
            ->assertDontSee('max-w-[96rem]', false);
    }
}
