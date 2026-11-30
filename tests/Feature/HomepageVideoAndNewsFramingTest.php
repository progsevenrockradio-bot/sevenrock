<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Post;
use App\Models\User;
use App\Models\Video;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomepageVideoAndNewsFramingTest extends TestCase
{
    use RefreshDatabase;

    public function test_video_feature_uses_top_biased_auto_framing_youtube_fallback_and_accessible_controls(): void
    {
        $manualVideo = Video::create([
            'title' => 'Quiz Show — XONO',
            'slug' => 'quiz-show-xono',
            'image' => 'https://media.sevenrockradio.com/catalog/releases/covers/xono.jpg',
            'youtube_url' => 'https://youtu.be/VGh41rlnN4o',
            'is_featured' => true,
            'is_manual' => true,
        ]);

        $autoNoImageVideo = Video::create([
            'title' => 'Banda Sin Portada',
            'slug' => 'banda-sin-portada',
            'image' => '',
            'youtube_url' => 'https://www.youtube.com/watch?v=3itWP5ImteM',
            'is_featured' => true,
            'is_manual' => false,
        ]);

        $html = view('components.sections.video-feature', [
            'videos' => collect([$manualVideo, $autoNoImageVideo]),
            'image' => null,
        ])->render();

        $this->assertStringContainsString('aspect-video', $html);
        $this->assertStringContainsString('object-cover', $html);
        $this->assertStringContainsString('object-position: 50% 10%;', $html);
        $this->assertStringContainsString('https://media.sevenrockradio.com/catalog/releases/covers/xono.jpg', $html);
        $this->assertStringContainsString('https://i.ytimg.com/vi/3itWP5ImteM/hqdefault.jpg', $html);
        $this->assertStringContainsString('Miniatura no disponible', $html);
        $this->assertStringContainsString('aria-label="Ver vídeo: Quiz Show — XONO"', $html);
        $this->assertStringContainsString('focus-visible:ring-2', $html);
        $this->assertStringContainsString('onfocus="switchVideoBackground(', $html);
    }

    public function test_video_controller_saves_manual_focal_and_resets_when_image_changes(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $video = Video::create([
            'title' => 'Video Prueba',
            'slug' => 'video-prueba',
            'image' => 'https://example.com/thumb-1.jpg',
            'youtube_url' => 'https://youtu.be/VGh41rlnN4o',
            'is_featured' => true,
            'is_manual' => true,
            'image_focal_mode' => 'auto',
        ]);

        // Set manual focal point without changing image
        $this->actingAs($admin)
            ->put(route('admin.videos.update', $video), [
                'title' => 'Video Prueba',
                'slug' => 'video-prueba',
                'youtube_url' => 'https://youtu.be/VGh41rlnN4o',
                'image' => 'https://example.com/thumb-1.jpg',
                'image_focal_mode' => 'manual',
                'image_focal_x' => 35,
                'image_focal_y' => 15,
                'is_featured' => '1',
            ])
            ->assertRedirect(route('admin.videos.index'));

        $video->refresh();
        $this->assertSame('manual', $video->image_focal_mode);
        $this->assertSame(35, $video->image_focal_x);
        $this->assertSame(15, $video->image_focal_y);
        $this->assertSame('35% 15%', $video->thumbnailObjectPosition());

        // Changing image resets focal mode back to auto
        $this->actingAs($admin)
            ->put(route('admin.videos.update', $video), [
                'title' => 'Video Prueba',
                'slug' => 'video-prueba',
                'youtube_url' => 'https://youtu.be/VGh41rlnN4o',
                'image' => 'https://example.com/thumb-2.jpg',
                'image_focal_mode' => 'manual',
                'image_focal_x' => 35,
                'image_focal_y' => 15,
                'is_featured' => '1',
            ])
            ->assertRedirect(route('admin.videos.index'));

        $video->refresh();
        $this->assertSame('auto', $video->image_focal_mode);
        $this->assertNull($video->image_focal_x);
        $this->assertNull($video->image_focal_y);
        $this->assertSame('50% 10%', $video->thumbnailObjectPosition());
    }

    public function test_latest_news_post_grid_reuses_top_biased_auto_and_manual_focal_framing(): void
    {
        $autoPosition = Post::resolveObjectPosition([
            'image_focal_mode' => 'auto',
            'image_focal_x' => null,
            'image_focal_y' => null,
        ]);
        $this->assertSame('50% 8%', $autoPosition);

        $manualPosition = Post::resolveObjectPosition([
            'image_focal_mode' => 'manual',
            'image_focal_x' => 42,
            'image_focal_y' => 14,
        ]);
        $this->assertSame('42% 14%', $manualPosition);

        $html = view('components.ui.post-grid', [
            'posts' => [
                [
                    'title' => 'Conception en Oslo',
                    'date' => '29 de noviembre de 2026',
                    'category' => 'Noticias Rock',
                    'excerpt' => 'Resumen de prueba',
                    'has_image' => true,
                    'image' => 'https://example.com/conception.jpg',
                    'image_alt' => 'Conception',
                    'image_object_position' => $autoPosition,
                    'url' => 'https://example.com/post-1',
                ],
                [
                    'title' => 'Ajuste manual',
                    'date' => '29 de noviembre de 2026',
                    'category' => 'Noticias Rock',
                    'excerpt' => 'Resumen manual',
                    'has_image' => true,
                    'image' => 'https://example.com/manual.jpg',
                    'image_alt' => 'Manual',
                    'image_object_position' => $manualPosition,
                    'url' => 'https://example.com/post-2',
                ],
            ],
        ])->render();

        $this->assertStringContainsString('object-position: 50% 8%;', $html);
        $this->assertStringContainsString('object-position: 42% 14%;', $html);
    }
}
