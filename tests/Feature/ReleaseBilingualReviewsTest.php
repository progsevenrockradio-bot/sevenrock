<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ExternalProgramSetting;
use App\Models\NewRelease;
use App\Models\ReleaseIntakeSender;
use App\Models\ReleaseIntakeSetting;
use App\Models\ThemeSetting;
use App\Models\User;
use App\Services\AiParserManager;
use App\Services\ReleaseIntake\ReleaseBilingualReviewGenerator;
use App\Services\ReleaseIntake\ReleaseCatalogAuditor;
use App\Services\ReleaseIntake\ReleaseEmailIntakeService;
use App\Services\ReleaseIntake\ReleaseTelegramDigest;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

final class ReleaseBilingualReviewsTest extends TestCase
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
            'services.external_programs.telegram_bot_token' => 'test-telegram-token',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 6, 20, 0, 0, 'Europe/Madrid'));
        Cache::flush();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ThemeSetting::clearCache();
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
                'title' => 'Pendulum',
                'slug' => $slug,
                'artist_name' => 'Measure for Measure',
                'release_type' => 'single',
                'released_at' => '2026-12-04',
                'published_at' => Carbon::create(2026, 12, 6, 10, 0, 0, 'Europe/Madrid'),
                'cover_image' => 'https://cdn.example.test/' . $slug . '.jpg',
                'spotify_url' => 'https://open.spotify.com/track/' . $slug,
                'youtube_url' => null,
                'audio_path' => null,
                'is_active' => true,
                'show_in_feed' => true,
                'review_status' => NewRelease::REVIEW_PUBLISHED,
                'security_status' => 'passed',
                'origin' => 'email',
            ], $overrides))->fresh();
        });
    }

    public function test_bilingual_selector_renders_accessible_tabs_with_spanish_default_and_no_ai_calls_on_visit(): void
    {
        Http::fake();

        $mockAi = Mockery::mock(AiParserManager::class);
        $mockAi->shouldNotReceive('generateStructured');
        $this->app->instance(AiParserManager::class, $mockAi);

        $release = $this->createRelease([
            'title' => 'Pendulum',
            'slug' => 'pendulum-measure-for-measure',
            'artist_name' => 'Measure for Measure',
            'description' => 'Measure for Measure publicó el lanzamiento «Pendulum» el 4 de diciembre de 2026.',
            'description_en' => 'Measure for Measure released "Pendulum" on December 4, 2026.',
        ]);

        $response = $this->get(route('new-releases.single', $release->slug));

        $response->assertOk()
            ->assertSee('role="tablist"', false)
            ->assertSee('aria-label="Idioma de la reseña"', false)
            ->assertSee('id="release-review-tab-es"', false)
            ->assertSee('id="release-review-tab-en"', false)
            ->assertSee('id="release-review-panel-es"', false)
            ->assertSee('id="release-review-panel-en"', false)
            ->assertSee('lang="es"', false)
            ->assertSee('lang="en"', false)
            ->assertSee('Measure for Measure publicó el lanzamiento')
            ->assertSee('Measure for Measure released &quot;Pendulum&quot; on December 4, 2026.', false);

        Http::assertNothingSent();
    }

    public function test_historical_single_language_release_shows_only_available_language_without_empty_selector_and_is_preserved(): void
    {
        $onlyEs = $this->createRelease([
            'slug' => 'solo-es-historico',
            'title' => 'Tema Histórico ES',
            'artist_name' => 'Vetten Äpärät',
            'description' => 'Reseña histórica original en español que debe conservarse íntegra.',
            'description_en' => null,
        ]);

        $onlyEn = $this->createRelease([
            'slug' => 'solo-en-historico',
            'title' => 'Legacy EN Track',
            'artist_name' => 'ØLYP',
            'description' => null,
            'description_en' => 'Original legacy English review preserved without overwriting.',
        ]);

        $resEs = $this->get(route('new-releases.single', $onlyEs->slug));
        $resEs->assertOk()
            ->assertSee('Reseña histórica original en español que debe conservarse íntegra.')
            ->assertSee('lang="es"', false)
            ->assertDontSee('role="tablist"', false)
            ->assertDontSee('release-review-tab-en', false);

        $resEn = $this->get(route('new-releases.single', $onlyEn->slug));
        $resEn->assertOk()
            ->assertSee('Original legacy English review preserved without overwriting.')
            ->assertSee('lang="en"', false)
            ->assertDontSee('role="tablist"', false)
            ->assertDontSee('release-review-tab-es', false);

        // No sobrescribir si ya existen ambas reseñas al invocar backfill
        $complete = $this->createRelease([
            'slug' => 'ya-completo',
            'title' => 'Ya Completo',
            'description' => 'Texto español ya editado manualmente con mucho cuidado.',
            'description_en' => 'Carefully hand-edited English review already stored.',
        ]);

        $mockAi = Mockery::mock(AiParserManager::class);
        $mockAi->shouldNotReceive('generateStructured');
        $this->app->instance(AiParserManager::class, $mockAi);

        $res = app(ReleaseBilingualReviewGenerator::class)->generateForRelease($complete, 'Otro correo de relleno más largo.');
        $this->assertSame('reused', $res['status']);
        $this->assertFalse($res['used_ai']);
        $this->assertSame('Texto español ya editado manualmente con mucho cuidado.', $complete->fresh()->description);
    }

    public function test_intake_generates_both_versions_allows_publication_preserving_broadcast_restriction_and_real_date_order(): void
    {
        Http::fake();
        ReleaseIntakeSetting::setValue('use_external_ai', '1');

        $sender = ReleaseIntakeSender::query()->create([
            'email' => 'press@measure.test',
            'entity_name' => 'Measure Promo',
            'entity_type' => 'agency',
            'is_active' => true,
        ]);

        $mockAi = Mockery::mock(AiParserManager::class);
        $mockAi->shouldReceive('hasAnyProvider')->once()->andReturn(true);
        $mockAi->shouldReceive('generateStructured')->once()->andReturn([
            'review_es' => 'Measure for Measure publica el sencillo «Pendulum» el 4 de diciembre de 2026 con enlace oficial en Spotify.',
            'review_en' => 'Measure for Measure releases the single "Pendulum" on December 4, 2026, with an official Spotify link.',
        ]);
        $this->app->instance(AiParserManager::class, $mockAi);

        $result = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage([
            'message_id' => '<pendulum-2026-12-04@measure.test>',
            'sender_email' => $sender->email,
            'subject' => 'Measure for Measure - Pendulum - 4th December 2026',
            'body_text' => "Hello team,\nMeasure for Measure presents the new single Pendulum released on December 4, 2026. Listen here: https://open.spotify.com/album/07nKWnPh0f081nMGsjdsXW",
            'body_html' => '<a href="https://open.spotify.com/album/07nKWnPh0f081nMGsjdsXW">Spotify</a>',
            'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=measure.test; dmarc=pass\r\n",
            'received_at' => Carbon::create(2026, 12, 6, 9, 0, 0, 'Europe/Madrid'),
        ], $sender);

        $this->assertSame('registered', $result['outcome']);
        $pendulum = $result['release']->fresh();
        $this->assertSame('2026-12-04', $pendulum->released_at?->toDateString());
        $this->assertStringContainsString('Measure for Measure publica el sencillo', (string) $pendulum->description);
        $this->assertStringContainsString('Measure for Measure releases the single', (string) $pendulum->description_en);
        $this->assertNotNull($pendulum->review_content_hash);
        $this->assertNull($pendulum->audio_path);
        $this->assertFalse($pendulum->isApprovedForBroadcast());

        // Lanzamiento de octubre ya publicado hoy con ID posterior -> diciembre debe ir primero
        $oct = $this->createRelease([
            'title' => 'October Track',
            'slug' => 'october-track',
            'artist_name' => 'Older Band',
            'released_at' => '2026-10-19',
            'published_at' => Carbon::create(2026, 12, 6, 19, 30, 0, 'Europe/Madrid'),
            'description' => 'Lanzamiento de octubre en español conservado en catálogo.',
            'description_en' => 'October release in English preserved in catalog.',
        ]);

        // Aprobación editorial normal desde administración
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)
            ->post(route('admin.new-releases.approve', $pendulum))
            ->assertRedirect(route('admin.new-releases.index', ['tab' => 'published']));

        $pendulum->refresh();
        $this->assertTrue($pendulum->is_active);
        $this->assertSame(NewRelease::REVIEW_PUBLISHED, $pendulum->review_status);
        $this->assertFalse($pendulum->isApprovedForBroadcast());
        $this->assertFalse($pendulum->canDispatchBroadcast());

        // Orden real en portada, hero y /lanzamientos
        $this->get(route('home'))
            ->assertOk()
            ->assertSeeInOrder(['Pendulum', 'October Track']);

        $this->followingRedirects()
            ->get('/lanzamientos')
            ->assertOk()
            ->assertSeeInOrder(['Pendulum', 'October Track'])
            ->assertSee('https://open.spotify.com/album/07nKWnPh0f081nMGsjdsXW', false)
            ->assertDontSee('<audio ', false);

        // Reprocesamiento con el mismo correo o llegada por otro buzón: sin duplicados ni segunda llamada IA
        $dupSameId = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage([
            'message_id' => '<pendulum-2026-12-04@measure.test>',
            'sender_email' => $sender->email,
            'subject' => 'Measure for Measure - Pendulum - 4th December 2026',
            'body_text' => 'Measure for Measure presents the new single Pendulum released on December 4, 2026.',
            'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=measure.test; dmarc=pass\r\n",
            'received_at' => Carbon::create(2026, 12, 6, 9, 5, 0, 'Europe/Madrid'),
        ], $sender);
        $this->assertSame('duplicate', $dupSameId['outcome']);

        $dupOtherMailbox = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage([
            'message_id' => '<pendulum-mirror-second-mailbox@measure.test>',
            'sender_email' => $sender->email,
            'subject' => 'Measure for Measure - Pendulum - 4th December 2026',
            'body_text' => 'Measure for Measure presents the new single Pendulum released on December 4, 2026.',
            'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=measure.test; dmarc=pass\r\n",
            'received_at' => Carbon::create(2026, 12, 6, 9, 10, 0, 'Europe/Madrid'),
            'mailbox' => 'press.sevenrockradio@gmail.com',
        ], $sender);
        $this->assertSame('duplicate', $dupOtherMailbox['outcome']);
        $this->assertSame(1, NewRelease::query()->where('title', 'Pendulum')->count());
        $this->assertSame([$pendulum->id, $oct->id], NewRelease::query()->latestAvailableReleases()->pluck('id')->all());
    }

    public function test_missing_or_failed_bilingual_generation_holds_release_preserves_data_and_sends_single_telegram_alert(): void
    {
        ReleaseIntakeSetting::setValue('use_external_ai', '1');
        ReleaseIntakeSetting::setValue('telegram_enabled', '1');
        ReleaseIntakeSetting::setValue('telegram_since', now()->subMinute()->toDateTimeString());
        ExternalProgramSetting::setValue('telegram_chat_id', '999888');

        $sender = ReleaseIntakeSender::query()->create([
            'email' => 'agency@incomplete.test',
            'entity_name' => 'Incomplete Agency',
            'entity_type' => 'agency',
            'is_active' => true,
        ]);

        // Simula respuesta incompleta (falta versión en inglés)
        $mockAi = Mockery::mock(AiParserManager::class);
        $mockAi->shouldReceive('hasAnyProvider')->once()->andReturn(true);
        $mockAi->shouldReceive('generateStructured')->once()->andReturn([
            'review_es' => 'La banda presenta su nuevo tema de rock con producción directa y guitarras afiladas.',
            'review_en' => '',
        ]);
        $this->app->instance(AiParserManager::class, $mockAi);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]], 200),
        ]);

        $res = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage([
            'message_id' => '<missing-en-001@incomplete.test>',
            'sender_email' => $sender->email,
            'subject' => 'Iron Band - Sparks - 3rd December 2026',
            'body_text' => 'Iron Band returns with the single Sparks on December 3, 2026.',
            'body_html' => '<a href="https://open.spotify.com/track/sparks">Spotify</a>',
            'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=incomplete.test; dmarc=pass\r\n",
            'received_at' => now(),
        ], $sender);

        $this->assertSame('registered', $res['outcome']);
        $held = $res['release']->fresh();

        // Conserva correo, enlaces y motivo concreto sin publicar
        $this->assertFalse($held->is_active);
        $this->assertSame(NewRelease::REVIEW_PENDING, $held->review_status);
        $this->assertSame('needs_review', $held->security_status);
        $this->assertSame('https://open.spotify.com/track/sparks', $held->spotify_url);
        $this->assertStringContainsString('Iron Band returns with the single Sparks', (string) $held->proposal_summary);
        $this->assertStringContainsString('inglés', (string) $held->incident_reason);

        // Un solo evento failed capturado; repetir el incidente o enviar dos veces no duplica avisos
        $digest = app(ReleaseTelegramDigest::class);
        $digest->captureReviewIncident($held, (string) $held->incident_reason);

        $this->assertSame(1, DB::table('release_telegram_events')->where('new_release_id', $held->id)->where('event', 'failed')->count());

        $sentSummary = $digest->send();
        $this->assertSame(1, $sentSummary['sent']);
        $this->assertSame(0, $digest->send()['sent']);

        Http::assertSent(static function ($request) use ($held): bool {
            $body = (string) ($request['text'] ?? '');

            return str_contains($request->url(), 'sendMessage')
                && str_contains($body, '/admin/new-releases/' . $held->id . '/edit')
                && str_contains($body, 'Sparks');
        });
        Http::assertSentCount(1);
    }

    public function test_admin_permissions_separate_editing_and_publish_gate_for_bilingual_reviews(): void
    {
        Http::fake();
        $nonAdmin = User::factory()->create(['is_admin' => false]);
        $admin = User::factory()->create(['is_admin' => true]);

        $pending = $this->createRelease([
            'slug' => 'pendiente-bilingue',
            'title' => 'New Song',
            'artist_name' => 'Rock Duo',
            'description' => 'Solo versión en español con longitud suficiente para editar.',
            'description_en' => null,
            'is_active' => false,
            'review_status' => NewRelease::REVIEW_PENDING,
            'security_status' => 'needs_review',
        ]);

        // Usuario no admin rechazado
        $this->actingAs($nonAdmin)->get(route('admin.new-releases.edit', $pending))->assertForbidden();
        $this->actingAs($nonAdmin)->post(route('admin.new-releases.approve', $pending))->assertForbidden();
        $this->actingAs($nonAdmin)->put(route('admin.new-releases.update', $pending), [
            'title' => 'New Song',
            'artist_name' => 'Rock Duo',
        ])->assertForbidden();

        // Admin no puede aprobar mientras falte la reseña en inglés
        $this->actingAs($admin)
            ->post(route('admin.new-releases.approve', $pending))
            ->assertSessionHasErrors('description_en');
        $this->assertFalse($pending->fresh()->is_active);

        // Admin edita y guarda por separado Español e English desde administración
        $this->actingAs($admin)
            ->put(route('admin.new-releases.update', $pending), [
                'title' => 'New Song',
                'artist_name' => 'Rock Duo',
                'released_at' => '2026-12-04',
                'description' => 'Rock Duo lanza New Song el 4 de diciembre de 2026 en edición verificada.',
                'description_en' => 'Rock Duo releases New Song on December 4, 2026 in a verified edition.',
                'spotify_url' => 'https://open.spotify.com/track/new-song',
                'is_active' => '0',
            ])
            ->assertRedirect(route('admin.new-releases.index', ['tab' => 'pending_review']));

        $pending->refresh();
        $this->assertSame('Rock Duo lanza New Song el 4 de diciembre de 2026 en edición verificada.', $pending->description);
        $this->assertSame('Rock Duo releases New Song on December 4, 2026 in a verified edition.', $pending->description_en);

        // Con ambas reseñas válidas guardadas, la aprobación editorial publica sin conceder permiso de emisión
        $this->actingAs($admin)
            ->post(route('admin.new-releases.approve', $pending))
            ->assertRedirect(route('admin.new-releases.index', ['tab' => 'published']));

        $pending->refresh();
        $this->assertTrue($pending->is_active);
        $this->assertSame(NewRelease::REVIEW_PUBLISHED, $pending->review_status);
        $this->assertFalse($pending->isApprovedForBroadcast());
        $this->assertFalse($pending->canDispatchBroadcast());
    }

    public function test_sanitize_source_material_strips_only_greetings_and_preserves_content_in_paragraphs_and_single_line(): void
    {
        Http::fake();
        $generator = app(ReleaseBilingualReviewGenerator::class);

        $singleLinePendulum = 'Hello, Measure for Measure presents the new single Pendulum released on December 4, 2026 with crisp guitars.';
        $this->assertSame(
            'Measure for Measure presents the new single Pendulum released on December 4, 2026 with crisp guitars.',
            $generator->sanitizeSourceMaterial($singleLinePendulum)
        );

        $singleLineWithPleasantryAndFooter = "Hello team! Hope you're well. Measure for Measure drops Pendulum on December 4, 2026. Click here to unsubscribe from future updates.";
        $this->assertSame(
            'Measure for Measure drops Pendulum on December 4, 2026.',
            $generator->sanitizeSourceMaterial($singleLineWithPleasantryAndFooter)
        );

        $multiParagraph = "Hello Seven Rock Radio,\n\nFOR IMMEDIATE RELEASE — Measure for Measure unveils Pendulum on December 4, 2026 with driving basslines.\n\nClick here to unsubscribe";
        $this->assertSame(
            'Measure for Measure unveils Pendulum on December 4, 2026 with driving basslines.',
            $generator->sanitizeSourceMaterial($multiParagraph)
        );

        $spanishLine = 'Hola equipo: Measure for Measure estrena Pendulum el 4 de diciembre de 2026.';
        $this->assertSame(
            'Measure for Measure estrena Pendulum el 4 de diciembre de 2026.',
            $generator->sanitizeSourceMaterial($spanishLine)
        );

        $this->assertSame('', $generator->sanitizeSourceMaterial("Hello team,\n   \n---"));
        $this->assertSame(
            'Hi-res artwork and lossless masters accompany Pendulum.',
            $generator->sanitizeSourceMaterial('Hi-res artwork and lossless masters accompany Pendulum.')
        );

        $mockAi = Mockery::mock(AiParserManager::class);
        $mockAi->shouldReceive('hasAnyProvider')->once()->andReturn(true);
        $mockAi->shouldReceive('generateStructured')
            ->once()
            ->withArgs(static function (string $prompt): bool {
                return str_contains($prompt, 'Measure for Measure presents the new single Pendulum released on December 4, 2026 with crisp guitars.');
            })
            ->andReturn([
                'review_es' => 'Measure for Measure presenta el sencillo «Pendulum» el 4 de diciembre de 2026 con guitarras afiladas.',
                'review_en' => 'Measure for Measure presents the single "Pendulum" on December 4, 2026 with crisp guitars.',
            ]);
        $this->app->instance(AiParserManager::class, $mockAi);

        $release = new NewRelease([
            'title' => 'Pendulum',
            'artist_name' => 'Measure for Measure',
            'release_type' => 'single',
            'released_at' => '2026-12-04',
        ]);

        $generated = app(ReleaseBilingualReviewGenerator::class)->generateForRelease($release, $singleLinePendulum);
        $this->assertSame('ok', $generated['status']);
        $this->assertTrue($generated['used_ai']);
    }

    public function test_reusable_review_lookup_requires_artist_title_and_compatible_facts_never_reusing_across_releases_or_rectifications(): void
    {
        Http::fake();
        $baseGenerator = app(ReleaseBilingualReviewGenerator::class);

        $originalText = 'Band One launches First Single on December 1, 2026 with four studio tracks.';
        $sanitizedOriginal = $baseGenerator->sanitizeSourceMaterial($originalText);
        $originalHash = $baseGenerator->buildContentHash('Band One', 'First Single', '2026-12-01', $sanitizedOriginal, 'single');

        $existingFirst = $this->createRelease([
            'slug' => 'band-one-first-single',
            'artist_name' => 'Band One',
            'title' => 'First Single',
            'release_type' => 'single',
            'released_at' => '2026-12-01',
            'source_message_id' => '<multi-release-mail@promo.test>',
            'description' => 'Band One lanza First Single el 1 de diciembre de 2026 con cuatro cortes de estudio.',
            'description_en' => 'Band One releases First Single on December 1, 2026 with four studio tracks.',
            'review_content_hash' => $originalHash,
        ]);

        // 1. Mismo Message-ID pero artista y lanzamiento distinto => NO reutilizar
        $secondFromSameMail = new NewRelease([
            'artist_name' => 'Band Two',
            'title' => 'Second Track',
            'release_type' => 'single',
            'released_at' => '2026-12-04',
            'source_message_id' => '<multi-release-mail@promo.test>',
        ]);

        // 2. Rectificación con nueva fecha sobre el mismo lanzamiento => NO reutilizar reseña desactualizada
        $existingFirst->released_at = Carbon::parse('2026-12-10');

        // 3. Rectificación con nuevo texto aunque coincida la fecha => NO reutilizar reseña desactualizada
        $rectifiedSameDateText = 'Band One launches First Single on December 1, 2026 as a five-track expanded edition.';

        $mockAi = Mockery::mock(AiParserManager::class);
        $mockAi->shouldReceive('hasAnyProvider')->times(3)->andReturn(true);
        $mockAi->shouldReceive('generateStructured')
            ->times(3)
            ->andReturn(
                [
                    'review_es' => 'Band Two publica Second Track el 4 de diciembre de 2026 como nuevo sencillo.',
                    'review_en' => 'Band Two publishes Second Track on December 4, 2026 as a new single.',
                ],
                [
                    'review_es' => 'Band One lanza First Single el 10 de diciembre de 2026 tras el ajuste oficial de fecha.',
                    'review_en' => 'Band One launches First Single on December 10, 2026 following the official date update.',
                ],
                [
                    'review_es' => 'Band One lanza First Single el 1 de diciembre de 2026 en edición ampliada de cinco pistas.',
                    'review_en' => 'Band One launches First Single on December 1, 2026 as an expanded five-track edition.',
                ]
            );
        $this->app->instance(AiParserManager::class, $mockAi);

        $generator = app(ReleaseBilingualReviewGenerator::class);

        $resSecond = $generator->generateForRelease(
            $secondFromSameMail,
            'Band Two unveils Second Track on December 4, 2026 as a new single.'
        );
        $this->assertSame('ok', $resSecond['status']);
        $this->assertTrue($resSecond['used_ai']);
        $this->assertStringContainsString('Band Two', (string) $resSecond['review_es']);

        $resRectifiedDate = $generator->generateForRelease(
            $existingFirst,
            $originalText,
            ['released_at' => '2026-12-10']
        );
        $this->assertSame('ok', $resRectifiedDate['status']);
        $this->assertTrue($resRectifiedDate['used_ai']);
        $this->assertStringContainsString('10 de diciembre de 2026', (string) $resRectifiedDate['review_es']);

        $resRectifiedText = $generator->generateForRelease(
            $this->createRelease([
                'slug' => 'band-one-first-single-mirror',
                'artist_name' => 'Band One',
                'title' => 'First Single',
                'release_type' => 'single',
                'released_at' => '2026-12-01',
                'description' => null,
                'description_en' => null,
            ]),
            $rectifiedSameDateText
        );
        $this->assertSame('ok', $resRectifiedText['status']);
        $this->assertTrue($resRectifiedText['used_ai']);

        // 4. Duplicado exacto en otro buzón (distinto Message-ID pero mismos artista, título, fecha, tipo y hash) => SÍ reutiliza sin llamar a IA
        $exactDuplicate = new NewRelease([
            'artist_name' => 'Band One',
            'title' => 'First Single',
            'release_type' => 'single',
            'released_at' => '2026-12-01',
            'source_message_id' => '<mirror-mailbox@promo.test>',
        ]);
        $resReuse = $generator->generateForRelease($exactDuplicate, $originalText);
        $this->assertSame('reused', $resReuse['status']);
        $this->assertFalse($resReuse['used_ai']);
        $this->assertSame('Band One lanza First Single el 1 de diciembre de 2026 con cuatro cortes de estudio.', $resReuse['review_es']);
    }

    public function test_backfill_translates_preserved_spanish_review_faithfully_and_validates_final_pair_before_saving(): void
    {
        Http::fake();

        $preservedEs = 'Reseña editorial original en español grabada en directo en Madrid el 4 de diciembre de 2026.';
        $esOnly = $this->createRelease([
            'slug' => 'es-conservado',
            'title' => 'Tema Conservado',
            'artist_name' => 'Banda Norte',
            'released_at' => '2026-12-04',
            'description' => $preservedEs,
            'description_en' => null,
            'proposal_summary' => 'TEXTO_AJENO_CONFLICTIVO_QUE_NO_DEBE_USARSE grabado en Tokio en 2024.',
        ]);

        $invalidTarget = $this->createRelease([
            'slug' => 'pareja-invalida',
            'title' => 'Pareja Invalida',
            'artist_name' => 'Banda Sur',
            'released_at' => '2026-12-04',
            'description' => 'Reseña española original confirmada para lanzamiento del 4 de diciembre de 2026.',
            'description_en' => null,
        ]);

        $preservedEn = 'Original English editorial review highlighting four post-punk tracks recorded on December 4, 2026.';
        $enOnly = $this->createRelease([
            'slug' => 'en-conservado',
            'title' => 'English Legacy',
            'artist_name' => 'North Band',
            'released_at' => '2026-12-04',
            'description' => null,
            'description_en' => $preservedEn,
            'proposal_summary' => 'MATERIAL_EXTERNO_NO_USADO recorded in 2023.',
        ]);

        $mockAi = Mockery::mock(AiParserManager::class);
        $mockAi->shouldReceive('hasAnyProvider')->times(3)->andReturn(true);
        $mockAi->shouldReceive('generateStructured')
            ->once()
            ->withArgs(static function (string $prompt, array $schema) use ($preservedEs): bool {
                $props = array_keys((array) ($schema['properties'] ?? []));

                return $props === ['review_en']
                    && str_contains($prompt, $preservedEs)
                    && ! str_contains($prompt, 'TEXTO_AJENO_CONFLICTIVO_QUE_NO_DEBE_USARSE');
            })
            ->andReturn([
                'review_en' => 'Original Spanish editorial review recorded live in Madrid on December 4, 2026.',
            ]);
        $mockAi->shouldReceive('generateStructured')
            ->once()
            ->withArgs(static function (string $prompt, array $schema): bool {
                return array_keys((array) ($schema['properties'] ?? [])) === ['review_en']
                    && str_contains($prompt, '4 de diciembre de 2026');
            })
            ->andReturn([
                // Año incoherente 2021 que debe rechazar la validación final conjunta
                'review_en' => 'Original Spanish review falsely dated back in 2021 before release.',
            ]);
        $mockAi->shouldReceive('generateStructured')
            ->once()
            ->withArgs(static function (string $prompt, array $schema) use ($preservedEn): bool {
                $props = array_keys((array) ($schema['properties'] ?? []));

                return $props === ['review_es']
                    && str_contains($prompt, $preservedEn)
                    && ! str_contains($prompt, 'MATERIAL_EXTERNO_NO_USADO');
            })
            ->andReturn([
                'review_es' => 'Reseña editorial original en inglés que destaca cuatro temas post-punk grabados el 4 de diciembre de 2026.',
            ]);
        $this->app->instance(AiParserManager::class, $mockAi);

        $this->artisan('releases:backfill-bilingual-reviews', ['--slug' => 'es-conservado', '--apply' => true])
            ->assertExitCode(0);
        $esOnly->refresh();
        $this->assertSame($preservedEs, $esOnly->description);
        $this->assertSame('Original Spanish editorial review recorded live in Madrid on December 4, 2026.', $esOnly->description_en);

        $this->artisan('releases:backfill-bilingual-reviews', ['--slug' => 'pareja-invalida', '--apply' => true])
            ->assertExitCode(0);
        $invalidTarget->refresh();
        $this->assertNull($invalidTarget->description_en);

        $this->artisan('releases:backfill-bilingual-reviews', ['--slug' => 'en-conservado', '--apply' => true])
            ->assertExitCode(0);
        $enOnly->refresh();
        $this->assertSame($preservedEn, $enOnly->description_en);
        $this->assertSame('Reseña editorial original en inglés que destaca cuatro temas post-punk grabados el 4 de diciembre de 2026.', $enOnly->description);
    }

    public function test_detect_release_type_classifies_single_from_upcoming_debut_album_as_single(): void
    {
        Http::fake();

        $sender = ReleaseIntakeSender::query()->create([
            'email' => 'promo@colchester.test',
            'entity_name' => 'Colchester Promo',
            'entity_type' => 'agency',
            'is_active' => true,
        ]);

        $result = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage([
            'message_id' => '<pendulum-type-check@colchester.test>',
            'sender_email' => $sender->email,
            'subject' => 'Measure for Measure-Pendulum-4th December 2026',
            'body_text' => 'Hello there, Second single from Colchester UK based band, Measure For Measure after the positive feedback of their debut single "Murder In The Streets". The band are back with new single "Pendulum", which will also feature on the bands debut album, due for release in the first part of 2027.',
            'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=colchester.test; dmarc=pass\r\n",
            'received_at' => Carbon::create(2026, 12, 4, 10, 0, 0, 'Europe/Madrid'),
        ], $sender);

        $this->assertSame('registered', $result['outcome']);
        $this->assertSame('single', $result['release']->release_type);
        $this->assertSame('2026-12-04', $result['release']->released_at?->toDateString());
    }

    public function test_pendulum_269_correction_data_file_is_valid_and_restricted_to_allowed_fields(): void
    {
        $path = base_path('database/data/pendulum-269-bilingual-review-correction.json');
        $this->assertFileExists($path);

        $data = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($data);
        $this->assertSame(269, $data['target']['id'] ?? null);
        $this->assertSame('pendulum-measure-for-measure', $data['target']['slug'] ?? null);

        $updates = $data['updates'] ?? [];
        $this->assertIsArray($updates);
        $this->assertSame(
            ['description', 'description_en', 'release_type', 'spotify_url', 'review_content_hash'],
            array_keys($updates)
        );
        $this->assertSame('single', $updates['release_type']);
        $this->assertNull($updates['spotify_url']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $updates['review_content_hash']);
        $this->assertSame('7e5ed6935b6eb6fe790646b4514f55ae3743c75af3f21a1ebe678d0306589264', $updates['review_content_hash']);

        $es = (string) $updates['description'];
        $en = (string) $updates['description_en'];
        $this->assertStringNotContainsString('owner o', $es . $en);
        $this->assertStringNotContainsString('07nKWnPh0f081nMGsjdsXW', $es . $en);

        $release = new NewRelease([
            'id' => 269,
            'slug' => 'pendulum-measure-for-measure',
            'title' => 'Pendulum',
            'artist_name' => 'Measure for Measure',
            'release_type' => $updates['release_type'],
            'released_at' => '2026-12-04',
            'description' => $es,
            'description_en' => $en,
        ]);

        $validation = app(ReleaseBilingualReviewGenerator::class)->validateBilingualReviews(
            $release,
            $es,
            $en,
            'Second single Colchester Measure for Measure Murder in the Streets debut album 2027 Poe Shakespeare Heidi Crowell Wayne Thompson'
        );

        $this->assertTrue($validation['valid'], implode('; ', $validation['issues']));
        $this->assertSame([], $validation['issues']);
    }

    public function test_catalog_auditor_detects_contradictions_links_mojibake_duplicates_and_embargo_without_modifying_records(): void
    {
        Http::fake([
            'open.spotify.com/oembed*' => Http::response(['title' => 'Different Song Alt'], 200),
            'www.youtube.com/oembed*' => Http::response(['title' => 'Real Track Live', 'author_name' => 'Vetten Äpärät'], 200),
        ]);

        // 1. Ficha bilingüe completa correcta con diacríticos legítimos
        $ok = $this->createRelease([
            'slug' => 'ok-bilingue',
            'title' => 'Äiti',
            'artist_name' => 'Vetten Äpärät',
            'release_type' => 'single',
            'released_at' => '2026-11-20',
            'spotify_url' => null,
            'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'description' => 'Vetten Äpärät lanzó el sencillo Äiti el 20 de noviembre de 2026 con gran potencia sonora.',
            'description_en' => 'Vetten Äpärät released the single Äiti on November 20, 2026 with crisp rock energy.',
            'proposal_summary' => 'Vetten Äpärät new single Äiti released on November 20, 2026.',
        ]);

        // 2. Solo español válido => elegible automáticamente para traducir a inglés
        $needsEn = $this->createRelease([
            'slug' => 'fuga-nocturna-odissea',
            'title' => 'Fuga Nocturna',
            'artist_name' => 'Odissea Rock',
            'release_type' => 'single',
            'released_at' => '2026-10-15',
            'spotify_url' => 'https://open.spotify.com/album/wrong123',
            'description' => 'Odissea Rock presentó su tema Fuga Nocturna el 15 de octubre de 2026 con guitarras melódicas.',
            'description_en' => null,
        ]);

        // Duplicado intencional de artista+título (debe detectarse sin eliminarse)
        $dup = $this->createRelease([
            'slug' => 'fuga-nocturna-odissea-1',
            'title' => 'Fuga Nocturna',
            'artist_name' => 'Odissea Rock',
            'release_type' => 'single',
            'released_at' => '2026-10-15',
            'spotify_url' => null,
            'description' => 'Odissea Rock presentó su tema Fuga Nocturna el 15 de octubre de 2026 con guitarras melódicas.',
            'description_en' => 'Odissea Rock released Fuga Nocturna on October 15, 2026 with melodic guitars.',
        ]);

        // 3. Sin reseñas pero con material válido limpio => elegible para redactar ambas
        $needsBoth = $this->createRelease([
            'slug' => 'clean-missing-both',
            'title' => 'Towards The Sun',
            'artist_name' => 'Ronaldo Aguiar',
            'release_type' => 'single',
            'released_at' => '2026-11-27',
            'spotify_url' => null,
            'description' => null,
            'description_en' => null,
            'source_subject' => 'Ronaldo Aguiar - Towards The Sun - 27th November 2026',
            'proposal_summary' => 'Ronaldo Aguiar presents his new single Towards The Sun on November 27, 2026 combining hard rock riffs.',
        ]);

        // 4. Caso tipo Amarax #265: ficha dice "Heavy Metal Heroes", pero el correo dice "Heavy Metal Kids"
        $amarax = $this->createRelease([
            'slug' => 'heavy-metal-heroes-amarax-test',
            'title' => 'Heavy Metal Heroes',
            'artist_name' => 'Amarax',
            'release_type' => 'album',
            'released_at' => '2026-11-27',
            'spotify_url' => null,
            'description' => null,
            'description_en' => null,
            'source_subject' => 'Amarax - Heavy Metal Heroes - 27th November 2026',
            'proposal_summary' => 'Second single from Amarax titled Heavy Metal Kids, ahead of the new album in 2027.',
        ]);

        // 5. Mojibake + embargo activo visible
        $mojibakeEmbargo = $this->createRelease([
            'slug' => 'mojibake-embargo',
            'title' => 'MÃºsica Oscura',
            'artist_name' => 'Band Test',
            'release_type' => 'single',
            'released_at' => '2026-11-01',
            'spotify_url' => null,
            'cover_image' => '',
            'is_active' => true,
            'is_embargo_active' => true,
            'embargo_until' => Carbon::create(2026, 12, 20, 0, 0, 0, 'Europe/Madrid'),
            'description' => 'Reseña válida larga sobre Band Test lanzada el 1 de noviembre de 2026.',
            'description_en' => null,
        ]);

        $report = app(ReleaseCatalogAuditor::class)->auditCollection(
            NewRelease::query()->orderBy('id')->get(),
            true
        );

        $this->assertSame(6, $report['summary']['total']);
        $this->assertSame(1, $report['summary']['duplicate_groups']);

        $bySlug = collect($report['items'])->keyBy('slug');

        $this->assertSame('ok', $bySlug['ok-bilingue']['category']);
        $this->assertSame([], $bySlug['ok-bilingue']['incidents']);

        $this->assertSame('needs_translation_en', $bySlug['fuga-nocturna-odissea']['category']);
        $this->assertTrue($bySlug['fuga-nocturna-odissea']['auto_eligible']);
        $this->assertStringContainsString('spotify_link_mismatch', implode('|', $bySlug['fuga-nocturna-odissea']['incidents']));
        $this->assertStringContainsString('potential_duplicate', implode('|', $bySlug['fuga-nocturna-odissea']['incidents']));

        $this->assertSame('needs_both_reviews', $bySlug['clean-missing-both']['category']);
        $this->assertTrue($bySlug['clean-missing-both']['auto_eligible']);

        $this->assertSame('manual_review', $bySlug['heavy-metal-heroes-amarax-test']['category']);
        $this->assertFalse($bySlug['heavy-metal-heroes-amarax-test']['auto_eligible']);
        $this->assertStringContainsString('title_contradiction', implode('|', $bySlug['heavy-metal-heroes-amarax-test']['blocking_issues']));
        $this->assertStringContainsString('release_type_contradiction', implode('|', $bySlug['heavy-metal-heroes-amarax-test']['incidents']));

        $this->assertSame('manual_review', $bySlug['mojibake-embargo']['category']);
        $this->assertFalse($bySlug['mojibake-embargo']['auto_eligible']);
        $this->assertStringContainsString('mojibake', implode('|', $bySlug['mojibake-embargo']['incidents']));
        $this->assertStringContainsString('active_embargo_visible', implode('|', $bySlug['mojibake-embargo']['blocking_issues']));
        $this->assertStringContainsString('missing_cover', implode('|', $bySlug['mojibake-embargo']['incidents']));

        // No debe haberse modificado ni borrado ningún duplicado o título
        $this->assertSame(2, NewRelease::query()->where('artist_name', 'Odissea Rock')->count());
        $this->assertSame('Heavy Metal Heroes', $amarax->fresh()->title);
    }

    public function test_backfill_command_supports_small_batches_resume_ai_budget_logging_export_and_skips_completed_and_contradictions(): void
    {
        Http::fake();
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'srr-batch-' . uniqid();
        mkdir($tmpDir, 0777, true);
        $resumeFile = $tmpDir . DIRECTORY_SEPARATOR . 'resume.json';
        $logFile = $tmpDir . DIRECTORY_SEPARATOR . 'batch.jsonl';
        $exportAuditFile = $tmpDir . DIRECTORY_SEPARATOR . 'audit_export.json';

        try {
            $complete = $this->createRelease([
                'slug' => 'batch-1-complete',
                'title' => 'Complete Track',
                'artist_name' => 'Alpha Band',
                'released_at' => '2026-12-01',
                'description' => 'Alpha Band presentó Complete Track el 1 de diciembre de 2026 con sonido directo.',
                'description_en' => 'Alpha Band released Complete Track on December 1, 2026 with direct rock sound.',
            ]);

            $amaraxContradiction = $this->createRelease([
                'slug' => 'batch-2-amarax-contradiction',
                'title' => 'Heavy Metal Heroes',
                'artist_name' => 'Amarax',
                'release_type' => 'album',
                'released_at' => '2026-11-27',
                'description' => null,
                'description_en' => null,
                'proposal_summary' => 'New single from Amarax titled Heavy Metal Kids coming November 27, 2026.',
            ]);

            $esOne = $this->createRelease([
                'slug' => 'batch-3-es-one',
                'title' => 'Track Three',
                'artist_name' => 'Gamma',
                'released_at' => '2026-11-20',
                'description' => 'Gamma publicó Track Three el 20 de noviembre de 2026 en edición oficial de estudio.',
                'description_en' => null,
            ]);

            $esTwo = $this->createRelease([
                'slug' => 'batch-4-es-two',
                'title' => 'Track Four',
                'artist_name' => 'Delta',
                'released_at' => '2026-11-21',
                'description' => 'Delta estrenó Track Four el 21 de noviembre de 2026 con riffs pesados y gran producción.',
                'description_en' => null,
            ]);

            $missingBoth = $this->createRelease([
                'slug' => 'batch-5-missing-both',
                'title' => 'Towards The Sun',
                'artist_name' => 'Ronaldo Aguiar',
                'released_at' => '2026-11-27',
                'description' => null,
                'description_en' => null,
                'proposal_summary' => 'Ronaldo Aguiar delivers Towards The Sun on November 27, 2026 with soaring guitars.',
            ]);

            // Auditoría con exportación revisable antes de aplicar lotes (0 llamadas a IA)
            $mockAi = Mockery::mock(AiParserManager::class);
            $mockAi->shouldReceive('hasAnyProvider')->times(3)->andReturn(true);
            $mockAi->shouldReceive('generateStructured')
                ->times(3)
                ->andReturn(
                    ['review_en' => 'Gamma published Track Three on November 20, 2026 in an official studio edition.'],
                    ['review_en' => 'Delta premiered Track Four on November 21, 2026 with heavy riffs and tight production.'],
                    [
                        'review_es' => 'Ronaldo Aguiar publica Towards The Sun el 27 de noviembre de 2026 con guitarras vibrantes.',
                        'review_en' => 'Ronaldo Aguiar releases Towards The Sun on November 27, 2026 with soaring guitars.',
                    ]
                );
            $this->app->instance(AiParserManager::class, $mockAi);

            $this->artisan('releases:backfill-bilingual-reviews', [
                '--audit' => true,
                '--export-batch' => $exportAuditFile,
            ])->assertExitCode(0);

            $auditJson = json_decode((string) file_get_contents($exportAuditFile), true);
            $this->assertSame(5, $auditJson['summary']['total']);
            $this->assertCount(3, $auditJson['ready_candidates']);
            $this->assertCount(1, $auditJson['manual_review_incidents']);
            $this->assertSame('batch-2-amarax-contradiction', $auditJson['manual_review_incidents'][0]['slug']);

            // Lote 1: máximo 2 fichas y tope de 2 llamadas IA => procesa solo esOne y esTwo; detiene antes de missingBoth
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply' => true,
                '--limit' => 2,
                '--max-ai-calls' => 2,
                '--resume-file' => $resumeFile,
                '--log-file' => $logFile,
            ])->assertExitCode(0);

            $this->assertNotNull($esOne->fresh()->description_en);
            $this->assertNotNull($esTwo->fresh()->description_en);
            $this->assertSame('Gamma publicó Track Three el 20 de noviembre de 2026 en edición oficial de estudio.', $esOne->fresh()->description);
            $this->assertNull($missingBoth->fresh()->description);
            $this->assertNull($amaraxContradiction->fresh()->description);
            $this->assertSame('batch-3-es-one', $esOne->fresh()->slug);
            $this->assertFalse($esOne->fresh()->isApprovedForBroadcast());

            $resumeState1 = json_decode((string) file_get_contents($resumeFile), true);
            $this->assertSame($esTwo->id, $resumeState1['apply_last_id']);
            $this->assertSame(0, $resumeState1['dry_run_last_id']);
            $this->assertSame($esTwo->id, $resumeState1['cursors']['apply']['last_id']);
            $this->assertSame(2, $resumeState1['cursors']['apply']['ai_calls_used']);
            $this->assertSame('limit', $resumeState1['cursors']['apply']['stopped_by']);

            // Lote 2: reanuda desde resumeFile => procesa únicamente missingBoth (1 llamada IA)
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply' => true,
                '--limit' => 2,
                '--max-ai-calls' => 2,
                '--resume-file' => $resumeFile,
                '--log-file' => $logFile,
            ])->assertExitCode(0);

            $this->assertNotNull($missingBoth->fresh()->description);
            $this->assertNotNull($missingBoth->fresh()->description_en);
            $this->assertNull($amaraxContradiction->fresh()->description);

            // Lote 3 (re-ejecución idempotente): ya completas => 0 llamadas adicionales a IA
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply' => true,
                '--limit' => 5,
                '--max-ai-calls' => 5,
                '--log-file' => $logFile,
            ])->assertExitCode(0);

            $this->assertSame(
                'Alpha Band presentó Complete Track el 1 de diciembre de 2026 con sonido directo.',
                $complete->fresh()->description
            );
            $logLines = array_filter(explode("\n", trim((string) file_get_contents($logFile))));
            $this->assertGreaterThanOrEqual(4, count($logLines));
        } finally {
            @unlink($resumeFile);
            @unlink($logFile);
            @unlink($exportAuditFile);
            @rmdir($tmpDir);
        }
    }

    public function test_enabling_use_external_ai_via_admin_settings_generates_both_reviews_on_intake_and_holds_contradictions(): void
    {
        $nonAdmin = User::factory()->create(['is_admin' => false]);
        $admin = User::factory()->create(['is_admin' => true]);

        ReleaseIntakeSetting::setValue('enabled', '1');
        ReleaseIntakeSetting::setValue('mailbox_email', 'prensa@sevenrockradio.test');
        ReleaseIntakeSetting::setValue('since_date', '2026-12-01');
        ReleaseIntakeSetting::setValue('use_external_ai', '0');
        ReleaseIntakeSetting::setValue('telegram_enabled', '1');
        ReleaseIntakeSetting::setValue('telegram_since', now()->subMinute()->toDateTimeString());
        ExternalProgramSetting::setValue('telegram_chat_id', '999888');

        $this->actingAs($nonAdmin)
            ->post(route('admin.new-releases.intake.settings'), ['use_external_ai' => '1'])
            ->assertForbidden();

        // Admin activa use_external_ai conservando buzón, fecha y Telegram
        $this->actingAs($admin)
            ->post(route('admin.new-releases.intake.settings'), [
                'enabled' => '1',
                'mailbox_email' => 'prensa@sevenrockradio.test',
                'since_date' => '2026-12-01',
                'use_external_ai' => '1',
                'telegram_enabled' => '1',
                'promoter_email_enabled' => '0',
            ])
            ->assertRedirect(route('admin.new-releases.index', ['intake_panel' => 1]));

        $this->assertTrue(ReleaseIntakeSetting::isEnabled());
        $this->assertTrue(ReleaseIntakeSetting::useExternalAi());
        $this->assertSame('prensa@sevenrockradio.test', ReleaseIntakeSetting::getValue('mailbox_email'));

        $sender = ReleaseIntakeSender::query()->create([
            'email' => 'agency@ok.test',
            'entity_name' => 'OK Agency',
            'entity_type' => 'agency',
            'is_active' => true,
        ]);

        // 1 llamada IA para correo limpio; 0 llamadas IA para correo con contradicción tipo Amarax
        $mockAi = Mockery::mock(AiParserManager::class);
        $mockAi->shouldReceive('hasAnyProvider')->once()->andReturn(true);
        $mockAi->shouldReceive('generateStructured')->once()->andReturn([
            'review_es' => 'Shadow Rifle lanza Midnight Signal el 4 de diciembre de 2026 con nuevo sencillo en Spotify.',
            'review_en' => 'Shadow Rifle releases Midnight Signal on December 4, 2026 as a new single on Spotify.',
        ]);
        $this->app->instance(AiParserManager::class, $mockAi);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 91]], 200),
        ]);

        $intake = app(ReleaseEmailIntakeService::class);

        $clean = $intake->ingestAuthorizedMessage([
            'message_id' => '<clean-intake-ai-1@ok.test>',
            'sender_email' => $sender->email,
            'subject' => 'Shadow Rifle - Midnight Signal - 4th December 2026',
            'body_text' => 'New single Midnight Signal from Shadow Rifle released on December 4, 2026.',
            'body_html' => '<a href="https://open.spotify.com/track/midsig">Spotify</a>',
            'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=ok.test; dmarc=pass\r\n",
            'received_at' => now(),
        ], $sender);

        $this->assertSame('registered', $clean['outcome']);
        $cleanRelease = $clean['release']->fresh();
        $this->assertFalse($cleanRelease->is_active);
        $this->assertFalse($cleanRelease->isApprovedForBroadcast());
        $this->assertTrue($cleanRelease->hasCompleteBilingualReviews());

        $this->actingAs($admin)
            ->post(route('admin.new-releases.approve', $cleanRelease))
            ->assertRedirect(route('admin.new-releases.index', ['tab' => 'published']));

        $cleanRelease->refresh();
        $this->assertTrue($cleanRelease->is_active);
        $this->assertFalse($cleanRelease->isApprovedForBroadcast());

        // Correo contradictorio retenido sin llamar a IA y avisando por Telegram
        $contradictory = $intake->ingestAuthorizedMessage([
            'message_id' => '<contradiction-intake-ai-2@ok.test>',
            'sender_email' => $sender->email,
            'subject' => 'Amarax - Heavy Metal Heroes - 4th December 2026',
            'body_text' => 'New single from Amarax called "Heavy Metal Kids" arrives on December 4, 2026.',
            'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=ok.test; dmarc=pass\r\n",
            'received_at' => now(),
        ], $sender);

        $this->assertSame('registered', $contradictory['outcome']);
        $held = $contradictory['release']->fresh();
        $this->assertFalse($held->is_active);
        $this->assertSame(NewRelease::REVIEW_PENDING, $held->review_status);
        $this->assertSame('needs_review', $held->security_status);
        $this->assertNull($held->description);
        $this->assertNull($held->description_en);
        $this->assertStringContainsString('Heavy Metal Kids', (string) $held->incident_reason);

        $this->assertSame(1, DB::table('release_telegram_events')->where('new_release_id', $held->id)->where('event', 'failed')->count());

        $digest = app(ReleaseTelegramDigest::class);
        $this->assertSame(2, $digest->send()['sent']); // 1 publicado (Shadow Rifle) + 1 incidencia (Amarax)
        $this->assertSame(0, $digest->send()['sent']); // Sin avisos duplicados
    }

    public function test_dry_run_cursor_does_not_advance_apply_cursor_and_rejects_legacy_dry_run_file(): void
    {
        Http::fake();
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'srr-cur-' . uniqid();
        mkdir($tmpDir, 0777, true);
        $resumeFile = $tmpDir . DIRECTORY_SEPARATOR . 'resume.json';
        $legacyFile = $tmpDir . DIRECTORY_SEPARATOR . 'legacy_dry.json';

        try {
            $first = $this->createRelease([
                'slug' => 'cursor-uno',
                'title' => 'Cursor One',
                'artist_name' => 'Band One',
                'released_at' => '2026-11-10',
                'description' => 'Band One publicó Cursor One el 10 de noviembre de 2026 en edición oficial.',
                'description_en' => null,
            ]);
            $second = $this->createRelease([
                'slug' => 'cursor-dos',
                'title' => 'Cursor Two',
                'artist_name' => 'Band Two',
                'released_at' => '2026-11-11',
                'description' => 'Band Two lanzó Cursor Two el 11 de noviembre de 2026 con nuevo sonido.',
                'description_en' => null,
            ]);

            $mockAi = Mockery::mock(AiParserManager::class);
            $mockAi->shouldReceive('hasAnyProvider')->times(4)->andReturn(true);
            $mockAi->shouldReceive('generateStructured')
                ->times(4)
                ->andReturn(
                    ['review_en' => 'Band One published Cursor One on November 10, 2026 in an official edition.'],
                    ['review_en' => 'Band Two released Cursor Two on November 11, 2026 with a new sound.'],
                    ['review_en' => 'Band One published Cursor One on November 10, 2026 in an official edition.'],
                    ['review_en' => 'Band Two released Cursor Two on November 11, 2026 with a new sound.']
                );
            $this->app->instance(AiParserManager::class, $mockAi);

            // 1. Vista previa avanza solo el cursor de dry-run, dejando apply_last_id en 0 y BD intacta
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--dry-run' => true,
                '--limit' => 2,
                '--resume-file' => $resumeFile,
            ])->assertExitCode(0);

            $this->assertNull($first->fresh()->description_en);
            $this->assertNull($second->fresh()->description_en);
            $stateAfterDry = json_decode((string) file_get_contents($resumeFile), true);
            $this->assertSame($second->id, $stateAfterDry['dry_run_last_id']);
            $this->assertSame(0, $stateAfterDry['apply_last_id']);

            // 2. --apply usando el mismo --resume-file NO se salta las fichas vistas en dry-run
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply' => true,
                '--limit' => 2,
                '--resume-file' => $resumeFile,
            ])->assertExitCode(0);

            $this->assertNotNull($first->fresh()->description_en);
            $this->assertNotNull($second->fresh()->description_en);
            $stateAfterApply = json_decode((string) file_get_contents($resumeFile), true);
            $this->assertSame($second->id, $stateAfterApply['apply_last_id']);

            // 3. Archivo plano legado de dry-run es rechazado por --apply
            file_put_contents($legacyFile, json_encode(['mode' => 'dry-run', 'last_id' => 999]));
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply' => true,
                '--resume-file' => $legacyFile,
            ])->assertExitCode(1);
        } finally {
            @unlink($resumeFile);
            @unlink($legacyFile);
            @rmdir($tmpDir);
        }
    }

    public function test_resume_cursor_rejects_incompatible_only_mode_or_scope_changes(): void
    {
        Http::fake();
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'srr-scope-' . uniqid();
        mkdir($tmpDir, 0777, true);
        $resumeFile = $tmpDir . DIRECTORY_SEPARATOR . 'resume.json';

        try {
            $trans = $this->createRelease([
                'slug' => 'scope-translate',
                'title' => 'Scope Translate',
                'artist_name' => 'Band Scope',
                'released_at' => '2026-11-12',
                'description' => 'Band Scope lanzó Scope Translate el 12 de noviembre de 2026 como sencillo.',
                'description_en' => null,
            ]);
            $gen = $this->createRelease([
                'slug' => 'scope-generate',
                'title' => 'Scope Generate',
                'artist_name' => 'Band Gen',
                'released_at' => '2026-11-13',
                'description' => null,
                'description_en' => null,
                'proposal_summary' => 'Band Gen unleashes Scope Generate on November 13, 2026 with raw guitars.',
            ]);

            $mockAi = Mockery::mock(AiParserManager::class);
            $mockAi->shouldReceive('hasAnyProvider')->once()->andReturn(true);
            $mockAi->shouldReceive('generateStructured')->once()->andReturn([
                'review_en' => 'Band Scope released Scope Translate on November 12, 2026 as a single.',
            ]);
            $this->app->instance(AiParserManager::class, $mockAi);

            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply' => true,
                '--only-mode' => 'translate',
                '--limit' => 1,
                '--resume-file' => $resumeFile,
            ])->assertExitCode(0);

            $this->assertNotNull($trans->fresh()->description_en);

            // Cambiar de only-mode=translate a generate reutilizando el mismo archivo debe fallar y no omitir gen
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply' => true,
                '--only-mode' => 'generate',
                '--limit' => 1,
                '--resume-file' => $resumeFile,
            ])->assertExitCode(1);

            // Cambiar filtro slug sobre el mismo cursor también debe fallar
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply' => true,
                '--only-mode' => 'translate',
                '--slug' => 'otro-slug',
                '--resume-file' => $resumeFile,
            ])->assertExitCode(1);

            $this->assertNull($gen->fresh()->description);
        } finally {
            @unlink($resumeFile);
            @rmdir($tmpDir);
        }
    }

    public function test_apply_batch_applies_exported_json_with_zero_ai_calls_and_rejects_identity_or_source_mutations(): void
    {
        Http::fake();
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'srr-applyb-' . uniqid();
        mkdir($tmpDir, 0777, true);
        $batchFile = $tmpDir . DIRECTORY_SEPARATOR . 'batch.json';
        $tamperedFile = $tmpDir . DIRECTORY_SEPARATOR . 'tampered.json';
        $logFile = $tmpDir . DIRECTORY_SEPARATOR . 'apply_batch.jsonl';

        try {
            $first = $this->createRelease([
                'slug' => 'apply-batch-uno',
                'title' => 'First Approved',
                'artist_name' => 'Band A',
                'released_at' => '2026-11-15',
                'description' => 'Band A estrenó First Approved el 15 de noviembre de 2026 en plataformas.',
                'description_en' => null,
            ]);
            $second = $this->createRelease([
                'slug' => 'apply-batch-dos',
                'title' => 'Second Mutated',
                'artist_name' => 'Band B',
                'released_at' => '2026-11-16',
                'description' => 'Band B estrenó Second Mutated el 16 de noviembre de 2026 con guitarras claras.',
                'description_en' => null,
            ]);

            $mockAiGen = Mockery::mock(AiParserManager::class);
            $mockAiGen->shouldReceive('hasAnyProvider')->times(2)->andReturn(true);
            $mockAiGen->shouldReceive('generateStructured')->times(2)->andReturnUsing(
                static function (string $prompt): array {
                    if (str_contains($prompt, 'First Approved')) {
                        return ['review_en' => 'Band A premiered First Approved on November 15, 2026 on streaming platforms.'];
                    }

                    return ['review_en' => 'Band B premiered Second Mutated on November 16, 2026 with crisp guitars.'];
                }
            );
            $this->app->instance(AiParserManager::class, $mockAiGen);

            $this->artisan('releases:backfill-bilingual-reviews', [
                '--dry-run' => true,
                '--limit' => 2,
                '--export-batch' => $batchFile,
            ])->assertExitCode(0);

            $exported = json_decode((string) file_get_contents($batchFile), true);
            $this->assertCount(2, $exported['ready_updates']);
            $this->assertArrayHasKey('original_snapshot', $exported['ready_updates'][0]);

            // Modificar texto original de $second tras exportar => debe rechazarse sin sobrescribir
            NewRelease::withoutEvents(static function () use ($second): void {
                $second->forceFill(['description' => 'Band B cambió su reseña original el 16 de noviembre de 2026 tras exportar el lote.'])->save();
            });

            // Reemplazar IA por mock estricto: --apply-batch no puede llamar a la IA
            $mockAiNever = Mockery::mock(AiParserManager::class);
            $mockAiNever->shouldNotReceive('generateStructured');
            $mockAiNever->shouldNotReceive('hasAnyProvider');
            $this->app->instance(AiParserManager::class, $mockAiNever);

            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply-batch' => $batchFile,
                '--log-file' => $logFile,
            ])->assertExitCode(0);

            $this->assertSame(
                'Band A premiered First Approved on November 15, 2026 on streaming platforms.',
                $first->fresh()->description_en
            );
            $this->assertNull($second->fresh()->description_en);

            // Segunda ejecución es idempotente: omite $first como ya completa sin reescribir
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply-batch' => $batchFile,
            ])->assertExitCode(0);

            // Lote con identidad manipulada para $first => rechazado sin guardar
            $tampered = $exported;
            foreach ($tampered['ready_updates'] as &$entry) {
                if (($entry['slug'] ?? '') === 'apply-batch-uno') {
                    $entry['slug'] = 'slug-manipulado';
                }
            }
            unset($entry);
            file_put_contents($tamperedFile, json_encode($tampered));
            $first->refresh();
            NewRelease::withoutEvents(static function () use ($first): void {
                $first->forceFill(['description_en' => null])->save();
            });

            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply-batch' => $tamperedFile,
            ])->assertExitCode(0);

            $this->assertNull($first->fresh()->description_en);
        } finally {
            @unlink($batchFile);
            @unlink($tamperedFile);
            @unlink($logFile);
            @rmdir($tmpDir);
        }
    }

    public function test_global_daily_ai_limit_stops_backfill_and_generator_without_losing_cursor_and_audit_includes_non_public_and_trashed(): void
    {
        Http::fake();
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'srr-limit-audit-' . uniqid();
        mkdir($tmpDir, 0777, true);
        $resumeFile = $tmpDir . DIRECTORY_SEPARATOR . 'resume.json';
        $auditFile = $tmpDir . DIRECTORY_SEPARATOR . 'full_audit.json';

        try {
            ThemeSetting::clearCache();
            ThemeSetting::set('ai_daily_max_calls', 2);
            DB::table('ai_usage_daily')->insert([
                'date' => now()->toDateString(),
                'provider' => 'total',
                'calls' => 2,
                'filtered_emails' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $publicPending = $this->createRelease([
                'slug' => 'public-rate-limited',
                'title' => 'Public Track',
                'artist_name' => 'Public Band',
                'released_at' => '2026-11-18',
                'description' => 'Public Band lanzó Public Track el 18 de noviembre de 2026.',
                'description_en' => null,
            ]);

            // Ficha pendiente no pública, ficha oculta del feed y ficha eliminada (papelera)
            $pendingDraft = $this->createRelease([
                'slug' => 'non-public-pending',
                'title' => 'Draft Track',
                'artist_name' => 'Draft Band',
                'released_at' => '2026-11-19',
                'is_active' => false,
                'review_status' => NewRelease::REVIEW_PENDING,
                'security_status' => 'needs_review',
            ]);
            $hiddenFeed = $this->createRelease([
                'slug' => 'non-public-hidden',
                'title' => 'Hidden Track',
                'artist_name' => 'Hidden Band',
                'released_at' => '2026-11-19',
                'show_in_feed' => false,
            ]);
            $trashed = $this->createRelease([
                'slug' => 'deleted-trash-track',
                'title' => 'Deleted Track',
                'artist_name' => 'Trash Band',
                'released_at' => '2026-11-19',
            ]);
            $trashed->delete();

            // El generador respeta el tope diario global sin llamar a la IA
            $mockAi = Mockery::mock(AiParserManager::class);
            $mockAi->shouldReceive('hasAnyProvider')->andReturn(true);
            $mockAi->shouldNotReceive('generateStructured');
            $this->app->instance(AiParserManager::class, $mockAi);

            $genRes = app(ReleaseBilingualReviewGenerator::class)->translateMissingLanguageForRelease($publicPending, 'en');
            $this->assertSame('rate_limited', $genRes['status']);
            $this->assertFalse($genRes['used_ai']);

            // El backfill se detiene por límite global diario sin avanzar cursor ni tocar BD
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--apply' => true,
                '--limit' => 5,
                '--resume-file' => $resumeFile,
            ])->assertExitCode(0);

            $this->assertNull($publicPending->fresh()->description_en);
            $resumeState = json_decode((string) file_get_contents($resumeFile), true);
            $this->assertSame(0, $resumeState['apply_last_id']);
            $this->assertSame('global_daily_ai_limit', $resumeState['cursors']['apply']['stopped_by']);

            // Auditoría con --include-all incluye públicas, no públicas y eliminadas sin publicarlas ni restaurarlas
            $this->artisan('releases:backfill-bilingual-reviews', [
                '--audit' => true,
                '--include-all' => true,
                '--export-batch' => $auditFile,
            ])->assertExitCode(0);

            $audit = json_decode((string) file_get_contents($auditFile), true);
            $this->assertSame(4, $audit['summary']['total']);
            $this->assertSame(1, $audit['summary']['public_catalog']);
            $this->assertSame(3, $audit['summary']['non_public_or_deleted']);
            $this->assertSame(1, $audit['non_public_breakdown']['pending_review'] ?? 0);
            $this->assertSame(1, $audit['non_public_breakdown']['hidden_from_feed'] ?? 0);
            $this->assertSame(1, $audit['non_public_breakdown']['trashed'] ?? 0);

            $this->assertNull(NewRelease::find($trashed->id));
            $this->assertTrue(NewRelease::withTrashed()->find($trashed->id)->trashed());
            $this->assertFalse($pendingDraft->fresh()->is_active);
            $this->assertFalse($hiddenFeed->fresh()->show_in_feed);
        } finally {
            @unlink($resumeFile);
            @unlink($auditFile);
            @rmdir($tmpDir);
        }
    }
}
