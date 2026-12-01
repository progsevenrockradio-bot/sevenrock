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
        $this->assertStringContainsString('sevenrock-card-motion-reveal', $postGridHtml);
        $this->assertStringContainsString('sevenrock-card-motion-media', $postGridHtml);
        $this->assertStringContainsString('object-position: 50% 8%;', $postGridHtml);
        $this->assertStringNotContainsString('group-hover:scale-105', $postGridHtml);

        $css = file_get_contents(resource_path('css/app.css')) ?: '';
        $this->assertStringContainsString('translate3d(10px, 58%, 0) rotate(-4.5deg)', $css);
        $this->assertStringContainsString('.sevenrock-card-motion-reveal', $css);
        $this->assertStringContainsString('@media (hover: none), (pointer: coarse)', $css);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
        $this->assertStringContainsString('.blog-card-premium.sevenrock-card-motion:hover', $css);
        $this->assertStringContainsString('translate3d(10px, 72%, 0) rotate(-3deg)', $css);
        $this->assertStringContainsString('.muro-card .muro-card-bio-static', $css);
        $this->assertStringContainsString('@media (hover: none), (pointer: coarse), (prefers-reduced-motion: reduce)', $css);

        $releasesTemplate = file_get_contents(resource_path('views/pages/new-releases-index.blade.php')) ?: '';
        $this->assertStringNotContainsString('hover:-translate-y-2', $releasesTemplate);
        $this->assertStringContainsString('sevenrock-card-motion-reveal', $releasesTemplate);

        $blogStandardTemplate = file_get_contents(resource_path('views/pages/blog-standard.blade.php')) ?: '';
        $this->assertStringNotContainsString('class="block hero-slide" style="background-image:', $blogStandardTemplate);
        $this->assertStringContainsString('sevenrock-card-motion-reveal', $blogStandardTemplate);
    }
}

