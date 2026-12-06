<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ExternalProgramSetting;
use App\Models\NewRelease;
use App\Models\ReleaseIntakeSender;
use App\Models\ReleaseIntakeSetting;
use App\Models\User;
use App\Services\AiParserManager;
use App\Services\ReleaseIntake\ReleaseBilingualReviewGenerator;
use App\Services\ReleaseIntake\ReleaseEmailIntakeService;
use App\Support\ReleasePublicContentPolicy;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

final class ReleasePublicPolicyAndMediaTest extends TestCase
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
            'filesystems.disks.backblaze.custom_url_resolves' => false,
            'services.external_programs.telegram_bot_token' => 'test-telegram-token',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 6, 22, 0, 0, 'Europe/Madrid'));
        Cache::flush();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        try {
            parent::tearDown();
        } finally {
            Mockery::close();
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createRelease(array $overrides = []): NewRelease
    {
        return NewRelease::withoutEvents(static function () use ($overrides): NewRelease {
            $slug = (string) ($overrides['slug'] ?? ('release-' . uniqid()));

            return NewRelease::query()->create(array_merge([
                'title' => 'Sample Track',
                'slug' => $slug,
                'artist_name' => 'Sample Band',
                'release_type' => 'album',
                'released_at' => '2026-11-15',
                'published_at' => Carbon::create(2026, 11, 20, 10, 0, 0, 'Europe/Madrid'),
                'cover_image' => 'https://cdn.example.test/' . $slug . '.jpg',
                'spotify_url' => null,
                'youtube_url' => null,
                'facebook_url' => null,
                'instagram_url' => null,
                'official_url' => null,
                'download_url' => null,
                'audio_path' => null,
                'is_active' => true,
                'show_in_feed' => true,
                'review_status' => NewRelease::REVIEW_PUBLISHED,
                'security_status' => 'passed',
                'origin' => 'email',
            ], $overrides))->fresh();
        });
    }

    public function test_blind_watchmaker_regression_sanitizes_public_views_while_preserving_original_admin_data_and_structured_buttons(): void
    {
        Http::fake();

        $rawDesc = "La banda BLIND WATCHMAKER ha lanzado su nuevo álbum titulado \"Behold The Event Horizon\". Este trabajo ya está disponible para su difusión y reseña, buscando captar la atención de los medios especializados y los fans del rock.\n\n"
            . "La banda invita a explorar su propuesta musical a través de este lanzamiento, que promete ser una adición significativa al panorama del rock actual.\n\n"
            . "Para más información y material promocional, incluyendo MP3s, portada, fotos, logo y biografía, se puede acceder al siguiente enlace de Dropbox: https://www.dropbox.com/scl/fo/n5047pw48ue5ovjphxud3/AGWqJ98B00o-cUQRsZV5sCQ?rlkey=q9tc353bb0qr942eifjc1c69l&st=eskmz9uy&e=1&dl=0\n\n"
            . "También puedes escuchar el álbum completo en YouTube: https://www.youtube.com/watch?v=AtVZjTqJ2Kw\n\n"
            . "Sigue a BLIND WATCHMAKER en sus redes:\n"
            . "Bandcamp: https://blindwatchmaker1.bandcamp.com\n"
            . "Facebook: https://www.facebook.com/profile.php?id=61562406193966\n"
            . 'YouTube: https://www.youtube.com/@BLINDWATCHMAKER2024';

        $blind = $this->createRelease([
            'title' => 'Behold The Event Horizon',
            'slug' => 'behold-the-event-horizon-blind-watchmaker',
            'artist_name' => 'BLIND WATCHMAKER',
            'released_at' => '2026-10-15',
            'cover_image' => 'https://cdn.example.test/blind-logo.png',
            'official_url' => 'https://blindwatchmaker1.bandcamp.com',
            'download_url' => 'https://www.dropbox.com/scl/fo/n5047pw48ue5ovjphxud3/kit',
            'facebook_url' => 'https://www.facebook.com/profile.php?id=61562406193966',
            'instagram_url' => 'https://www.instagram.com/blindwatchmakerband',
            'spotify_url' => 'https://open.spotify.com/album/validbw123',
            'youtube_url' => 'https://www.youtube.com/watch?v=AtVZjTqJ2Kw',
            'audio_path' => 'https://cdn.example.test/authorized-bw.mp3',
            'description' => $rawDesc,
            'proposal_summary' => 'Original press email with Dropbox & Bandcamp preserved for admin.',
        ]);

        // Política pública depura ficha individual, catálogo y portada sin tocar BD ni botones estructurados permitidos
        $single = $this->get(route('new-releases.single', $blind->slug));
        $single->assertOk()
            ->assertSee('La banda BLIND WATCHMAKER ha lanzado su nuevo álbum titulado')
            ->assertSee('La banda invita a explorar su propuesta musical')
            ->assertSee('release-single-cover-img', false)
            ->assertDontSee('event-single-poster', false)
            ->assertDontSee('dropbox.com', false)
            ->assertDontSee('blindwatchmaker1.bandcamp.com', false)
            ->assertDontSee('Bandcamp', false)
            ->assertDontSee('Sigue a BLIND WATCHMAKER', false)
            ->assertDontSee('escuchar el álbum completo en YouTube', false)
            // Plataformas estructuradas y reproductor autorizado siguen intactos
            ->assertSee('https://www.facebook.com/profile.php?id=61562406193966', false)
            ->assertSee('https://www.instagram.com/blindwatchmakerband', false)
            ->assertSee('https://open.spotify.com/album/validbw123', false)
            ->assertSee('https://www.youtube.com/watch?v=AtVZjTqJ2Kw', false)
            ->assertSee('<audio src="https://cdn.example.test/authorized-bw.mp3"', false);

        foreach ([route('new-releases.index'), route('home')] as $publicUrl) {
            $res = $this->get($publicUrl);
            $res->assertOk()
                ->assertSee('Behold The Event Horizon')
                ->assertSee('release-card-media-img', false)
                ->assertDontSee('dropbox.com', false)
                ->assertDontSee('blindwatchmaker1.bandcamp.com', false)
                ->assertDontSee('Bandcamp', false);
        }

        // En administración se conserva íntegramente el texto y los enlaces privados originales
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)
            ->get(route('admin.new-releases.edit', $blind))
            ->assertOk()
            ->assertSee('https://www.dropbox.com/scl/fo/n5047pw48ue5ovjphxud3', false)
            ->assertSee('https://blindwatchmaker1.bandcamp.com', false)
            ->assertSee('Original press email with Dropbox &amp; Bandcamp preserved for admin.', false);

        $fresh = $blind->fresh();
        $this->assertSame($rawDesc, $fresh->description);
        $this->assertSame('https://blindwatchmaker1.bandcamp.com', $fresh->official_url);
        $this->assertSame('https://www.dropbox.com/scl/fo/n5047pw48ue5ovjphxud3/kit', $fresh->download_url);
        $this->assertFalse($fresh->isApprovedForBroadcast());
    }

    public function test_mixed_musical_paragraph_preserves_facts_and_strips_private_download_or_bandcamp_in_both_languages(): void
    {
        $mixedEs = "Grabada en cinta analógica en Helsinki, la banda mezcla doom melódico con coros oscuros y escucha en Bandcamp en https://band.bandcamp.com/album/demo.\n\n"
            . 'Además incluye descarga de prensa con MP3s en https://drive.google.com/drive/folders/private123 para reseñas.';

        $mixedEn = "Recorded on analog tape in Helsinki, the band blends melodic doom with dark harmonies, stream via https://band.bandcamp.com/album/demo.\n\n"
            . 'Download the press kit and MP3 folder via WeTransfer at https://we.tl/t-private999.';

        $release = $this->createRelease([
            'slug' => 'mixed-facts-es-en',
            'title' => 'Dark Harmonies',
            'artist_name' => 'Helsinki Doom',
            'released_at' => '2026-11-18',
            'official_url' => 'https://wetransfer.com/downloads/private-kit',
            'description' => $mixedEs,
            'description_en' => $mixedEn,
        ]);

        $this->assertNull($release->official_public_url);

        $publicEs = $release->publicReviewEs();
        $publicEn = $release->publicReviewEn();

        $this->assertStringContainsString('Grabada en cinta analógica en Helsinki, la banda mezcla doom melódico con coros oscuros', $publicEs);
        $this->assertStringContainsString('Recorded on analog tape in Helsinki, the band blends melodic doom with dark harmonies', $publicEn);
        $this->assertStringNotContainsStringIgnoringCase('bandcamp', $publicEs . ' ' . $publicEn);
        $this->assertStringNotContainsStringIgnoringCase('drive.google', $publicEs . ' ' . $publicEn);
        $this->assertStringNotContainsStringIgnoringCase('wetransfer', $publicEs . ' ' . $publicEn);
        $this->assertStringNotContainsString('we.tl', $publicEs . ' ' . $publicEn);

        $this->get(route('new-releases.single', $release->slug))
            ->assertOk()
            ->assertSee('Grabada en cinta analógica en Helsinki')
            ->assertSee('Recorded on analog tape in Helsinki')
            ->assertDontSee('wetransfer.com', false)
            ->assertDontSee('bandcamp', false);
    }

    public function test_inlitnment_regression_preserves_lineup_and_avoids_cover_cropping_across_single_catalog_home_and_hero(): void
    {
        $inlitnmentDesc = "Surgida de las cenizas de Oath Of Cranes, la agrupación suiza Inlitnment presenta su nuevo álbum titulado 'Spiritual Warfare', una propuesta abrumadora de monolithic doom metal cargada de densidad y oscuridad.\n\n"
            . "Alineación de Inlitnment:\n- Franco Sesa: Batería\n- Erol Uenala: Guitarras\n- Oli Keller: Voz y Guitarras\n- Danis Kelesidis: Bajo";

        $inlitnment = $this->createRelease([
            'slug' => 'spiritual-warfare-inlitnment',
            'title' => 'Spiritual Warfare',
            'artist_name' => 'Inlitnment',
            'released_at' => '2026-11-10',
            'cover_image' => 'https://cdn.example.test/inlitnment-full.jpg',
            'youtube_url' => 'https://www.youtube.com/watch?v=_7lZ63Qt5ro',
            'description' => $inlitnmentDesc,
        ]);

        $this->get(route('new-releases.single', $inlitnment->slug))
            ->assertOk()
            ->assertSee('Franco Sesa: Batería')
            ->assertSee('Danis Kelesidis: Bajo')
            ->assertSee('release-single-cover-img', false)
            ->assertDontSee('event-single-poster', false);

        $this->get(route('new-releases.index'))
            ->assertOk()
            ->assertSee('release-card-media-img', false)
            ->assertSee('object-contain object-center', false);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('release-card-media-img', false)
            ->assertSee('object-contain object-center p-1.5', false);
    }

    public function test_vetten_aparat_regression_retires_audio_placeholder_and_uses_single_video_without_duplication(): void
    {
        $es = "Vetten Äpärät, la agrupación de folk metal proveniente de Helsinki, acaba de estrenar el videoclip de su nuevo sencillo titulado \"Äiti\". Esta pieza sirve como primer adelanto de su segundo álbum.\n\nLa banda retoma sus temáticas de fantasía frente al invierno nórdico.";
        $en = "Helsinki folk metal band Vetten Äpärät has released the video for its new single \"Äiti,\" previewing its second studio album.\n\nThe band returns to fantasy themes against the Nordic winter.";

        $vetten = $this->createRelease([
            'slug' => 'aiti-vetten-aparat',
            'title' => 'Äiti',
            'artist_name' => 'Vetten Äpärät',
            'release_type' => 'single',
            'released_at' => '2026-11-25',
            'cover_image' => null,
            'youtube_url' => 'https://youtu.be/1Hb9VYvt8iw',
            'description' => $es,
            'description_en' => $en,
        ]);

        $this->assertFalse($vetten->hasValidCoverImage());
        $this->assertSame('https://i.ytimg.com/vi/1Hb9VYvt8iw/hqdefault.jpg', $vetten->youtubeThumbnailUrl());
        $this->assertSame('https://i.ytimg.com/vi/1Hb9VYvt8iw/hqdefault.jpg', $vetten->publicCardImageUrl());
        $this->assertStringNotContainsString('data:image/svg+xml', $vetten->cover_image_url);

        $singleRes = $this->get(route('new-releases.single', $vetten->slug));
        $singleRes->assertOk()
            ->assertSee('release-review-tab-es', false)
            ->assertSee('release-review-tab-en', false)
            ->assertDontSee('data:image/svg+xml', false)
            ->assertDontSee('AUDIO<', false);

        $html = $singleRes->getContent();
        $this->assertSame(1, substr_count($html, 'youtube.com/embed/1Hb9VYvt8iw'));

        // Catálogo, portada y hero muestran la miniatura del vídeo con encuadre completo sin caja "Sin portada" ni AUDIO
        $this->get(route('new-releases.index'))
            ->assertOk()
            ->assertSee('https://i.ytimg.com/vi/1Hb9VYvt8iw/hqdefault.jpg', false)
            ->assertDontSee('data:image/svg+xml', false)
            ->assertDontSee('Sin portada registrada');

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('https://i.ytimg.com/vi/1Hb9VYvt8iw/hqdefault.jpg', false)
            ->assertDontSee('data:image/svg+xml', false);
    }

    public function test_new_release_holds_pending_with_alert_when_cleaned_review_becomes_empty_and_keeps_source_hash_separate(): void
    {
        ReleaseIntakeSetting::setValue('use_external_ai', '1');
        ReleaseIntakeSetting::setValue('telegram_enabled', '1');
        ReleaseIntakeSetting::setValue('telegram_since', now()->subMinute()->toDateTimeString());
        ExternalProgramSetting::setValue('telegram_chat_id', '999888');

        // Verifica que la limpieza de fuente/hashing sigue separada de la limpieza pública
        $rawSource = "Hello team,\nBand Obsidian delivers a solid hard rock track recorded in Madrid with crisp guitars.\nDownload press kit & MP3s: https://www.dropbox.com/scl/fo/abc/kit";
        $generator = app(ReleaseBilingualReviewGenerator::class);
        $sourceForHash = $generator->sanitizeSourceMaterial($rawSource);
        $publicCleaned = ReleasePublicContentPolicy::sanitizePublicReview($rawSource);
        $this->assertStringContainsString('dropbox.com', $sourceForHash);
        $this->assertStringNotContainsString('dropbox.com', $publicCleaned);
        $this->assertStringContainsString('Band Obsidian delivers a solid hard rock track recorded in Madrid with crisp guitars.', $publicCleaned);

        $sender = ReleaseIntakeSender::query()->create([
            'email' => 'promo@empty-after-clean.test',
            'entity_name' => 'Promo Filter',
            'entity_type' => 'agency',
            'is_active' => true,
        ]);

        // Si la IA devuelve únicamente enlaces/promo que quedan vacíos tras aplicar la política pública -> no publica relleno
        $mockAi = Mockery::mock(AiParserManager::class);
        $mockAi->shouldReceive('hasAnyProvider')->once()->andReturn(true);
        $mockAi->shouldReceive('generateStructured')->once()->andReturn([
            'review_es' => "Descarga MP3s y press kit en https://www.dropbox.com/scl/fo/abc\nBandcamp: https://demo.bandcamp.com",
            'review_en' => "Download press kit & MP3s at https://www.dropbox.com/scl/fo/abc\nBandcamp: https://demo.bandcamp.com",
        ]);
        $this->app->instance(AiParserManager::class, $mockAi);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 105]], 200),
        ]);

        $res = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage([
            'message_id' => '<empty-after-policy@test>',
            'sender_email' => $sender->email,
            'subject' => 'Promo Band - Raw Promo Only - 4th December 2026',
            'body_text' => 'Promo Band presents Raw Promo Only on December 4, 2026 with heavy guitars.',
            'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=empty-after-clean.test; dmarc=pass\r\n",
            'received_at' => now(),
        ], $sender);

        $this->assertSame('registered', $res['outcome']);
        $held = $res['release']->fresh();
        $this->assertFalse($held->is_active);
        $this->assertSame(NewRelease::REVIEW_PENDING, $held->review_status);
        $this->assertSame('needs_review', $held->security_status);
        $this->assertNull($held->description);
        $this->assertNull($held->description_en);
        $this->assertStringContainsString('política de contenido público', (string) $held->incident_reason);
        $this->assertSame(1, DB::table('release_telegram_events')->where('new_release_id', $held->id)->where('event', 'failed')->count());

        // Publicación manual en admin también rechaza reseñas con Bandcamp o Dropbox
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)
            ->post(route('admin.new-releases.store'), [
                'title' => 'Manual Bandcamp Violation',
                'artist_name' => 'Test Artist',
                'released_at' => '2026-12-04',
                'release_type' => 'single',
                'description' => 'Nueva canción disponible en https://artist.bandcamp.com con descarga de Dropbox.',
                'description_en' => 'New track available on Bandcamp with Dropbox download links.',
                'is_active' => '1',
            ])
            ->assertSessionHasErrors(['description', 'description_en']);
    }

    public function test_short_lineup_headers_and_member_lines_are_preserved_regardless_of_length(): void
    {
        $shortLineup = "Formación:\n- Ana: voz\n- Luis: bajo";

        $sanitized = ReleasePublicContentPolicy::sanitizePublicReview($shortLineup);
        $this->assertSame($shortLineup, $sanitized);

        $mixed = "Formación:\n- Ana: voz\n- Luis: bajo\n\nEscucha el disco completo en Bandcamp: https://banda.bandcamp.com";
        $this->assertSame($shortLineup, ReleasePublicContentPolicy::sanitizePublicReview($mixed));

        $release = $this->createRelease([
            'slug' => 'formacion-corta',
            'title' => 'Formación Corta',
            'artist_name' => 'Los Cortos',
            'released_at' => '2026-11-28',
            'description' => $shortLineup,
            'description_en' => "Lineup:\n- Ana: vocals\n- Luis: bass",
        ]);

        $this->assertSame($shortLineup, $release->publicReviewEs());
        $this->assertSame("Lineup:\n- Ana: vocals\n- Luis: bass", $release->publicReviewEn());

        $this->get(route('new-releases.single', $release->slug))
            ->assertOk()
            ->assertSee('Formación:', false)
            ->assertSee('- Ana: voz', false)
            ->assertSee('- Luis: bajo', false);
    }

    public function test_coordinated_bandcamp_promo_clause_is_removed_cleanly_without_leaving_cutoff_tails(): void
    {
        $esAvailable = 'El álbum fue grabado en Madrid y está disponible en Bandcamp. Incluye diez canciones.';
        $this->assertSame(
            'El álbum fue grabado en Madrid. Incluye diez canciones.',
            ReleasePublicContentPolicy::sanitizePublicReview($esAvailable)
        );

        $esBare = 'El álbum fue grabado en Madrid y está en Bandcamp. Incluye diez canciones.';
        $this->assertSame(
            'El álbum fue grabado en Madrid. Incluye diez canciones.',
            ReleasePublicContentPolicy::sanitizePublicReview($esBare)
        );

        $esUrl = 'El álbum fue grabado en Madrid y está en https://banda.bandcamp.com/album/madrid. Incluye diez canciones.';
        $this->assertSame(
            'El álbum fue grabado en Madrid. Incluye diez canciones.',
            ReleasePublicContentPolicy::sanitizePublicReview($esUrl)
        );

        $enAvailable = 'The album was recorded in Madrid and is available on Bandcamp. It includes ten songs.';
        $this->assertSame(
            'The album was recorded in Madrid. It includes ten songs.',
            ReleasePublicContentPolicy::sanitizePublicReview($enAvailable)
        );
    }

    public function test_public_buttons_enforce_actual_platform_and_exclusion_policy_without_altering_raw_data(): void
    {
        $disallowed = $this->createRelease([
            'slug' => 'botones-bloqueados-por-plataforma',
            'title' => 'Disallowed Links',
            'artist_name' => 'Filter Check',
            'released_at' => '2026-11-29',
            'cover_image' => 'https://example.test/covers/filter.jpg',
            'spotify_url' => 'https://artist.bandcamp.com/album/demo',
            'youtube_url' => 'https://www.dropbox.com/scl/fo/abc/kit?dl=0',
            'facebook_url' => 'https://www.wetransfer.com/downloads/fakefb',
            'instagram_url' => 'https://drive.google.com/drive/folders/fakeig',
            'official_url' => 'https://artist.bandcamp.com/track/demo',
            'description' => 'La banda presenta un álbum intenso grabado en directo con producción analógica.',
            'description_en' => 'The band presents an intense album recorded live with analog production.',
        ]);

        $this->assertNull($disallowed->spotify_public_url);
        $this->assertNull($disallowed->youtube_public_url);
        $this->assertNull($disallowed->facebook_public_url);
        $this->assertNull($disallowed->instagram_public_url);
        $this->assertNull($disallowed->official_public_url);
        $this->assertSame('', $disallowed->youtube_embed_url);
        $this->assertNull($disallowed->youtubeThumbnailUrl());

        // También rechaza enlaces cruzados entre plataformas (p. ej. YouTube metido en spotify_url o Spotify en youtube_url)
        $swapped = $this->createRelease([
            'slug' => 'botones-cruzados',
            'title' => 'Swapped Links',
            'artist_name' => 'Swap Check',
            'released_at' => '2026-11-27',
            'spotify_url' => 'https://www.youtube.com/watch?v=AtVZjTqJ2Kw',
            'youtube_url' => 'https://open.spotify.com/album/abc123',
            'description' => 'Trabajo instrumental de rock progresivo con pasajes atmosféricos y arreglos sinfónicos.',
            'description_en' => 'Instrumental progressive rock work with atmospheric passages and symphonic arrangements.',
        ]);

        $this->assertNull($swapped->spotify_public_url);
        $this->assertNull($swapped->youtube_public_url);
        $this->assertSame('', $swapped->youtube_embed_url);

        // Los enlaces legítimos de Spotify y YouTube siguen funcionando
        $legit = $this->createRelease([
            'slug' => 'botones-legitimos',
            'title' => 'Legit Links',
            'artist_name' => 'Valid Band',
            'released_at' => '2026-11-26',
            'spotify_url' => 'https://open.spotify.com/album/valid123',
            'youtube_url' => 'https://youtu.be/1Hb9VYvt8iw',
            'facebook_url' => 'https://www.facebook.com/ValidBandOfficial',
            'instagram_url' => 'https://www.instagram.com/validbandofficial',
            'official_url' => 'https://validband.example.com',
            'description' => 'Disco de hard rock grabado en estudio con guitarras contundentes y base rítmica sólida.',
            'description_en' => 'Studio hard rock album featuring punchy guitars and a tight rhythm section.',
        ]);

        $this->assertSame('https://open.spotify.com/album/valid123', $legit->spotify_public_url);
        $this->assertSame('https://youtu.be/1Hb9VYvt8iw', $legit->youtube_public_url);
        $this->assertSame('https://www.facebook.com/ValidBandOfficial', $legit->facebook_public_url);
        $this->assertSame('https://www.instagram.com/validbandofficial', $legit->instagram_public_url);
        $this->assertSame('https://validband.example.com', $legit->official_public_url);

        $singleResponse = $this->get(route('new-releases.single', $disallowed->slug));
        $singleResponse->assertOk();
        $singleResponse->assertDontSee('https://artist.bandcamp.com/album/demo', false);
        $singleResponse->assertDontSee('https://www.dropbox.com/scl/fo/abc/kit?dl=0', false);
        $singleResponse->assertDontSee('https://www.wetransfer.com/downloads/fakefb', false);
        $singleResponse->assertDontSee('https://drive.google.com/drive/folders/fakeig', false);
        $singleResponse->assertDontSee('https://artist.bandcamp.com/track/demo', false);

        $this->get(route('new-releases.index'))
            ->assertOk()
            ->assertDontSee('https://artist.bandcamp.com/album/demo', false)
            ->assertDontSee('https://www.dropbox.com/scl/fo/abc/kit?dl=0', false)
            ->assertSee('https://open.spotify.com/album/valid123', false)
            ->assertSee('https://youtu.be/1Hb9VYvt8iw', false);

        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('https://artist.bandcamp.com/album/demo', false)
            ->assertDontSee('https://www.dropbox.com/scl/fo/abc/kit?dl=0', false);

        // Los datos originales permanecen íntegros en BD
        $freshDisallowed = $disallowed->fresh();
        $this->assertSame('https://artist.bandcamp.com/album/demo', $freshDisallowed->spotify_url);
        $this->assertSame('https://www.dropbox.com/scl/fo/abc/kit?dl=0', $freshDisallowed->youtube_url);
        $this->assertSame('https://artist.bandcamp.com/track/demo', $freshDisallowed->official_url);
    }
}

