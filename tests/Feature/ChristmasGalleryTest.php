<?php

namespace Tests\Feature;

use App\Services\ChristmasGallery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class ChristmasGalleryTest extends TestCase
{
    private array $fixtures = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['christmas_gallery.enabled' => true]);
        // Unique private fixtures, no DB writes and no real campaign file changes.
        $items = config('christmas_gallery.items');
        foreach ($items as &$item) {
            foreach (['file', 'thumbnail'] as $key) {
                $item[$key] = 'test-'.bin2hex(random_bytes(6)).'.webp';
                $path = storage_path('app/private/christmas-gallery/'.$item[$key]);
                if (! is_dir(dirname($path))) mkdir(dirname($path), 0755, true);
                file_put_contents($path, 'RIFF-test-WEBP');
                $this->fixtures[] = $path;
            }
        }
        config(['christmas_gallery.items' => $items]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        foreach ($this->fixtures as $path) if (is_file($path)) unlink($path);
        parent::tearDown();
    }

    public function test_future_cover_is_absent_and_direct_requests_are_rejected(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 12:00', 'Europe/Madrid'));
        $this->getJson(route('christmas.state'))->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('current.id', 'lemmy-2026')
            ->assertDontSee('Freddie')->assertDontSee('freddie-2026');
        foreach (['full', 'thumb'] as $size) {
            $this->get(route('christmas.image', ['id' => 'freddie-2026', 'size' => $size]))->assertNotFound();
        }
        $this->get(route('christmas.show', ['id' => 'freddie-2026']))->assertNotFound();
        $this->get('/storage/%2e%2e/private/christmas-gallery/'.config('christmas_gallery.items.1.file'))->assertForbidden();
        $image = $this->get(route('christmas.image', ['id' => 'lemmy-2026', 'size' => 'full']))
            ->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertTrue($image->headers->hasCacheControlDirective('private'));
        $this->assertTrue($image->headers->hasCacheControlDirective('no-store'));
        $this->get(route('christmas.show', ['id' => 'lemmy-2026']))->assertOk()->assertSee('Lemmy Kilmister');
        $this->get(route('christmas.preview'))->assertNotFound();
    }

    public function test_madrid_midnight_releases_freddie_and_keeps_lemmy(): void
    {
        CarbonImmutable::setTestNow('2026-12-02 22:59:59 UTC');
        $gallery = app(ChristmasGallery::class);
        $this->assertCount(1, $gallery->snapshot()['items']);
        CarbonImmutable::setTestNow('2026-12-02 23:00:00 UTC');
        $snapshot = $gallery->snapshot();
        $this->assertCount(2, $snapshot['items']);
        $this->assertSame('freddie-2026', $snapshot['current']['id']);
        $this->assertFalse($snapshot['items'][0]['is_today']);
        $this->assertTrue($snapshot['items'][1]['is_today']);
        $this->get(route('christmas.image', ['id' => 'freddie-2026', 'size' => 'thumb']))->assertOk();
    }

    public function test_opening_is_daily_cover_but_following_groups_and_closing_are_preserved(): void
    {
        CarbonImmutable::setTestNow('2026-12-02 12:00:00 UTC');
        $snapshot = app(ChristmasGallery::class)->snapshot();
        $html = Blade::render('<x-sections.hero-rocks :slides="$slides" :auto-slides="$groups" :daily-tribute="$daily" :ambient-dev-controls="false" />', [
            'slides' => [['image' => 'original-opening.jpg', 'role' => 'opening'], ['image' => 'original-closing.jpg', 'role' => 'closing']],
            'groups' => [['group' => 'programs', 'cards' => [[
                'title' => 'Programa real', 'image' => '', 'url' => '/programas/real',
                'action_label' => 'Ver programa', 'external' => false,
                'subtitle' => 'Conductor', 'schedule' => '', 'badge' => '', 'tilt' => 0,
                'object_position' => '50% 50%', 'is_main' => true,
            ]]]],
            'daily' => $snapshot['current'],
        ]);
        $this->assertStringContainsString('data-christmas-opening', $html);
        $this->assertStringContainsString('data-hero-role="opening"', $html);
        $this->assertStringContainsString('data-hero-duration="10000"', $html);
        $this->assertStringContainsString('data-hero-group="programs"', $html);
        $this->assertStringContainsString('original-closing.jpg', $html);
        $this->assertStringNotContainsString('freddie-2026', $html);
    }

    public function test_after_reyes_normal_opening_returns_but_archive_remains(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-07', 'Europe/Madrid'));
        $snapshot = app(ChristmasGallery::class)->snapshot();
        $this->assertNull($snapshot['current']);
        $this->assertCount(7, $snapshot['items']);
        config(['christmas_gallery.enabled' => false]);
        $this->assertSame([], app(ChristmasGallery::class)->released());
        $this->get(route('christmas.image', ['id' => 'lemmy-2026', 'size' => 'full']))->assertNotFound();
    }

    public function test_gallery_contains_only_released_items_with_accessible_dialog_and_fallback(): void
    {
        CarbonImmutable::setTestNow('2026-12-02 12:00:00 UTC');
        $html = Blade::render('<x-home.christmas-gallery :snapshot="$snapshot" />', ['snapshot' => app(ChristmasGallery::class)->snapshot()]);
        $this->assertStringContainsString('Lemmy Kilmister', $html);
        $this->assertStringNotContainsString('Freddie', $html);
        $this->assertStringContainsString('<dialog', $html);
        $this->assertStringContainsString('<noscript>', $html);
        $this->assertStringContainsString('christmas-dialog-title', $html);
        $this->assertStringContainsString('w-[104px]', $html);
        $this->assertStringContainsString('christmas-preview-popover', $html);
        $this->assertStringContainsString('w-[340px]', $html);
        $this->assertStringContainsString('@keydown.escape.window="hidePreview(true)"', $html);
    }

    public function test_three_day_teasers_contain_only_dates_and_never_unlock_future_artwork(): void
    {
        CarbonImmutable::setTestNow('2026-12-04 12:00:00 UTC');
        $response = $this->getJson(route('christmas.state'))->assertOk()
            ->assertJsonPath('current.id', 'bowie-2026')->assertJsonCount(3, 'items')
            ->assertJsonCount(3, 'upcoming');
        $this->assertSame(['2026-12-05', '2026-12-06', '2026-12-07'], array_column($response->json('upcoming'), 'date'));
        foreach ($response->json('upcoming') as $teaser) {
            $this->assertSame(['date', 'date_label'], array_keys($teaser));
        }
        foreach (['acdc-bon-2026', 'kiss-2026', 'king-diamond-2026', 'acdc-brian-2026'] as $id) {
            $response->assertDontSee($id);
            foreach (['full', 'thumb'] as $size) {
                $this->get(route('christmas.image', ['id' => $id, 'size' => $size]))->assertNotFound();
            }
            $this->get(route('christmas.show', ['id' => $id]))->assertNotFound();
        }
        CarbonImmutable::setTestNow('2026-12-04 23:00:00 UTC');
        $snapshot = app(ChristmasGallery::class)->snapshot();
        $this->assertSame('acdc-bon-2026', $snapshot['current']['id']);
        $this->assertSame(['2026-12-06', '2026-12-07', '2026-12-08'], array_column($snapshot['upcoming'], 'date'));
        foreach ([6 => 'kiss-2026', 7 => 'king-diamond-2026', 8 => 'acdc-brian-2026'] as $day => $id) {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-'.$day.' 00:00', 'Europe/Madrid'));
            $this->assertSame($id, app(ChristmasGallery::class)->snapshot()['current']['id']);
        }
        $this->assertSame([], app(ChristmasGallery::class)->snapshot()['upcoming']);
    }
}
