<?php

namespace Tests\Feature;

use App\Mail\PressSubmissionNotice;
use App\Models\{NewRelease, Post, PressSubmission, User};
use App\Services\{PressSubmissionNotifications, PressSubmissionService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Cache, Http, Mail, Storage, URL};
use Tests\TestCase;

class PressSubmissionNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'press_submissions.enabled' => true,
            'press_submissions.private_bucket_verified' => true,
            'press_submissions.notifications_enabled' => false,
            'press_submissions.notifications_test_mode' => false,
            'press_submissions.notifications_test_recipient' => null,
            'filesystems.disks.r2_private.bucket' => 'private-test',
            'filesystems.disks.r2_private.key' => 'test',
            'filesystems.disks.r2_private.secret' => 'test',
            'filesystems.disks.r2_private.endpoint' => 'https://test.r2.cloudflarestorage.com',
            'filesystems.disks.r2_private.url' => null,
            'filesystems.disks.r2.bucket' => 'public-test',
            'cache.default' => 'array',
        ]);

        Cache::flush();
        Mail::fake();
        Http::preventStrayRequests();
        Storage::fake('r2_private');
    }

    private function createRealSubmission(array $extra = [], array $files = []): PressSubmission
    {
        $payload = array_replace([
            'submission_token' => app(PressSubmissionService::class)->token(),
            'contact_name' => 'Ana Pérez',
            'email' => 'agencia.real@example.com',
            'kind' => 'news',
            'artist' => 'Banda Norte',
            'title' => 'Estreno de gira 2026',
            'body' => 'La banda presenta su gira de salas para el próximo trimestre con diez fechas confirmadas en distintas ciudades.',
            'public_links' => 'https://bandanorte.example.com/noticias',
            'private_links' => 'https://www.dropbox.com/scl/fi/abc123/kit-privado.zip?rlkey=topsecret999',
            'image_permission' => '1',
            'contact_consent' => '1',
        ], $extra);

        return app(PressSubmissionService::class)->receive($payload, $files);
    }

    private function createPublishedPost(string $slug = 'noticia-publicada-prueba', array $overrides = []): Post
    {
        return Post::withoutEvents(fn () => Post::create(array_merge([
            'title' => 'Estreno de gira 2026',
            'slug' => $slug,
            'author' => 'Seven Rock Radio',
            'content' => '<p>Contenido editorial público.</p>',
            'excerpt' => 'Resumen editorial público.',
            'status' => 'published',
            'is_published' => true,
            'published_at' => now()->subMinute(),
        ], $overrides)));
    }

    private function createPublishedRelease(string $slug = 'krypton-riff-thunder-line-test', array $overrides = []): NewRelease
    {
        return NewRelease::create(array_merge([
            'title' => 'Thunder Line',
            'artist_name' => 'Krypton Riff',
            'slug' => $slug,
            'release_type' => 'single',
            'proposal_summary' => 'Resumen de lanzamiento de prueba.',
            'description' => 'Descripción editorial pública.',
            'is_active' => true,
            'review_status' => NewRelease::REVIEW_PUBLISHED,
            'show_in_feed' => true,
            'origin' => 'press_form',
            'received_at' => now(),
            'is_embargo_active' => false,
        ], $overrides));
    }

    public function test_regression_real_submission_is_rejected_from_test_mode_without_mutating_state_or_verifying_agency(): void
    {
        $real = $this->createRealSubmission(['email' => 'agencia.real@example.com']);
        $post = $this->createPublishedPost('regresion-real-rechazada');
        $real->update([
            'status' => 'draft',
            'target_type' => $post->getMorphClass(),
            'target_id' => $post->id,
        ]);

        $notifier = app(PressSubmissionNotifications::class);

        // 1. processControlledTest sobre un envío real debe bloquearse sin tocar nada.
        $res = $notifier->processControlledTest($real, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'verification');
        $this->assertSame('not_test_fixture', $res['status']);
        Mail::assertNothingSent();

        // 2. Modo prueba global también rechaza envíos reales sin tocar fechas ni estados.
        config([
            'press_submissions.notifications_enabled' => true,
            'press_submissions.notifications_test_mode' => true,
            'press_submissions.notifications_test_recipient' => PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT,
        ]);
        $this->assertSame('not_test_fixture', $notifier->process($real));
        $this->artisan('press-submissions:notify')->assertSuccessful();

        $fresh = $real->fresh();
        $this->assertNull($fresh->mail_state);
        $this->assertNull($fresh->mail_attempted_at);
        $this->assertNull($fresh->verification_sent_at);
        $this->assertNull($fresh->email_verified_at);
        $this->assertNull($fresh->publication_notified_at);

        // 3. Un enlace firmado con mode=test sobre un UUID real nunca verifica la dirección de la agencia.
        $forgedTestLink = URL::temporarySignedRoute('press-submissions.verify', now()->addHour(), [
            'submission' => $real->id,
            'mode' => 'test',
            'email_hash' => hash('sha256', PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT),
        ]);
        $this->get($forgedTestLink)->assertForbidden();
        $this->assertNull($real->fresh()->email_verified_at);

        // 4. Vista previa y CLI también rechazan UUID real.
        $this->assertSame('not_test_fixture', $notifier->previewVerification($real)['status']);
        $this->assertSame('not_test_fixture', $notifier->previewPublication($real)['status']);
        $this->artisan('press-submissions:test-notices', ['--submission' => $real->id])->assertExitCode(1);
        $this->artisan('press-submissions:test-notices', [
            '--send' => true,
            '--confirm' => 'SI',
            '--submission' => $real->id,
            '--stage' => 'verification',
        ])->assertExitCode(1);
        $this->artisan('press-submissions:test-notices', ['--cleanup-fixture' => $real->id])->assertExitCode(1);

        $this->assertDatabaseHas('press_submissions', ['id' => $real->id, 'is_test_fixture' => false]);
        Mail::assertNothingSent();
    }

    public function test_test_fixture_created_by_admin_never_enters_live_circuit_when_test_config_is_removed(): void
    {
        $post = $this->createPublishedPost('aislamiento-prueba-a-real');

        // Solo administradores autenticados pueden crear un fixture de ensayo.
        $this->postJson(route('admin.press-submissions.test-fixtures.store'), ['post_id' => $post->id])->assertUnauthorized();
        $ordinary = User::factory()->create(['is_admin' => false]);
        $this->actingAs($ordinary)->postJson(route('admin.press-submissions.test-fixtures.store'), ['post_id' => $post->id])->assertForbidden();

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->postJson(route('admin.press-submissions.test-fixtures.store'), [
            'post_id' => $post->id,
            'contact_name' => 'José Font',
        ])->assertCreated();

        $fixture = PressSubmission::findOrFail($response->json('id'));
        $this->assertTrue($fixture->isTestFixture());
        $this->assertTrue($fixture->isExcludedFromLiveNotifications());

        // La bandeja editorial real y los borradores editoriales excluyen el fixture.
        $this->actingAs($admin)->get(route('admin.press-submissions.index'))->assertOk()->assertDontSee($fixture->id);
        $this->actingAs($admin)->post(route('admin.press-submissions.draft', $fixture))->assertStatus(422);

        $notifier = app(PressSubmissionNotifications::class);

        // Paso 1: verificación de prueba.
        $first = $notifier->processControlledTest($fixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'verification');
        $this->assertSame('sent', $first['status']);
        $this->assertStringStartsWith('[PRUEBA] ', $first['subject']);
        $this->get($first['url'])->assertRedirect(route('news-submission-guide'));
        $this->assertNotNull($fixture->fresh()->email_verified_at);

        // Paso 2: quitar configuración de prueba y activar el circuito real.
        config([
            'press_submissions.notifications_enabled' => true,
            'press_submissions.notifications_test_mode' => false,
            'press_submissions.notifications_test_recipient' => null,
        ]);
        config([
            'press_submissions.notifications_enabled' => true,
            'press_submissions.notifications_since' => now()->subMinute()->toIso8601String(),
        ]);
        Http::fake(['*' => Http::response('public page', 200)]);

        $this->assertSame('test_fixture_excluded_from_live', $notifier->process($fixture->fresh()));
        $this->artisan('press-submissions:notify')->assertSuccessful();
        $this->assertNull($fixture->fresh()->publication_notified_at);

        // Incluso si se manipula una sola marca del fixture, sigue excluido del circuito real.
        $fixture->update(['is_test_fixture' => false]);
        $this->assertTrue($fixture->fresh()->isExcludedFromLiveNotifications());
        $this->assertSame('test_fixture_excluded_from_live', $notifier->process($fixture->fresh()));

        // Solo existió el correo de verificación de prueba del Paso 1.
        Mail::assertSentCount(1);
    }

    public function test_verification_links_are_strictly_isolated_between_test_and_real_submissions(): void
    {
        $post = $this->createPublishedPost('verificacion-aislada');
        $notifier = app(PressSubmissionNotifications::class);
        $fixture = $notifier->createTestFixture($post, 'José Font');
        $real = $this->createRealSubmission(['email' => 'agencia.real@example.com']);

        // Enlace normal (sin mode=test) NO verifica un fixture de prueba.
        $normalLinkOnFixture = URL::temporarySignedRoute('press-submissions.verify', now()->addHour(), [
            'submission' => $fixture->id,
        ]);
        $this->get($normalLinkOnFixture)->assertForbidden();
        $this->assertNull($fixture->fresh()->email_verified_at);

        // Enlace de prueba con payload alterado a otra dirección NO verifica.
        $validTestLink = URL::temporarySignedRoute('press-submissions.verify', now()->addHour(), [
            'submission' => $fixture->id,
            'mode' => 'test',
            'email_hash' => hash('sha256', PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT),
        ]);
        $tamperedPayload = $fixture->payload;
        $tamperedPayload['email'] = 'agencia.real@example.com';
        $fixture->update(['payload' => $tamperedPayload]);

        $this->get($validTestLink)->assertForbidden();
        $this->assertSame('invalid_test_fixture_recipient', $notifier->processControlledTest($fixture->fresh(), PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'verification')['status']);

        // Restaurar email del fixture: ahora sí verifica solo ese fixture, sin tocar el envío real.
        $tamperedPayload['email'] = PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT;
        $fixture->update(['payload' => $tamperedPayload]);

        $this->get($validTestLink)->assertRedirect(route('news-submission-guide'));
        $this->assertNotNull($fixture->fresh()->email_verified_at);
        $this->assertNull($real->fresh()->email_verified_at);
    }

    public function test_controlled_test_flow_adds_prueba_prefix_supports_post_and_release_and_never_duplicates(): void
    {
        $post = $this->createPublishedPost('noticia-completa-prueba');
        $release = $this->createPublishedRelease('lanzamiento-completo-prueba');
        $notifier = app(PressSubmissionNotifications::class);

        $postFixture = $notifier->createTestFixture($post, 'José Font');
        $releaseFixture = $notifier->createTestFixture($release, 'José Font');

        // 1. Etapa de recepción y confirmación para Post con [PRUEBA].
        $step1 = $notifier->processControlledTest($postFixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'verification');
        $this->assertSame('sent', $step1['status']);
        $this->assertSame('[PRUEBA] Recepción de material y confirmación de correo — Seven Rock Radio', $step1['subject']);
        $this->assertSame('already_sent', $notifier->processControlledTest($postFixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'verification')['status']);

        Mail::assertSent(PressSubmissionNotice::class, function (PressSubmissionNotice $mail) use ($postFixture): bool {
            $rendered = $mail->render();
            return $mail->noticeSubject === '[PRUEBA] Recepción de material y confirmación de correo — Seven Rock Radio'
                && str_contains($rendered, 'Hola José Font,')
                && str_contains($rendered, 'Referencia del envío: '.$postFixture->id)
                && str_contains($rendered, 'pendiente de revisión')
                && str_contains($rendered, 'mode=test')
                && ! str_contains($rendered, '&amp;')
                && $mail->hasTo(PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT);
        });

        // 2. Publicación bloqueada hasta confirmar correo y obtener HTTP 200.
        $this->assertSame('email_not_verified', $notifier->processControlledTest($postFixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'publication')['status']);
        $this->get($step1['url'])->assertRedirect(route('news-submission-guide'));

        // Post en borrador, fecha futura o borrado bloquean el aviso.
        Post::withoutEvents(fn () => $post->update(['status' => 'draft', 'is_published' => false]));
        $this->assertSame('not_published', $notifier->processControlledTest($postFixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'publication')['status']);

        Post::withoutEvents(fn () => $post->update(['status' => 'published', 'is_published' => true, 'published_at' => now()->addHour()]));
        $this->assertSame('not_published', $notifier->processControlledTest($postFixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'publication')['status']);

        Post::withoutEvents(fn () => $post->update(['published_at' => now()->subMinute()]));
        Http::fake([
            $post->url => Http::sequence()
                ->push('redirect', 302, ['Location' => 'https://example.com'])
                ->push('missing', 404)
                ->push('public page', 200),
            $release->url => Http::response('release public page', 200),
        ]);

        $this->assertSame('public_link_pending', $notifier->processControlledTest($postFixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'publication')['status']);
        $this->assertSame('public_link_pending', $notifier->processControlledTest($postFixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'publication')['status']);

        $step2 = $notifier->processControlledTest($postFixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'publication');
        $this->assertSame('sent', $step2['status']);
        $this->assertSame('[PRUEBA] Publicación confirmada en Seven Rock Radio', $step2['subject']);
        $this->assertSame('already_sent', $notifier->processControlledTest($postFixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'publication')['status']);

        // 3. También funciona para NewRelease publicado.
        $releaseFixture->update(['email_verified_at' => now(), 'verification_sent_at' => now()]);
        $releasePub = $notifier->processControlledTest($releaseFixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'publication');
        $this->assertSame('sent', $releasePub['status']);
        $this->assertSame('[PRUEBA] Publicación confirmada en Seven Rock Radio', $releasePub['subject']);
        $this->assertSame($release->url, $releasePub['url']);

        Mail::assertSentCount(3);
    }

    public function test_public_form_cannot_forge_a_test_fixture(): void
    {
        $data = [
            'submission_token' => app(PressSubmissionService::class)->token(),
            'contact_name' => 'Intruso',
            'email' => 'agencia.externa@example.com',
            'kind' => 'news',
            'artist' => 'Banda Externa',
            'title' => 'Intento de falsificación de fixture',
            'body' => 'Texto suficientemente largo de prueba enviado desde el formulario público intentando forzar campos internos.',
            'image_permission' => '1',
            'contact_consent' => '1',
            'is_test_fixture' => '1',
            'storage_disk' => PressSubmission::TEST_FIXTURE_DISK,
            'storage_prefix' => 'test-fixture/forged',
            '_test_fixture' => '1',
        ];

        $this->post(route('press-submissions.store'), $data)->assertRedirect(route('news-submission-guide'));
        $submission = PressSubmission::sole();

        $this->assertFalse((bool) $submission->is_test_fixture);
        $this->assertSame('r2_private', $submission->storage_disk);
        $this->assertStringStartsWith('prensa/envios/', $submission->storage_prefix);
        $this->assertFalse($submission->isTestFixture());
        $this->assertFalse($submission->isExcludedFromLiveNotifications());

        $res = app(PressSubmissionNotifications::class)->processControlledTest($submission, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'verification');
        $this->assertSame('not_test_fixture', $res['status']);
        Mail::assertNothingSent();
    }

    public function test_live_circuit_remains_intact_for_real_submissions_without_prueba_prefix(): void
    {
        $real = $this->createRealSubmission(['email' => 'agencia.real@example.com']);
        config([
            'press_submissions.notifications_enabled' => true,
            'press_submissions.notifications_since' => now()->subMinute()->toIso8601String(),
        ]);

        $notifier = app(PressSubmissionNotifications::class);
        $this->assertSame('sent', $notifier->process($real));

        $verificationUrl = null;
        Mail::assertSent(PressSubmissionNotice::class, function (PressSubmissionNotice $mail) use (&$verificationUrl): bool {
            $this->assertSame('Recepción de material y confirmación de correo — Seven Rock Radio', $mail->noticeSubject);
            $this->assertStringNotContainsString('[PRUEBA]', $mail->noticeSubject);
            if (preg_match('#https?://[^\s]+/enviar-noticias/verificar/[^\s]+#', $mail->render(), $m)) {
                $verificationUrl = $m[0];
            }

            return $mail->hasTo('agencia.real@example.com');
        });

        $this->assertNotNull($verificationUrl);
        $this->get($verificationUrl)->assertRedirect(route('news-submission-guide'));
        $this->assertNotNull($real->fresh()->email_verified_at);

        $post = $this->createPublishedPost('noticia-real-viva');
        $real->update(['target_type' => $post->getMorphClass(), 'target_id' => $post->id]);
        Http::fake([$post->url => Http::response('ok', 200)]);

        $this->assertSame('sent', $notifier->process($real->fresh()));
        Mail::assertSent(PressSubmissionNotice::class, function (PressSubmissionNotice $mail) use ($post): bool {
            return $mail->noticeSubject === 'Publicación confirmada en Seven Rock Radio'
                && str_contains($mail->render(), $post->url)
                && $mail->hasTo('agencia.real@example.com');
        });
    }

    public function test_test_recipient_never_falls_back_when_missing_or_invalid(): void
    {
        $post = $this->createPublishedPost('destinatario-sin-fallback');
        $notifier = app(PressSubmissionNotifications::class);
        $fixture = $notifier->createTestFixture($post, 'José Font');

        foreach (['', 'no-es-email', 'otra@example.com', "prog.sevenrockradio@gmail.com\r\nBcc:otra@example.com"] as $invalidRecipient) {
            config([
                'press_submissions.notifications_enabled' => true,
                'press_submissions.notifications_test_mode' => true,
                'press_submissions.notifications_test_recipient' => $invalidRecipient,
            ]);

            $this->assertSame('invalid_test_recipient', $notifier->process($fixture));
            $this->assertSame('invalid_test_recipient', $notifier->processControlledTest($fixture, $invalidRecipient, 'verification')['status']);
        }

        Mail::assertNothingSent();
    }

    public function test_private_links_and_injected_urls_never_leak_into_test_previews_or_emails(): void
    {
        $post = $this->createPublishedPost('sin-fugas-privadas');
        $notifier = app(PressSubmissionNotifications::class);
        $fixture = $notifier->createTestFixture(
            $post,
            'José https://dropbox.com/s/leaked/file.zip?rlkey=abc123',
            'Banda https://drive.google.com/file/d/private123/view',
            'Título https://wetransfer.com/downloads/secret'
        );

        $preview1 = $notifier->previewVerification($fixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT);
        $preview2 = $notifier->previewPublication($fixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT);

        $this->assertSame('ready', $preview1['status']);
        $this->assertTrue($preview1['private_links_clean']);
        $this->assertSame('ready', $preview2['status']);
        $this->assertTrue($preview2['private_links_clean']);

        foreach ([$preview1['subject']."\n".$preview1['text'], $preview2['subject']."\n".$preview2['text']] as $content) {
            $this->assertStringNotContainsString('dropbox', strtolower($content));
            $this->assertStringNotContainsString('drive.google.com', strtolower($content));
            $this->assertStringNotContainsString('wetransfer', strtolower($content));
            $this->assertStringNotContainsString('no-exponer', $content);
            $this->assertStringNotContainsString('r2.cloudflarestorage.com', strtolower($content));
        }

        $this->assertStringStartsWith('[PRUEBA] ', $preview1['subject']);
        $this->assertStringStartsWith('[PRUEBA] ', $preview2['subject']);
        $this->assertStringContainsString('Hola José,', $preview1['text']);
        $this->assertStringContainsString($post->url, $preview2['text']);
    }

    public function test_smtp_failure_and_lock_contention_are_handled_safely_on_test_fixtures(): void
    {
        $post = $this->createPublishedPost('fallo-smtp-fixture');
        $notifier = app(PressSubmissionNotifications::class);
        $fixture = $notifier->createTestFixture($post, 'José Font');

        $lock = Cache::lock('press-mail:'.$fixture->id, 120);
        $this->assertTrue($lock->get());
        try {
            $locked = $notifier->processControlledTest($fixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'verification');
            $this->assertSame('locked', $locked['status']);
        } finally {
            $lock->release();
        }

        Mail::shouldReceive('to')
            ->once()
            ->with(PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT)
            ->andReturn(new class {
                public function send($mailable): void
                {
                    throw new \RuntimeException('Simulated SMTP transport timeout');
                }
            });

        $failed = $notifier->processControlledTest($fixture, PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'verification');
        $this->assertSame('requires_review', $failed['status']);
        $this->assertSame('requires_review', $fixture->fresh()->mail_state);
        $this->assertNull($fixture->fresh()->verification_sent_at);

        // No reintenta automáticamente después de requires_review.
        $retry = $notifier->processControlledTest($fixture->fresh(), PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT, 'verification');
        $this->assertSame('requires_review', $retry['status']);
    }

    public function test_console_command_manages_fixtures_enforces_dry_run_and_guards_controlled_send(): void
    {
        $post = $this->createPublishedPost('cli-fixture-prueba');

        // Dry-run sintético funciona y muestra [PRUEBA] sin guardar nada en BD.
        $this->artisan('press-submissions:test-notices', [
            '--post' => $post->id,
            '--contact' => 'José Font',
        ])
            ->expectsOutputToContain('[PRUEBA] Recepción de material y confirmación de correo')
            ->expectsOutputToContain('[PRUEBA] Publicación confirmada en Seven Rock Radio')
            ->expectsOutputToContain($post->url)
            ->assertExitCode(0);
        $this->assertSame(0, PressSubmission::count());

        // --create-fixture crea un único fixture persistente sin enviar correos.
        $this->artisan('press-submissions:test-notices', [
            '--create-fixture' => true,
            '--post' => $post->id,
            '--contact' => 'José Font',
        ])->assertExitCode(0);
        Mail::assertNothingSent();

        $fixture = PressSubmission::sole();
        $this->assertTrue($fixture->isTestFixture());

        // Vista previa y envío único sobre el fixture persistente.
        $this->artisan('press-submissions:test-notices', ['--submission' => $fixture->id])->assertExitCode(0);
        $this->artisan('press-submissions:test-notices', [
            '--send' => true,
            '--confirm' => 'SI',
            '--submission' => $fixture->id,
            '--stage' => 'verification',
        ])->assertExitCode(0);

        // Repetir el mismo envío falla sin duplicar.
        $this->artisan('press-submissions:test-notices', [
            '--send' => true,
            '--confirm' => 'SI',
            '--submission' => $fixture->id,
            '--stage' => 'verification',
        ])->assertExitCode(1);
        Mail::assertSentCount(1);

        // --cleanup-fixture elimina únicamente el fixture.
        $this->artisan('press-submissions:test-notices', ['--cleanup-fixture' => $fixture->id])->assertExitCode(0);
        $this->assertSame(0, PressSubmission::count());
    }

    public function test_historical_submissions_before_cutoff_are_excluded_without_mutating_state(): void
    {
        Mail::fake();
        config([
            'press_submissions.notifications_enabled' => true,
            'press_submissions.notifications_test_mode' => false,
            'press_submissions.notifications_test_recipient' => null,
            'press_submissions.notifications_since' => '2026-12-11T12:00:00+01:00',
        ]);

        $historical = $this->createRealSubmission([
            'title' => 'Envío histórico previo al corte',
            'payload' => [
                'contact_name' => 'Agencia Histórica',
                'email' => 'historico@example.com',
                'body' => str_repeat('Contenido histórico de prensa. ', 5),
            ],
        ]);
        $historical->forceFill(['created_at' => \Carbon\Carbon::parse('2026-12-10T10:00:00+01:00')])->save();

        $fresh = $this->createRealSubmission([
            'title' => 'Envío nuevo posterior al corte',
            'payload' => [
                'contact_name' => 'Agencia Nueva',
                'email' => 'nueva@example.com',
                'body' => str_repeat('Contenido nuevo de prensa. ', 5),
            ],
        ]);
        $fresh->forceFill(['created_at' => \Carbon\Carbon::parse('2026-12-11T12:05:00+01:00')])->save();

        $serviceResult = app(PressSubmissionNotifications::class)->process($historical);
        $this->assertSame('before_notifications_cutoff', $serviceResult);
        $historical->refresh();
        $this->assertNull($historical->verification_sent_at);
        $this->assertNull($historical->publication_notified_at);
        $this->assertNull($historical->mail_state);
        $this->assertNull($historical->mail_attempted_at);

        $this->artisan('press-submissions:notify')->assertExitCode(0);
        $historical->refresh();
        $this->assertNull($historical->verification_sent_at);
        $this->assertNull($historical->mail_attempted_at);

        $fresh->refresh();
        $this->assertNotNull($fresh->verification_sent_at);
        Mail::assertSentCount(1);
    }

    public function test_test_recipient_handles_null_empty_valid_and_invalid_values(): void
    {
        Mail::fake();
        config([
            'press_submissions.notifications_enabled' => true,
            'press_submissions.notifications_test_mode' => false,
            'press_submissions.notifications_since' => '2026-12-11T00:00:00+01:00',
        ]);

        $real = $this->createRealSubmission([
            'title' => 'Envío real para probar destinatario',
            'payload' => [
                'contact_name' => 'Agencia Real',
                'email' => 'agencia@example.com',
                'body' => str_repeat('Contenido real de prensa. ', 5),
            ],
        ]);
        $real->forceFill(['created_at' => \Carbon\Carbon::parse('2026-12-11T10:00:00+01:00')])->save();

        // 1. Invalid test recipient: blocks without falling back to real recipient
        config(['press_submissions.notifications_test_recipient' => 'invalido@example.com']);
        $this->assertSame('not_test_fixture', app(PressSubmissionNotifications::class)->process($real));
        Mail::assertNothingSent();

        // 2. Valid test recipient: still blocks real submission (test mode active)
        config(['press_submissions.notifications_test_recipient' => PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT]);
        $this->assertSame('not_test_fixture', app(PressSubmissionNotifications::class)->process($real));
        Mail::assertNothingSent();

        // 3. Empty string '' disables test recipient -> live circuit runs
        config(['press_submissions.notifications_test_recipient' => '']);
        $this->artisan('press-submissions:notify')->assertExitCode(0);
        $real->refresh();
        $this->assertNotNull($real->verification_sent_at);
        Mail::assertSentCount(1);
    }

    public function test_cutoff_unifies_timezone_offsets_and_is_inclusive(): void
    {
        Mail::fake();
        config([
            'app.timezone' => 'Europe/Madrid',
            'press_submissions.notifications_enabled' => true,
            'press_submissions.notifications_test_mode' => false,
            'press_submissions.notifications_test_recipient' => null,
            // 12:00:00-05:00 == 18:00:00+01:00 in Europe/Madrid
            'press_submissions.notifications_since' => '2026-12-11T12:00:00-05:00',
        ]);

        $before = $this->createRealSubmission([
            'title' => '1s antes del corte',
            'payload' => ['contact_name' => 'A', 'email' => 'before@example.com', 'body' => str_repeat('Texto ', 20)],
        ]);
        $before->forceFill(['created_at' => \Carbon\Carbon::parse('2026-12-11T17:59:59+01:00')])->save();

        $exact = $this->createRealSubmission([
            'title' => 'Exactamente en el corte',
            'payload' => ['contact_name' => 'B', 'email' => 'exact@example.com', 'body' => str_repeat('Texto ', 20)],
        ]);
        $exact->forceFill(['created_at' => \Carbon\Carbon::parse('2026-12-11T18:00:00+01:00')])->save();

        $after = $this->createRealSubmission([
            'title' => '1s después del corte',
            'payload' => ['contact_name' => 'C', 'email' => 'after@example.com', 'body' => str_repeat('Texto ', 20)],
        ]);
        $after->forceFill(['created_at' => \Carbon\Carbon::parse('2026-12-11T18:00:01+01:00')])->save();

        $this->artisan('press-submissions:notify')->assertExitCode(0);

        $before->refresh();
        $exact->refresh();
        $after->refresh();

        $this->assertNull($before->verification_sent_at);
        $this->assertNull($before->mail_attempted_at);
        $this->assertNotNull($exact->verification_sent_at);
        $this->assertNotNull($after->verification_sent_at);
        Mail::assertSentCount(2);
    }

    public function test_missing_or_invalid_cutoff_blocks_live_circuit_without_mutating_records(): void
    {
        Mail::fake();
        config([
            'press_submissions.notifications_enabled' => true,
            'press_submissions.notifications_test_mode' => false,
            'press_submissions.notifications_test_recipient' => null,
        ]);

        $real = $this->createRealSubmission([
            'title' => 'Envío real protegido ante corte inválido',
            'payload' => ['contact_name' => 'D', 'email' => 'd@example.com', 'body' => str_repeat('Texto ', 20)],
        ]);

        foreach ([null, '', 'yesterday', 'today', '2026-12-11T12:00:00'] as $badCutoff) {
            config(['press_submissions.notifications_since' => $badCutoff]);

            $this->artisan('press-submissions:notify')->assertExitCode(1);

            $status = app(PressSubmissionNotifications::class)->process($real);
            $expected = ($badCutoff === null || $badCutoff === '') ? 'missing_notifications_since' : 'invalid_notifications_since';
            $this->assertSame($expected, $status);

            $real->refresh();
            $this->assertNull($real->verification_sent_at);
            $this->assertNull($real->email_verified_at);
            $this->assertNull($real->publication_notified_at);
            $this->assertNull($real->mail_state);
            $this->assertNull($real->mail_attempted_at);
        }

        Mail::assertNothingSent();
    }
}
