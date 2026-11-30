<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PostImageFramingTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_framing_prefers_upper_center_and_manual_overrides_and_resets_on_image_change(): void
    {
        $post = Post::create([
            'title' => 'Devin Townsend anuncia gira',
            'slug' => 'devin-townsend-anuncia-gira',
            'featured_image' => 'assets/lucille/blog/test-a.jpg',
            'content' => [['type' => 'paragraph', 'value' => 'Contenido de prueba']],
            'is_published' => true,
            'status' => 'published',
            'published_at' => now(),
            'categories' => ['Noticias Rock'],
        ]);

        // Automatic default: centered horizontally with upper preference
        $this->assertSame('50% 22%', $post->featuredImageObjectPosition());
        $this->assertSame('50% 22%', Post::resolveObjectPosition(['image_focal_mode' => 'auto']));

        // Manual override
        $post->update([
            'image_focal_mode' => 'manual',
            'image_focal_x' => 35,
            'image_focal_y' => 14,
        ]);
        $post->refresh();
        $this->assertSame('35% 14%', $post->featuredImageObjectPosition());

        // Replacing featured_image automatically resets framing back to auto
        $post->update([
            'featured_image' => 'assets/lucille/blog/test-b.jpg',
        ]);
        $post->refresh();
        $this->assertSame('auto', $post->image_focal_mode);
        $this->assertNull($post->image_focal_x);
        $this->assertNull($post->image_focal_y);
        $this->assertSame('50% 22%', $post->featuredImageObjectPosition());
    }

    public function test_single_post_shows_full_proportional_featured_image_without_forced_aspect_video_crop(): void
    {
        $post = Post::create([
            'title' => 'Noticia con retrato vertical',
            'slug' => 'noticia-retrato-vertical',
            'featured_image' => 'assets/lucille/blog/portrait.jpg',
            'image_source' => 'Foto: Prensa Oficial',
            'content' => [['type' => 'paragraph', 'value' => 'Texto del artículo']],
            'is_published' => true,
            'status' => 'published',
            'published_at' => now(),
            'categories' => ['Noticias Rock'],
        ]);

        $url = route('posts.single', [
            'year' => $post->published_at->format('Y'),
            'month' => $post->published_at->format('m'),
            'day' => $post->published_at->format('d'),
            'slug' => $post->slug,
        ]);

        $response = $this->get($url);
        $response->assertOk();
        $response->assertSee('object-fit: contain; object-position: 50% 22%;', false);
        $response->assertSee('Foto: Prensa Oficial');
        $response->assertDontSee('embedded-wall-socket overflow-hidden rounded-xl border border-white/5 aspect-video', false);
    }

    public function test_admin_update_saves_manual_focal_point_and_resets_when_image_changes(): void
    {
        $admin = User::factory()->create([
            'is_admin' => true,
        ]);

        $post = Post::create([
            'title' => 'Artículo editorial',
            'slug' => 'articulo-editorial-framing',
            'featured_image' => 'assets/lucille/blog/first.jpg',
            'content' => [['type' => 'paragraph', 'value' => 'Cuerpo']],
            'is_published' => false,
            'status' => 'draft',
            'categories' => ['Noticias Rock'],
        ]);

        $this->actingAs($admin)->put(route('admin.posts.update', $post), [
            '_action' => 'draft',
            'title' => 'Artículo editorial',
            'slug' => 'articulo-editorial-framing',
            'featured_image' => 'assets/lucille/blog/first.jpg',
            'content_text' => 'Cuerpo',
            'image_focal_mode' => 'manual',
            'image_focal_x' => 42,
            'image_focal_y' => 15,
        ])->assertRedirect();

        $post->refresh();
        $this->assertSame('manual', $post->image_focal_mode);
        $this->assertSame(42, $post->image_focal_x);
        $this->assertSame(15, $post->image_focal_y);

        // Replacing image URL resets manual focal point to auto even if form still sent manual
        $this->actingAs($admin)->put(route('admin.posts.update', $post), [
            '_action' => 'draft',
            'title' => 'Artículo editorial',
            'slug' => 'articulo-editorial-framing',
            'featured_image' => 'assets/lucille/blog/second.jpg',
            'content_text' => 'Cuerpo',
            'image_focal_mode' => 'manual',
            'image_focal_x' => 42,
            'image_focal_y' => 15,
        ])->assertRedirect();

        $post->refresh();
        $this->assertSame('auto', $post->image_focal_mode);
        $this->assertNull($post->image_focal_x);
        $this->assertNull($post->image_focal_y);
    }
}
