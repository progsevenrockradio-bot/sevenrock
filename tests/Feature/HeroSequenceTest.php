<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ThemeSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HeroSequenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_hero_renders_exact_sequence_timings_torn_paper_cards_and_controls(): void
    {
        $slides = [
            ['image' => 'assets/lucille/pedalboard-1511069_1920.jpg', 'role' => 'opening'],
            ['image' => 'assets/lucille/man-597179_1920.jpg', 'role' => 'closing'],
        ];

        $autoSlides = [
            [
                'type' => 'group-cards',
                'group' => 'programs',
                'label' => 'Programas',
                'cards' => [[
                    'image' => 'https://example.com/prog.jpg',
                    'object_position' => '50% 15%',
                    'title' => 'ELY ROCK',
                    'subtitle' => 'Ely',
                    'schedule' => 'VIERNES · 20:00',
                    'badge' => 'En vivo',
                    'url' => 'https://example.com/programas/ely-rock',
                    'external' => false,
                    'action_label' => 'Ver programa',
                    'is_main' => true,
                    'tilt' => -2.4,
                ]],
            ],
            [
                'type' => 'group-cards',
                'group' => 'news',
                'label' => 'Noticias Rock',
                'cards' => [[
                    'image' => 'https://example.com/news.jpg',
                    'object_position' => '50% 8%',
                    'title' => 'Noticia de prueba',
                    'subtitle' => '30 de noviembre',
                    'schedule' => '',
                    'badge' => 'Noticia',
                    'url' => 'https://example.com/2026/11/30/noticia-prueba',
                    'external' => false,
                    'action_label' => 'Leer noticia',
                    'is_main' => true,
                    'tilt' => 1.8,
                ]],
            ],
            [
                'type' => 'group-cards',
                'group' => 'ephemerides',
                'label' => 'Efemérides del Rock',
                'cards' => [[
                    'image' => 'https://example.com/efem.jpg',
                    'object_position' => '50% 8%',
                    'title' => 'Efeméride de hoy',
                    'subtitle' => '30 de noviembre',
                    'schedule' => '',
                    'badge' => 'Efeméride',
                    'url' => 'https://example.com/2026/11/30/efemeride',
                    'external' => false,
                    'action_label' => 'Leer efeméride',
                    'is_main' => true,
                    'tilt' => -1.6,
                ]],
            ],
            [
                'type' => 'group-cards',
                'group' => 'releases',
                'label' => 'Nuevos Lanzamientos',
                'cards' => [[
                    'image' => 'https://example.com/rel.jpg',
                    'object_position' => '50% 15%',
                    'title' => 'Álbum Nuevo',
                    'subtitle' => 'Banda X',
                    'schedule' => '',
                    'badge' => 'Lanzamiento',
                    'url' => 'https://example.com/new-releases/album-nuevo',
                    'external' => false,
                    'action_label' => 'Ver lanzamiento',
                    'is_main' => true,
                    'tilt' => 2.2,
                ]],
            ],
            [
                'type' => 'group-cards',
                'group' => 'videos',
                'label' => 'Vídeos Destacados',
                'cards' => [[
                    'image' => 'https://example.com/vid.jpg',
                    'object_position' => '50% 10%',
                    'title' => 'Quiz Show — XONO',
                    'subtitle' => '',
                    'schedule' => '',
                    'badge' => 'Nuevo vídeo',
                    'url' => 'https://youtu.be/VGh41rlnN4o',
                    'external' => true,
                    'action_label' => 'Ver vídeo',
                    'is_main' => true,
                    'tilt' => -2.4,
                ]],
            ],
        ];

        $html = view('components.sections.hero-rocks', [
            'slides' => $slides,
            'autoSlides' => $autoSlides,
            'interval' => 5000,
            'transition' => 'slide',
        ])->render();

        // Exact 7 slides: opening (10000), 5 groups (5000), closing (10000)
        $this->assertStringContainsString('[10000,5000,5000,5000,5000,5000,10000]', $html);
        $this->assertStringContainsString('data-hero-role="opening"', $html);
        $this->assertStringContainsString('data-hero-group="programs"', $html);
        $this->assertStringContainsString('data-hero-group="news"', $html);
        $this->assertStringContainsString('data-hero-group="ephemerides"', $html);
        $this->assertStringContainsString('data-hero-group="releases"', $html);
        $this->assertStringContainsString('data-hero-group="videos"', $html);
        $this->assertStringContainsString('data-hero-role="closing"', $html);

        // Actionable destinations and torn paper + focal preservation
        $this->assertStringContainsString('aria-label="Ver programa: ELY ROCK"', $html);
        $this->assertStringContainsString('aria-label="Leer noticia: Noticia de prueba"', $html);
        $this->assertStringContainsString('aria-label="Leer efeméride: Efeméride de hoy"', $html);
        $this->assertStringContainsString('aria-label="Ver lanzamiento: Álbum Nuevo"', $html);
        $this->assertStringContainsString('aria-label="Ver vídeo: Quiz Show — XONO"', $html);
        $this->assertStringContainsString('object-position: 50% 8%;', $html);
        $this->assertStringContainsString('object-position: 50% 10%;', $html);
        $this->assertStringContainsString('filter: url(#torn-paper);', $html);

        // Controls & accessibility
        $this->assertStringContainsString('aria-label="Diapositiva anterior"', $html);
        $this->assertStringContainsString('aria-label="Siguiente diapositiva"', $html);
        $this->assertStringContainsString(':inert="active !== 0"', $html);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $html);
    }

    public function test_hero_omits_empty_intermediate_groups(): void
    {
        $slides = [
            ['image' => 'assets/lucille/pedalboard-1511069_1920.jpg', 'role' => 'opening'],
            ['image' => 'assets/lucille/man-597179_1920.jpg', 'role' => 'closing'],
        ];

        $autoSlides = [
            [
                'type' => 'group-cards',
                'group' => 'ephemerides',
                'label' => 'Efemérides del Rock',
                'cards' => [],
            ],
            [
                'type' => 'group-cards',
                'group' => 'news',
                'label' => 'Noticias Rock',
                'cards' => [[
                    'image' => 'https://example.com/news.jpg',
                    'object_position' => '50% 8%',
                    'title' => 'Noticia única',
                    'subtitle' => '',
                    'schedule' => '',
                    'badge' => 'Noticia',
                    'url' => 'https://example.com/news/1',
                    'external' => false,
                    'action_label' => 'Leer noticia',
                    'is_main' => true,
                    'tilt' => -2.0,
                ]],
            ],
        ];

        $html = view('components.sections.hero-rocks', [
            'slides' => $slides,
            'autoSlides' => $autoSlides,
            'interval' => 5000,
            'transition' => 'slide',
        ])->render();

        $this->assertStringContainsString('[10000,5000,10000]', $html);
        $this->assertStringNotContainsString('data-hero-group="ephemerides"', $html);
        $this->assertStringContainsString('data-hero-group="news"', $html);
    }

    public function test_theme_settings_saves_seasonal_hero_roles_and_interval(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $role = \Spatie\Permission\Models\Role::findOrCreate('Super Admin', 'web');
        $admin->assignRole($role);
        ThemeSetting::query()->create(ThemeSetting::defaults());

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->put(route('admin.settings.update'), [
                'site_name' => 'Seven Rock Radio',
                'brand_mark' => 'Seven Rock Radio',
                'brand_mark_font' => 'Rock Salt',
                'brand_display_mode' => 'both',
                'logo_height' => 48,
                'body_font' => 'Open Sans',
                'heading_font' => 'Oswald',
                'accent_color' => '#c32720',
                'nav_color' => '#081a24',
                'surface_color' => '#101012',
                'body_color' => '#7b7b7b',
                'heading_color' => '#dcdcdc',
                'line_color' => '#757575',
                'email_daily_posts_limit' => 5,
                'email_daily_releases_limit' => 5,
                'post_duplicate_similarity_threshold' => 0.85,
                'hero_slides_interval' => 5,
                'hero_slides_transition' => 'slide',
                'hero_slides' => [
                    [
                        'image' => 'https://example.com/opening.jpg',
                        'role' => 'opening',
                        'media_type' => 'image',
                        'duration_seconds' => 10,
                    ],
                    [
                        'image' => 'https://example.com/closing-poster.jpg',
                        'role' => 'closing',
                        'media_type' => 'video',
                        'video_url' => 'https://example.com/closing.mp4',
                        'duration_seconds' => 12,
                    ],
                ],
            ])
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHasNoErrors();

        $fresh = ThemeSetting::current()->fresh();
        $this->assertSame(5000, $fresh->hero_slides_interval);
        $this->assertSame('opening', $fresh->hero_slides[0]['role']);
        $this->assertSame('closing', $fresh->hero_slides[1]['role']);
        $this->assertSame('video', $fresh->hero_slides[1]['media_type']);
        $this->assertSame(12, $fresh->hero_slides[1]['duration_seconds']);
    }

    public function test_hero_renders_time_of_day_ambient_layers_and_visibility_pause_guards(): void
    {
        $slides = [
            ['image' => 'assets/lucille/pedalboard-1511069_1920.jpg', 'role' => 'opening'],
            ['image' => 'assets/lucille/man-597179_1920.jpg', 'role' => 'closing'],
        ];

        $autoSlides = [
            [
                'type' => 'group-cards',
                'group' => 'news',
                'label' => 'Noticias Rock',
                'cards' => [[
                    'image' => 'https://example.com/news.jpg',
                    'object_position' => '50% 8%',
                    'title' => 'Noticia ambiente',
                    'subtitle' => '01 de diciembre',
                    'schedule' => '',
                    'badge' => 'Noticia',
                    'url' => 'https://example.com/2026/12/01/noticia-ambiente',
                    'external' => false,
                    'action_label' => 'Leer noticia',
                    'is_main' => true,
                    'tilt' => -1.5,
                ]],
            ],
        ];

        $html = view('components.sections.hero-rocks', [
            'slides' => $slides,
            'autoSlides' => $autoSlides,
            'interval' => 5000,
            'transition' => 'slide',
        ])->render();

        // Preserve sequence timings and card content
        $this->assertStringContainsString('[10000,5000,10000]', $html);
        $this->assertStringContainsString('aria-label="Leer noticia: Noticia ambiente"', $html);

        // Single shared ambient layer & CSS custom properties (never repeated per slide)
        $this->assertSame(1, substr_count($html, 'class="hero-ambient"'));
        $this->assertStringContainsString('data-hero-stage="background"', $html);
        $this->assertStringContainsString('data-hero-stage="foreground"', $html);
        $this->assertStringContainsString('hero-ambient__band--day', $html);
        $this->assertStringContainsString('hero-ambient__band--transition', $html);
        $this->assertStringContainsString('hero-ambient__twilight-glow', $html);
        $this->assertStringContainsString('hero-ambient__band--night', $html);
        $this->assertStringContainsString('hero-ambient__smoke--1', $html);
        $this->assertStringContainsString('hero-ambient__smoke--4', $html);
        $this->assertStringNotContainsString('hero-ambient__night-mist', $html);
        $this->assertStringContainsString('--hero-day-opacity', $html);
        $this->assertStringContainsString('--hero-transition-opacity', $html);
        $this->assertStringContainsString('--hero-night-opacity', $html);
        $this->assertStringContainsString('aria-hidden="true"', $html);

        // Local device clock + visibility/reduced-motion/mobile pause guards
        $this->assertStringContainsString('IntersectionObserver', $html);
        $this->assertStringContainsString('visibilitychange', $html);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $html);
        $this->assertStringContainsString('data-hero-ambient-paused', $html);
        $this->assertStringContainsString('computeAmbientForDate', $html);
    }

    public function test_hero_dev_ambient_selector_is_rendered_in_dev_and_omitted_in_production(): void
    {
        $slides = [
            ['image' => 'assets/lucille/pedalboard-1511069_1920.jpg', 'role' => 'opening'],
        ];

        $devHtml = view('components.sections.hero-rocks', [
            'slides' => $slides,
            'autoSlides' => [],
            'ambientDevControls' => true,
        ])->render();

        $this->assertStringContainsString('data-hero-ambient-dev-selector', $devHtml);
        $this->assertStringContainsString('ambientDevEnabled: true', $devHtml);
        $this->assertStringContainsString("setAmbientMode('day')", $devHtml);
        $this->assertStringContainsString("setAmbientMode('transition')", $devHtml);
        $this->assertStringContainsString("setAmbientMode('night')", $devHtml);

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        request()->query->set('hero_demo_groups', '1');

        try {
            $prodHtml = view('components.sections.hero-rocks', [
                'slides' => $slides,
                'autoSlides' => [],
            ])->render();
        } finally {
            request()->query->remove('hero_demo_groups');
            $this->app['env'] = $originalEnv;
        }

        $this->assertStringNotContainsString('data-hero-ambient-dev-selector', $prodHtml);
        $this->assertStringNotContainsString('Noticias Rock (demo)', $prodHtml);
        $this->assertStringContainsString('ambientDevEnabled: false', $prodHtml);
        $this->assertStringContainsString('data-hero-ambient-indicator', $prodHtml);
        $this->assertStringContainsString('Ambiente de día', $prodHtml);
        $this->assertStringContainsString('Atardecer', $prodHtml);
        $this->assertStringContainsString('Ambiente nocturno', $prodHtml);
    }

    public function test_hero_retires_generic_guitarist_slide_and_splits_group_headings_without_duplication(): void
    {
        $slides = [
            ['image' => 'assets/lucille/audience_opt.jpg', 'role' => 'opening', 'media_type' => 'image', 'duration_seconds' => 10],
            ['image' => 'assets/lucille/live-slider-bg.jpg', 'role' => 'closing', 'media_type' => 'image', 'duration_seconds' => 10],
        ];

        $makeCard = static fn (string $title): array => [
            'image' => 'https://example.com/card.jpg',
            'object_position' => '50% 8%',
            'title' => $title,
            'subtitle' => '',
            'schedule' => '',
            'badge' => 'Destacado',
            'url' => 'https://example.com/item',
            'external' => false,
            'action_label' => 'Ver',
            'is_main' => true,
            'tilt' => -2.0,
        ];

        $autoSlides = [
            [
                'type' => 'group-cards',
                'group' => 'news',
                'label' => 'Noticias Rock',
                'cards' => [$makeCard('Noticia demo')],
            ],
            [
                'type' => 'group-cards',
                'group' => 'programs',
                'label' => 'Programas',
                'cards' => [$makeCard('Programa demo')],
            ],
            [
                'type' => 'group-cards',
                'group' => 'videos',
                'label' => 'Vídeos',
                'cards' => [$makeCard('Vídeo demo')],
            ],
        ];

        $html = view('components.sections.hero-rocks', [
            'slides' => $slides,
            'autoSlides' => $autoSlides,
            'interval' => 5000,
            'transition' => 'slide',
            'dailyTribute' => [
                'id' => 'lemmy-2026',
                'artist' => 'Lemmy Kilmister',
                'date_label' => '2 de diciembre',
                'image' => 'https://example.com/lemmy.webp',
                'url' => 'https://example.com/navidad/lemmy-2026',
            ],
        ])->render();

        // Retira la fotografía genérica del guitarrista sin sustituirla por otra
        $this->assertStringNotContainsString('audience_opt.jpg', $html);
        $this->assertStringContainsString('lemmy.webp', $html);
        $this->assertStringContainsString('live-slider-bg.jpg', $html);

        // Encabezado de 2 palabras en columna (pastilla roja arriba + palabra blanca debajo)
        $this->assertStringContainsString('<span class="sr-only">Noticias Rock</span>', $html);
        $this->assertMatchesRegularExpression('/<h2 class="inline-flex flex-col items-center">\s*<span class="sr-only">Noticias Rock<\/span>/', $html);
        $this->assertMatchesRegularExpression('/aria-hidden="true"[^>]*>\s*Noticias\s*<\/span>/', $html);
        $this->assertMatchesRegularExpression('/aria-hidden="true"[^>]*>\s*Rock\s*<\/span>/', $html);

        // Encabezados de 1 palabra en una sola línea, sin separación ni duplicación audible
        $this->assertMatchesRegularExpression('/<h2 class="inline-flex flex-row flex-nowrap items-baseline justify-center whitespace-nowrap">\s*<span class="sr-only">Programas<\/span>/', $html);
        $this->assertMatchesRegularExpression('/aria-hidden="true"[^>]*>Prog<\/span><span aria-hidden="true"[^>]*>ramas<\/span>/', $html);

        $this->assertMatchesRegularExpression('/<h2 class="inline-flex flex-row flex-nowrap items-baseline justify-center whitespace-nowrap">\s*<span class="sr-only">Vídeos<\/span>/', $html);
        $this->assertMatchesRegularExpression('/aria-hidden="true"[^>]*>Víd<\/span><span aria-hidden="true"[^>]*>eos<\/span>/', $html);
    }
}
