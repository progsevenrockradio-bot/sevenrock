<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessExternalEmailWithAiJob;
use App\Models\EmailSenderSource;
use App\Models\Post;
use App\Models\ThemeSetting;
use App\Services\AiParserManager;
use App\Services\AiUsageTracker;
use App\Services\EditorialAiPipeline;
use App\Services\EditorialTelegramDigestService;
use App\Services\EmailSafetyValidator;
use App\Services\PostImageResolver;
use App\Services\PromotionalAutoPublishPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class PromotionalAutoPublishWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function enableAutoPublishAndTelegram(): ThemeSetting
    {
        Cache::flush();
        $theme = ThemeSetting::current();
        $theme->email_auto_publish = true;
        $theme->save();

        app(EditorialTelegramDigestService::class)->setEnabled(true);

        config([
            'services.external_programs.telegram_bot_token' => 'test-bot-token',
            'services.external_programs.telegram_chat_id'   => '123456789',
        ]);

        return ThemeSetting::current();
    }

    private function createAuthorizedSource(string $email = 'press@rockagency.example', bool $autoPublish = true): EmailSenderSource
    {
        return EmailSenderSource::create([
            'name'                 => 'Rock Agency PR',
            'slug'                 => 'rock-agency-pr-' . uniqid(),
            'organization_type'    => 'agency',
            'authorized_emails'    => [$email],
            'verified_domains'     => ['rockagency.example'],
            'status'               => 'authorized',
            'auto_publish_allowed' => $autoPublish,
        ]);
    }

    public function test_authorized_promotional_email_auto_publishes_and_sends_single_telegram_summary(): void
    {
        Cache::flush();
        $this->enableAutoPublishAndTelegram();
        $this->createAuthorizedSource('press@rockagency.example', true);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $pipelineMock = Mockery::mock(EditorialAiPipeline::class);
        $pipelineMock->shouldReceive('process')->once()->andReturn([
            'status'               => 'draft_ready',
            'content_type'         => 'musical_news',
            'is_rectification'     => false,
            'is_under_embargo'     => false,
            'embargo_until'        => null,
            'publish_permitted_at' => now(),
            'consistency'          => ['is_consistent' => true, 'discrepancies' => []],
            'stage1_facts'         => ['artist_name' => 'Iron Echo'],
            'draft'                => [
                'title'   => 'Iron Echo anuncia nueva gira europea para otoño',
                'excerpt' => 'La banda de hard rock Iron Echo confirma doce fechas europeas para presentar su nuevo álbum.',
                'content' => '<p>La banda de hard rock Iron Echo ha anunciado oficialmente una gira europea de doce conciertos para presentar su nuevo trabajo de estudio durante el próximo otoño.</p>',
            ],
        ]);
        $this->app->instance(EditorialAiPipeline::class, $pipelineMock);

        $imageResolverMock = Mockery::mock(PostImageResolver::class);
        $imageResolverMock->shouldReceive('resolveForPost')->once()->andReturn([
            'url'    => '/storage/posts/iron-echo-tour.jpg',
            'source' => 'attachment',
            'credit' => 'Rock Agency PR',
        ]);

        $safetyMock = Mockery::mock(EmailSafetyValidator::class)->makePartial();
        $safetyMock->shouldReceive('validatePublishableCoverImage')->once()->andReturn([
            'is_safe'   => true,
            'violation' => null,
        ]);
        $safetyMock->shouldReceive('validatePost')->once()->andReturn([
            'is_safe'    => true,
            'violations' => [],
        ]);
        $this->app->instance(EmailSafetyValidator::class, $safetyMock);

        $usageTracker = Mockery::mock(AiUsageTracker::class);
        $usageTracker->shouldReceive('isDailyLimitReached')->once()->andReturn(false);

        $parserManager = Mockery::mock(AiParserManager::class);

        $job = new ProcessExternalEmailWithAiJob([
            'message_id' => '<promo-valid-001@rockagency.example>',
            'sender'     => 'press@rockagency.example',
            'subject'    => 'PRESS RELEASE: Iron Echo European Tour',
            'body'       => 'Iron Echo announces 12 European dates this autumn.',
        ]);

        $job->handle($parserManager, $usageTracker, $imageResolverMock);

        $post = Post::with('sanitizedMeta')->where('author_email', 'press@rockagency.example')->first();
        $this->assertNotNull($post);
        $this->assertSame('published', $post->status);
        $this->assertTrue((bool) $post->is_published);
        $this->assertNotNull($post->sanitizedMeta);
        $this->assertSame('passed', $post->sanitizedMeta->security_status);
        $this->assertNull($post->sanitizedMeta->incident_reason);

        // Verificar que aparece en el bloque inferior de portada
        $homeResponse = $this->get('/');
        $homeResponse->assertOk();
        $lowerPosts = $homeResponse->viewData('posts');
        $this->assertSame(['Iron Echo anuncia nueva gira europea para otoño'], array_column($lowerPosts, 'title'));

        // Verificar envío de Telegram con cantidad, título y enlace público
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($post): bool {
            $text = (string) ($request['text'] ?? '');

            return str_contains($text, 'Publicadas automáticamente: <b>1</b>')
                && str_contains($text, 'Pendientes de revisión: <b>0</b>')
                && str_contains($text, $post->title)
                && str_contains($text, $post->url);
        });
    }

    public function test_promotional_policy_holds_with_concrete_reason_and_action_on_blockers(): void
    {
        $settings = $this->enableAutoPublishAndTelegram();
        $source = $this->createAuthorizedSource('press@rockagency.example', true);

        $post = Post::create([
            'title'          => 'Lanzamiento de prueba con bloqueo',
            'slug'           => 'lanzamiento-bloqueo-test',
            'status'         => 'draft',
            'is_published'   => false,
            'published_at'   => now(),
            'author_email'   => 'press@rockagency.example',
            'featured_image' => '/storage/posts/demo.jpg',
            'excerpt'        => 'Resumen válido de prueba editorial.',
            'content'        => [['type' => 'paragraph', 'value' => 'Cuerpo editorial suficientemente extenso para superar el umbral mínimo de caracteres exigido por la política.']],
            'categories'     => ['General'],
        ]);

        $policy = app(PromotionalAutoPublishPolicy::class);

        // 1. Remitente no autorizado
        $unauth = $policy->evaluate($post, [
            'sender_email' => 'desconocido@otraagencia.example',
            'settings'     => $settings,
        ]);
        $this->assertFalse($unauth['can_auto_publish']);
        $this->assertSame('needs_review', $unauth['security_status']);
        $this->assertStringContainsString('no pertenece a una fuente promocional autorizada', (string) $unauth['block_reason']);
        $this->assertNotEmpty($unauth['required_action']);

        // 2. Embargo activo futuro
        $embargo = $policy->evaluate($post, [
            'sender_email'      => 'press@rockagency.example',
            'source'            => $source,
            'is_embargo_active' => true,
            'embargo_until'     => now()->addDays(2),
            'settings'          => $settings,
        ]);
        $this->assertFalse($embargo['can_auto_publish']);
        $this->assertSame('held_embargo', $embargo['security_status']);
        $this->assertStringContainsString('embargo editorial', (string) $embargo['block_reason']);
        $this->assertStringContainsString('programar', strtolower((string) $embargo['required_action']));

        // 3. Inconsistencia de hechos / anti-alucinación
        $factFail = $policy->evaluate($post, [
            'sender_email' => 'press@rockagency.example',
            'source'       => $source,
            'consistency'  => [
                'is_consistent'     => false,
                'editorial_warning' => 'La fecha del concierto no figura en el correo original.',
            ],
            'settings'     => $settings,
        ]);
        $this->assertFalse($factFail['can_auto_publish']);
        $this->assertSame('needs_review', $factFail['security_status']);
        $this->assertStringContainsString('Comprobación de hechos fallida', (string) $factFail['block_reason']);
        $this->assertNotEmpty($factFail['required_action']);

        // 4. Imagen de portada no autorizada / faltante
        $postWithoutCover = Post::create([
            'title'          => 'Noticia sin portada verificada',
            'slug'           => 'noticia-sin-portada-verificada',
            'status'         => 'draft',
            'is_published'   => false,
            'published_at'   => now(),
            'author_email'   => 'press@rockagency.example',
            'featured_image' => null,
            'excerpt'        => 'Resumen válido de prueba editorial.',
            'content'        => [['type' => 'paragraph', 'value' => 'Cuerpo editorial suficientemente extenso para superar el umbral mínimo de caracteres exigido por la política.']],
            'categories'     => ['General'],
        ]);
        $coverFail = $policy->evaluate($postWithoutCover, [
            'sender_email' => 'press@rockagency.example',
            'source'       => $source,
            'settings'     => $settings,
        ]);
        $this->assertFalse($coverFail['can_auto_publish']);
        $this->assertSame('needs_review', $coverFail['security_status']);
        $this->assertStringContainsString('Portada rechazada', (string) $coverFail['block_reason']);
        $this->assertNotEmpty($coverFail['required_action']);
    }

    public function test_recoverable_ai_failure_triggers_retry_exception_without_creating_premature_draft(): void
    {
        $this->enableAutoPublishAndTelegram();

        $pipelineMock = Mockery::mock(EditorialAiPipeline::class);
        $pipelineMock->shouldReceive('process')->once()->andReturn([
            'status'         => 'fallback_draft',
            'failure_type'   => 'ai_failure',
            'failure_reason' => 'HTTP 429 Too Many Requests',
        ]);
        $this->app->instance(EditorialAiPipeline::class, $pipelineMock);

        $parserManager = Mockery::mock(AiParserManager::class);
        $parserManager->shouldReceive('isRecoverableError')->once()->with('HTTP 429 Too Many Requests')->andReturn(true);

        $usageTracker = Mockery::mock(AiUsageTracker::class);
        $usageTracker->shouldReceive('isDailyLimitReached')->once()->andReturn(false);

        $imageResolver = Mockery::mock(PostImageResolver::class);

        $job = new ProcessExternalEmailWithAiJob([
            'message_id' => '<retry-429@rockagency.example>',
            'sender'     => 'press@rockagency.example',
            'subject'    => 'Retry test',
            'body'       => 'Temporary AI failure body',
        ]);

        $this->assertSame(3, $job->tries);
        $this->assertSame([300, 900], $job->backoff);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Error temporal de IA recuperable');

        try {
            $job->handle($parserManager, $usageTracker, $imageResolver);
        } finally {
            $this->assertSame(0, Post::count());
        }
    }

    public function test_telegram_promotional_summary_deduplicates_identical_notifications(): void
    {
        Cache::flush();
        $this->enableAutoPublishAndTelegram();

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $service = app(EditorialTelegramDigestService::class);
        $payload = [
            'run_key'   => 'imap:test:2026-12-02-11',
            'published' => [
                ['id' => 101, 'title' => 'Estreno Rock Validado', 'url' => 'https://sevenrockradio.com/2026/12/02/estreno-rock'],
            ],
            'pending'   => [
                ['id' => 102, 'title' => 'Nota Embargada', 'reason' => 'Material bajo embargo editorial hasta 05/12/2026 10:00.', 'action' => 'Programar a partir de esa fecha.'],
            ],
        ];

        $first = $service->notifyPromotionalSummary($payload);
        $second = $service->notifyPromotionalSummary($payload);

        $this->assertTrue($first['sent']);
        $this->assertSame('sent', $first['reason']);
        $this->assertFalse($second['sent']);
        $this->assertSame('deduplicated', $second['reason']);
        Http::assertSentCount(1);
    }

    public function test_informational_style_warning_does_not_block_valid_promotional_auto_publish(): void
    {
        $settings = $this->enableAutoPublishAndTelegram();
        $source = $this->createAuthorizedSource('press@rockagency.example', true);

        $post = Post::create([
            'title'          => 'Banda valida con recomendacion opcional de estilo',
            'slug'           => 'banda-valida-recomendacion-estilo',
            'status'         => 'draft',
            'is_published'   => false,
            'published_at'   => now(),
            'author_email'   => 'press@rockagency.example',
            'featured_image' => '/storage/posts/banda-valida.jpg',
            'excerpt'        => 'Resumen limpio de prueba editorial.',
            'content'        => [['type' => 'paragraph', 'value' => 'Cuerpo editorial suficientemente extenso y verificado para superar las comprobaciones automáticas sin bloqueos reales.']],
            'categories'     => ['General'],
        ]);

        $safetyMock = Mockery::mock(EmailSafetyValidator::class)->makePartial();
        $safetyMock->shouldReceive('validatePublishableCoverImage')->once()->andReturn(['is_safe' => true, 'violation' => null]);
        $safetyMock->shouldReceive('validatePost')->once()->andReturn(['is_safe' => true, 'violations' => []]);
        $this->app->instance(EmailSafetyValidator::class, $safetyMock);

        $policy = app(PromotionalAutoPublishPolicy::class);

        // Recomendación informativa de estilo -> NO bloquea
        $styleResult = $policy->evaluate($post, [
            'sender_email'      => 'press@rockagency.example',
            'source'            => $source,
            'consistency'       => ['is_consistent' => true, 'discrepancies' => []],
            'editorial_warning' => 'Sugerencia opcional de estilo: el titular podría acortarse ligeramente.',
            'settings'          => $settings,
        ]);
        $this->assertTrue($styleResult['can_auto_publish']);
        $this->assertSame('passed', $styleResult['security_status']);
        $this->assertNull($styleResult['block_reason']);
        $this->assertCount(1, $styleResult['advisories']);

        // Incidencia editorial bloqueante -> SÍ retiene
        $incidentResult = $policy->evaluate($post, [
            'sender_email'      => 'press@rockagency.example',
            'source'            => $source,
            'consistency'       => ['is_consistent' => true, 'discrepancies' => []],
            'editorial_warning' => '[INCIDENCIA EDITORIAL]: Posible contradicción de fechas con comunicado anterior.',
            'settings'          => $settings,
        ]);
        $this->assertFalse($incidentResult['can_auto_publish']);
        $this->assertSame('needs_review', $incidentResult['security_status']);
        $this->assertStringContainsString('Incidencia editorial bloqueante', (string) $incidentResult['block_reason']);
    }

    public function test_setup_command_registers_exact_emails_only_and_enables_telegram_without_sending_messages(): void
    {
        Cache::flush();
        Http::fake();
        config(['services.external_programs.' . EditorialTelegramDigestService::SETTING_KEY => null]);
        app(EditorialTelegramDigestService::class)->setEnabled(false);

        // Dry-run no escribe nada
        $this->artisan('editorial:setup-promotional-autopublish', ['--enable-telegram' => true])
            ->assertExitCode(0);
        $this->assertSame(0, EmailSenderSource::count());
        $this->assertFalse(app(EditorialTelegramDigestService::class)->isEnabled());

        // Apply registra solo direcciones exactas (verified_domains = []) y activa Telegram sin enviar mensajes
        $this->artisan('editorial:setup-promotional-autopublish', [
            '--apply'           => true,
            '--enable-telegram' => true,
            '--only'            => ['metal-na-lata', 'inverse-music-group'],
        ])->assertExitCode(0);

        $this->assertSame(2, EmailSenderSource::count());
        foreach (EmailSenderSource::all() as $src) {
            $this->assertSame('authorized', $src->status);
            $this->assertTrue($src->auto_publish_allowed);
            $this->assertSame([], $src->verified_domains);
            $this->assertNotEmpty($src->authorized_emails);
        }
        $this->assertTrue(app(EditorialTelegramDigestService::class)->isEnabled());
        Http::assertNothingSent();
    }
}

