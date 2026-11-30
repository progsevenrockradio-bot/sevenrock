<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MasterProgram;
use App\Models\NewRelease;
use App\Models\Post;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CardImageMotionTest extends TestCase
{
    use RefreshDatabase;

    public function test_card_image_tilt_shift_motion_is_scoped_to_news_ephemerides_releases_and_muro(): void
    {
        $postGridHtml = view('components.ui.post-grid', [
            'posts' => [[
                'title' => 'Noticia con movimiento',
                'date' => '01 de diciembre de 2026',
                'category' => 'Noticias Rock',
                'excerpt' => 'Resumen',
                'has_image' => true,
                'image' => 'https://example.com/news.jpg',
                'image_alt' => 'Noticia',
                'image_object_position' => '50% 8%',
                'url' => 'https://example.com/news/1',
            ]],
        ])->render();

        $this->assertStringContainsString('sevenrock-card-motion', $postGridHtml);
        $this->assertStringContainsString('sevenrock-card-motion-frame', $postGridHtml);
        $this->assertStringContainsString('sevenrock-card-motion-media', $postGridHtml);
        $this->assertStringContainsString('object-position: 50% 8%;', $postGridHtml);
        $this->assertStringNotContainsString('group-hover:scale-105', $postGridHtml);

        $css = file_get_contents(resource_path('css/app.css')) ?: '';
        $this->assertStringContainsString('translate3d(10px, 14px, 0) rotate(3.2deg)', $css);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
    }
}
