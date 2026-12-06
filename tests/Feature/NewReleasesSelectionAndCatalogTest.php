<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\NewRelease;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class NewReleasesSelectionAndCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $compiledPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sevenrock-view-cache';
        if (! is_dir($compiledPath)) {
            mkdir($compiledPath, 0777, true);
        }

        config([
            'view.compiled' => $compiledPath,
            'app.timezone' => 'Europe/Madrid',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 6, 18, 0, 0, 'Europe/Madrid'));
        Cache::flush();
        Http::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createRelease(array $overrides = []): NewRelease
    {
        return NewRelease::withoutEvents(static function () use ($overrides): NewRelease {
            $slug = (string) ($overrides['slug'] ?? ('release-' . uniqid()));
            $release = NewRelease::query()->create(array_merge([
                'title' => 'Lanzamiento de Prueba',
                'slug' => $slug,
                'artist_name' => 'Banda de Prueba',
                'release_type' => 'single',
                'released_at' => '2026-11-15',
                'published_at' => Carbon::create(2026, 11, 20, 12, 0, 0, 'Europe/Madrid'),
                'cover_image' => 'https://cdn.example.test/cover-' . $slug . '.jpg',
                'description' => 'Reseña limpia de prueba para validar orden y catálogo.',
                'audio_path' => null,
                'spotify_url' => null,
                'youtube_url' => null,
                'official_url' => null,
                'is_active' => true,
                'show_in_feed' => true,
                'review_status' => NewRelease::REVIEW_PUBLISHED,
                'security_status' => 'passed',
                'is_embargo_active' => false,
                'embargo_until' => null,
                'origin' => 'email',
            ], $overrides));

            return $release->fresh();
        });
    }

    public function test_december_release_orders_ahead_of_october_and_november_even_if_published_earlier_across_home_hero_and_catalog(): void
    {
        $pendulum = $this->createRelease([
            'title' => 'Pendulum',
            'slug' => 'pendulum-measure-for-measure',
            'artist_name' => 'Measure for Measure',
            'released_at' => '2026-12-04',
            'published_at' => Carbon::create(2026, 12, 5, 10, 0, 0, 'Europe/Madrid'),
            'spotify_url' => 'https://open.spotify.com/track/pendulum',
            'youtube_url' => 'https://www.youtube.com/watch?v=pendulum123',
        ]);

        // Desempate misma fecha musical (27 nov): mayor published_at debe ir primero
        $novOlderPublished = $this->createRelease([
            'title' => 'Lobotomy',
            'slug' => 'lobotomy-basharan',
            'artist_name' => 'Basharan',
            'released_at' => '2026-11-27',
            'published_at' => Carbon::create(2026, 11, 28, 9, 0, 0, 'Europe/Madrid'),
            'spotify_url' => 'https://open.spotify.com/track/lobotomy',
        ]);

        $novNewerPublished = $this->createRelease([
            'title' => 'Towards The Sun',
            'slug' => 'towards-the-sun-ronaldo-aguiar',
            'artist_name' => 'Ronaldo Aguiar',
            'released_at' => '2026-11-27',
            'published_at' => Carbon::create(2026, 12, 6, 12, 0, 0, 'Europe/Madrid'),
            'youtube_url' => 'https://www.youtube.com/watch?v=towards123',
        ]);

        // Publicado hoy con ID más alto, pero lanzamiento real de octubre -> nunca desplaza a diciembre ni noviembre
        $octAddedToday = $this->createRelease([
            'title' => 'Main Line',
            'slug' => 'main-line-snake-mountain',
            'artist_name' => 'SNAKE MOUNTAIN REVIVAL',
            'released_at' => '2026-10-19',
            'published_at' => Carbon::create(2026, 12, 6, 17, 30, 0, 'Europe/Madrid'),
            'youtube_url' => 'https://www.youtube.com/watch?v=mainline123',
        ]);

        // Portada: orden exacto por released_at DESC, luego published_at DESC, luego id DESC
        $home = $this->get(route('home'));
        $home->assertOk();

        $homeReleases = $home->viewData('newReleases');
        $this->assertSame([
            $pendulum->id,
            $novNewerPublished->id,
            $novOlderPublished->id,
            $octAddedToday->id,
        ], $homeReleases->pluck('id')->all());

        $homeHtml = $home->getContent();
        $heroReleasesChunk = Str::between($homeHtml, 'data-hero-group="releases"', '</section>');
        $this->assertNotSame('', $heroReleasesChunk);
        $this->assertLessThan(
            strpos($heroReleasesChunk, 'Main Line'),
            strpos($heroReleasesChunk, 'Pendulum')
        );
        $this->assertLessThan(
            strpos($heroReleasesChunk, 'Towards The Sun'),
            strpos($heroReleasesChunk, 'Pendulum')
        );
        $this->assertStringContainsString('Lanzamiento: 4 de diciembre de 2026', $heroReleasesChunk);

        $home->assertSeeInOrder([
            'Pendulum',
            'Towards The Sun',
            'Lobotomy',
            'Main Line',
        ]);
        $home->assertSee('Lanzamiento:');
        $home->assertSee('4 de diciembre de 2026');
        $home->assertSee('Publicado en Seven Rock Radio:');

        // Catálogo (/new-releases, redirecciones /lanzamientos y /lanzamientos/{slug})
        $this->get('/lanzamientos')->assertRedirect('/new-releases');
        $this->followingRedirects()
            ->get('/lanzamientos')
            ->assertOk()
            ->assertSeeInOrder([
                'Pendulum',
                'Towards The Sun',
                'Lobotomy',
                'Main Line',
            ]);

        $this->get('/lanzamientos/' . $pendulum->slug)
            ->assertRedirect(route('new-releases.single', $pendulum->slug));
        $this->followingRedirects()
            ->get('/lanzamientos/' . $pendulum->slug)
            ->assertOk()
            ->assertSee('Pendulum')
            ->assertSee('Measure for Measure')
            ->assertSee('Lanzamiento:')
            ->assertSee('4 de diciembre de 2026')
            ->assertSee('Publicado en Seven Rock Radio:')
            ->assertDontSee('<audio ', false);

        $catalog = $this->get(route('new-releases.index'));
        $catalog->assertOk()
            ->assertSeeInOrder([
                'Pendulum',
                'Towards The Sun',
                'Lobotomy',
                'Main Line',
            ])
            ->assertSee('Lanzamiento:')
            ->assertSee('Publicado en Seven Rock Radio:');
    }

    public function test_tie_breaks_by_id_when_released_at_and_published_at_match(): void
    {
        $sharedReleaseDate = '2026-12-01';
        $sharedPublishedAt = Carbon::create(2026, 12, 2, 15, 0, 0, 'Europe/Madrid');

        $first = $this->createRelease([
            'title' => 'Primer Registro Empatado',
            'slug' => 'primer-registro-empatado',
            'released_at' => $sharedReleaseDate,
            'published_at' => $sharedPublishedAt,
        ]);
        $second = $this->createRelease([
            'title' => 'Segundo Registro Empatado',
            'slug' => 'segundo-registro-empatado',
            'released_at' => $sharedReleaseDate,
            'published_at' => $sharedPublishedAt,
        ]);

        $ids = NewRelease::query()->latestAvailableReleases()->pluck('id')->all();
        $this->assertSame([$second->id, $first->id], $ids);
    }

    public function test_release_without_mp3_with_spotify_or_youtube_renders_in_catalog_without_empty_player_or_broadcast_permission(): void
    {
        $spotifyOnly = $this->createRelease([
            'title' => 'Solo Spotify',
            'slug' => 'solo-spotify',
            'artist_name' => 'Measure for Measure',
            'released_at' => '2026-12-04',
            'audio_path' => null,
            'spotify_url' => 'https://open.spotify.com/album/abc123',
            'youtube_url' => null,
            'official_url' => null,
            'security_status' => 'passed',
        ]);

        $this->assertFalse($spotifyOnly->isApprovedForBroadcast());
        $this->assertFalse($spotifyOnly->canDispatchBroadcast());
        $this->assertFalse($spotifyOnly->isApprovedForArchive());

        $catalog = $this->get(route('new-releases.index'));
        $catalog->assertOk()
            ->assertSee('Solo Spotify')
            ->assertSee('https://open.spotify.com/album/abc123', false);

        $catalogHtml = $catalog->getContent();
        $this->assertStringNotContainsString('<audio ', $catalogHtml);
        $this->assertStringNotContainsString('Ver en YouTube', $catalogHtml);
        $this->assertStringNotContainsString('Enlace oficial', $catalogHtml);

        $single = $this->get(route('new-releases.single', $spotifyOnly->slug));
        $single->assertOk()
            ->assertSee('Solo Spotify')
            ->assertSee('Lanzamiento:')
            ->assertSee('4 de diciembre de 2026')
            ->assertSee('Publicado en Seven Rock Radio:')
            ->assertSee('https://open.spotify.com/album/abc123', false)
            ->assertDontSee('<audio ', false)
            ->assertDontSee('Escuchar Pista de Audio')
            ->assertDontSee('Ver en YouTube')
            ->assertDontSee('Enlace oficial');
    }

    public function test_unconfirmed_dates_and_future_releases_are_excluded_from_home_and_differentiated_in_catalog(): void
    {
        $available = $this->createRelease([
            'title' => 'Disponible Diciembre',
            'slug' => 'disponible-diciembre',
            'artist_name' => 'Measure for Measure',
            'released_at' => '2026-12-04',
            'published_at' => Carbon::create(2026, 12, 5, 10, 0, 0, 'Europe/Madrid'),
        ]);

        $future = $this->createRelease([
            'title' => 'Álbum Previsto 2027',
            'slug' => 'album-previsto-2027',
            'artist_name' => 'Vetten Äpärät',
            'released_at' => '2027-01-15',
            'published_at' => Carbon::create(2026, 12, 6, 16, 0, 0, 'Europe/Madrid'),
            'spotify_url' => 'https://open.spotify.com/album/future2027',
        ]);

        $unconfirmed = $this->createRelease([
            'title' => 'Tema Sin Fecha Confirmada',
            'slug' => 'tema-sin-fecha-confirmada',
            'artist_name' => 'Dämmerung',
            'released_at' => null,
            'published_at' => Carbon::create(2026, 12, 6, 17, 0, 0, 'Europe/Madrid'),
            'youtube_url' => 'https://www.youtube.com/watch?v=unconfirmed',
        ]);

        // En portada y hero solo entran los disponibles confirmados (ni futuros ni sin fecha)
        $home = $this->get(route('home'));
        $home->assertOk()
            ->assertSee('Disponible Diciembre')
            ->assertDontSee('Álbum Previsto 2027')
            ->assertDontSee('Tema Sin Fecha Confirmada');
        $this->assertSame([$available->id], $home->viewData('newReleases')->pluck('id')->all());

        // En /new-releases aparecen en sus bloques diferenciados
        $catalog = $this->get(route('new-releases.index'));
        $catalog->assertOk();
        $html = $catalog->getContent();

        $availableBlock = Str::between($html, 'id="catalogo-disponibles"', 'id="catalogo-proximos"');
        $upcomingBlock = Str::between($html, 'id="catalogo-proximos"', 'id="catalogo-sin-fecha"');
        $unconfirmedBlock = Str::after($html, 'id="catalogo-sin-fecha"');

        $this->assertStringContainsString('Disponible Diciembre', $availableBlock);
        $this->assertStringNotContainsString('Álbum Previsto 2027', $availableBlock);
        $this->assertStringNotContainsString('Tema Sin Fecha Confirmada', $availableBlock);

        $this->assertStringContainsString('Álbum Previsto 2027', $upcomingBlock);
        $this->assertStringContainsString('Próximo lanzamiento', $upcomingBlock);
        $this->assertStringContainsString('Lanzamiento previsto:', $upcomingBlock);
        $this->assertStringContainsString('15 de enero de 2027', $upcomingBlock);

        $this->assertStringContainsString('Tema Sin Fecha Confirmada', $unconfirmedBlock);
        $this->assertStringContainsString('Fecha no confirmada', $unconfirmedBlock);
        $this->assertStringContainsString('Publicado en Seven Rock Radio:', $unconfirmedBlock);

        // Ficha individual de futuro y sin fecha muestra la etiqueta correspondiente
        $this->get(route('new-releases.single', $future->slug))
            ->assertOk()
            ->assertSee('Próximo lanzamiento')
            ->assertSee('Lanzamiento previsto: 15 de enero de 2027');

        $this->get(route('new-releases.single', $unconfirmed->slug))
            ->assertOk()
            ->assertSee('Fecha no confirmada');
    }

    public function test_drafts_held_rejected_and_embargoed_records_remain_hidden_while_artist_accents_stay_intact(): void
    {
        $publicAccent = $this->createRelease([
            'title' => 'Äiti & I(m)MORTAL',
            'slug' => 'aiti-olyp',
            'artist_name' => 'ØLYP · Vetten Äpärät · Återfödd · HÄ/DA',
            'released_at' => '2026-12-03',
        ]);

        $blocked = [
            $this->createRelease(['title' => 'Oculto Inactivo', 'slug' => 'oculto-inactivo', 'is_active' => false, 'released_at' => '2026-12-06']),
            $this->createRelease(['title' => 'Oculto Pendiente', 'slug' => 'oculto-pendiente', 'review_status' => NewRelease::REVIEW_PENDING, 'released_at' => '2026-12-06']),
            $this->createRelease(['title' => 'Oculto Rechazado', 'slug' => 'oculto-rechazado', 'review_status' => NewRelease::REVIEW_REJECTED, 'released_at' => '2026-12-06']),
            $this->createRelease(['title' => 'Oculto Needs Review', 'slug' => 'oculto-needs-review', 'security_status' => 'needs_review', 'released_at' => '2026-12-06']),
            $this->createRelease(['title' => 'Oculto Held Security', 'slug' => 'oculto-held-security', 'security_status' => 'held_security', 'released_at' => '2026-12-06']),
            $this->createRelease(['title' => 'Oculto Embargo', 'slug' => 'oculto-embargo', 'is_embargo_active' => true, 'embargo_until' => now()->addDays(4), 'released_at' => '2026-12-06']),
            $this->createRelease(['title' => 'Oculto Publicación Futura', 'slug' => 'oculto-pub-futura', 'published_at' => now()->addHour(), 'released_at' => '2026-12-06']),
        ];

        $outsideFeed = $this->createRelease([
            'title' => 'Oculto Show In Feed False',
            'slug' => 'oculto-feed-false',
            'show_in_feed' => false,
            'released_at' => '2026-12-06',
        ]);

        $home = $this->get(route('home'));
        $catalog = $this->get(route('new-releases.index'));

        $home->assertOk()->assertSee('Äiti &amp; I(m)MORTAL', false)->assertSee('ØLYP · Vetten Äpärät · Återfödd · HÄ/DA');
        $catalog->assertOk()->assertSee('Äiti &amp; I(m)MORTAL', false)->assertSee('ØLYP · Vetten Äpärät · Återfödd · HÄ/DA');

        foreach ($blocked as $item) {
            $home->assertDontSee($item->title);
            $catalog->assertDontSee($item->title);
            $this->get(route('new-releases.single', $item->slug))->assertNotFound();
            $this->followingRedirects()->get('/lanzamientos/' . $item->slug)->assertNotFound();
        }

        $home->assertDontSee($outsideFeed->title);
        $catalog->assertDontSee($outsideFeed->title);
        $this->assertSame([$publicAccent->id], $home->viewData('newReleases')->pluck('id')->all());
    }
}

