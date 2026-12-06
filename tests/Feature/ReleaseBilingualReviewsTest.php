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
        Mockery::close();
        parent::tearDown();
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
}
