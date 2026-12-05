<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\ExternalNewsPublishedMail;
use App\Models\BandNewsBrief;
use App\Models\EditorialIncident;
use App\Models\EmailSenderSource;
use App\Models\ExternalNewsIngestion;
use App\Models\ExternalNewsNotification;
use App\Models\MarketingMailAccount;
use App\Models\Post;
use App\Models\ThemeSetting;
use App\Services\EditorialAiPipeline;
use App\Services\EmailSafetyValidator;
use App\Services\ExternalNewsIntakeService;
use App\Services\ExternalNewsPublicationNotifier;
use App\Services\PostImageResolver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

class ExternalNewsCircuitTest extends TestCase
{
    use RefreshDatabase;

    private function prepareBaseSettings(bool $enableNotifications = true): ThemeSetting
    {
        Cache::flush();
        ThemeSetting::clearCache();
        $settings = ThemeSetting::current();
        $settings->email_processing_enabled = true;
        $settings->email_auto_publish = true;
        $settings->email_daily_posts_limit = 3;
        $settings->external_news_intake_started_at = now()->subHours(2);
        $settings->external_news_brief_ttl_days = 14;
        $settings->external_news_brief_daily_limit = 15;
        $settings->external_news_notifications_enabled = $enableNotifications;
        $settings->external_news_promo_invite_enabled = false;
        $settings->save();

        return $settings->fresh();
    }

    private function mockSafeArticlePipeline(string $artist, string $title, ?string $content = null): void
    {
        $body = $content ?: "<p>La banda {$artist} confirma oficialmente los detalles de «{$title}», un lanzamiento directo de hard rock que ya se encuentra disponible en plataformas oficiales.</p><p>El proyecto presenta este nuevo capítulo con fechas confirmadas y enlace público verificado para la audiencia de Seven Rock Radio.</p>";

        $pipelineMock = Mockery::mock(EditorialAiPipeline::class);
        $pipelineMock->shouldReceive('process')->andReturn([
            'status'               => 'draft_ready',
            'content_type'         => 'musical_news',
            'is_rectification'     => false,
            'is_under_embargo'     => false,
            'embargo_until'        => null,
            'publish_permitted_at' => now(),
            'consistency'          => ['is_consistent' => true, 'discrepancies' => []],
            'stage1_facts'         => [
                'artist_name'    => $artist,
                'release_title'  => $title,
                'verified_evidence' => [
                    'spotify_url' => 'https://open.spotify.com/track/4uLU6hMCjMI75M1A2tKUQC',
                ],
            ],
            'draft'                => [
                'title'   => "{$artist}: {$title}",
                'excerpt' => "{$artist} presenta «{$title}», su nueva entrega musical con datos confirmados y enlace oficial.",
                'content' => $body,
            ],
        ]);
        $this->app->instance(EditorialAiPipeline::class, $pipelineMock);

        $imageResolverMock = Mockery::mock(PostImageResolver::class);
        $imageResolverMock->shouldReceive('resolveForPost')->andReturn([
            'url'    => '/storage/posts/test-band-cover.jpg',
            'source' => 'attachment',
            'credit' => 'Prensa Oficial',
        ]);
        $this->app->instance(PostImageResolver::class, $imageResolverMock);

        $safetyMock = Mockery::mock(EmailSafetyValidator::class)->makePartial();
        $safetyMock->shouldReceive('validatePublishableCoverImage')->andReturn([
            'is_safe'         => true,
            'violation'       => null,
            'normalized_path' => '/storage/posts/test-band-cover.jpg',
        ]);
        $safetyMock->shouldReceive('validatePost')->andReturn([
            'is_safe'    => true,
            'violations' => [],
        ]);
        $this->app->instance(EmailSafetyValidator::class, $safetyMock);
    }

    public function test_setup_command_registers_exact_16_contacts_without_full_domains_and_preserves_existing(): void
    {
        $this->artisan('editorial:setup-promotional-autopublish', ['--apply' => true])
            ->assertExitCode(0);

        // 12 fuentes base + 8 nuevas = 20 (PlugMetal y Reaction Management combinadas sin duplicar)
        $this->assertSame(20, EmailSenderSource::count());

        $plugmetal = EmailSenderSource::where('slug', 'plugmetal')->firstOrFail();
        $this->assertEqualsCanonicalizing(
            ['contacto@plugmetal.com', 'contato@plugmetal.com', 'asesoria@plugmetal.com'],
            $plugmetal->authorized_emails
        );

        $reaction = EmailSenderSource::where('slug', 'reaction-management')->firstOrFail();
        $this->assertEqualsCanonicalizing(
            ['radio@reaction-management.com', 'jay.burnett@reaction-management.com'],
            $reaction->authorized_emails
        );

        $expectedExact = [
            'tarjaalphaomega@gmail.com',
            'contact@vvisionagency.com',
            'jzpress4@metalnalata.com.br',
            'info@inverse.fi',
            'jay.burnett@reaction-management.com',
            'joe@dazyrecords.com',
            'asesoria@plugmetal.com',
            'purplesagepr@67511877.mailchimpapp.com',
            'prensa@thefishfactory.es',
            'gonzalo@recargadoptt.cl',
            'raulreyeslml@gmail.com',
            'maxeffortpro@11615428.brevosend.com',
            'm4d@m4dmusic.com',
            'kostassalomidis@yahoo.gr',
            'plugginbaby@haulix.com',
            'periodistaeditorial@gmail.com',
        ];

        $resolver = app(\App\Services\EmailSenderSourceResolver::class);
        foreach ($expectedExact as $email) {
            $res = $resolver->resolve($email);
            $this->assertSame('authorized', $res['status'], "Debe autorizar exactamente {$email}");
            $this->assertSame('exact_email', $res['match_type']);
        }

        // Nunca autorizar dominios completos de Gmail, Yahoo, Mailchimp, Brevo o Haulix
        foreach ([
            'random@gmail.com',
            'otra@yahoo.gr',
            'alguien@67511877.mailchimpapp.com',
            'otro@11615428.brevosend.com',
            'desconocido@haulix.com',
        ] as $unlisted) {
            $res = $resolver->resolve($unlisted);
            $this->assertSame('unknown', $res['status'], "No debe autorizar dominio completo para {$unlisted}");
        }
    }

    public function test_same_news_across_both_mailboxes_with_different_subject_and_id_deduplicates_and_notifies_once(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(true);
        $this->artisan('editorial:setup-promotional-autopublish', ['--apply' => true])->assertExitCode(0);
        $this->mockSafeArticlePipeline('Voltbreak', 'High Voltage Nights');

        $service = app(ExternalNewsIntakeService::class);

        $longBody = "La banda Voltbreak presenta su nuevo álbum High Voltage Nights, grabado en directo con diez canciones de hard rock clásico y gira europea confirmada para noviembre. Escúchalo en https://open.spotify.com/album/4uLU6hMCjMI75M1A2tKUQC?utm_source=presskit y consulta el comunicado completo de prensa con todas las fechas oficiales en la web de la banda.";

        // Llega primero a press.sevenrockradio@gmail.com
        $first = $service->processIncomingMessage([
            'mailbox'            => 'press.sevenrockradio@gmail.com',
            'message_id'         => '<msg-press-001@inverse.fi>',
            'sender_email'       => 'info@inverse.fi',
            'sender_name'        => 'Inverse Records',
            'subject'            => 'Voltbreak presenta su nuevo álbum High Voltage Nights',
            'body'               => $longBody,
            'received_at'        => now(),
            'is_seen_in_mailbox' => true, // incluso ya leído por José
        ], $settings);

        $this->assertSame('published_post', $first['status']);
        $this->assertSame(1, Post::count());

        // Llega al otro buzón con distinto Message-ID, distinto asunto y otro parámetro UTM
        $second = $service->processIncomingMessage([
            'mailbox'            => 'sevenrockradio@gmail.com',
            'message_id'         => '<msg-main-999@inverse.fi>',
            'sender_email'       => 'info@inverse.fi',
            'sender_name'        => 'Inverse Records',
            'subject'            => 'Fwd: Nota urgente — Voltbreak: High Voltage Nights',
            'body'               => str_replace('utm_source=presskit', 'utm_source=newsletter2', $longBody),
            'received_at'        => now()->addMinutes(2),
            'is_seen_in_mailbox' => false,
        ], $settings);

        $this->assertSame('duplicate', $second['status']);
        $this->assertSame(1, Post::count(), 'No debe crearse una segunda publicación.');
        $this->assertSame(2, ExternalNewsIngestion::count(), 'Deben conservarse las dos recepciones para trazabilidad.');
        $this->assertSame($first['ingestion_id'], ExternalNewsIngestion::find($second['ingestion_id'])->duplicate_of_id);

        // Una sola notificación enviada para el contacto y la publicación
        Mail::assertSent(ExternalNewsPublishedMail::class, 1);
        $this->assertSame(1, ExternalNewsNotification::count());
    }

    public function test_two_distinct_news_from_same_band_are_not_confused_as_duplicates(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(false);
        $this->mockSafeArticlePipeline('Steel Horizon', 'Echoes of Fire');

        $service = app(ExternalNewsIntakeService::class);

        $first = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<sh-1@band.example>',
            'sender_email' => 'contact@steelhorizon.example',
            'sender_name'  => 'Steel Horizon',
            'subject'      => 'Steel Horizon presenta «Echoes of Fire»',
            'body'         => 'Steel Horizon presenta su nuevo single en https://open.spotify.com/track/1111111111111111111111',
            'received_at'  => now(),
        ], $settings);

        $second = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<sh-2@band.example>',
            'sender_email' => 'contact@steelhorizon.example',
            'sender_name'  => 'Steel Horizon',
            'subject'      => 'Steel Horizon anuncia su gira «Madrid Night 2027»',
            'body'         => 'Steel Horizon estrena videoclip oficial en directo en https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'received_at'  => now()->addMinutes(5),
        ], $settings);

        $this->assertSame('published_brief', $first['status']);
        $this->assertSame('published_brief', $second['status']);
        $this->assertSame(2, BandNewsBrief::count());
        $this->assertNotSame($first['brief_id'], $second['brief_id']);
    }

    public function test_first_time_band_can_publish_without_permanent_authorization_and_noise_is_filtered(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(true);
        $this->mockSafeArticlePipeline('Pedro Pérez', 'Fuego en la Carretera');

        $service = app(ExternalNewsIntakeService::class);

        // Banda nueva enviando artículo legítimo por primera vez
        $bandRes = $service->processIncomingMessage([
            'mailbox'      => 'press.sevenrockradio@gmail.com',
            'message_id'   => '<band-new-1@indierock.example>',
            'sender_email' => 'pedro@pedroperezband.example',
            'sender_name'  => 'Pedro Pérez',
            'subject'      => 'Pedro Pérez presenta «Fuego en la Carretera»',
            'body'         => "La banda española Pedro Pérez publica su nuevo disco de rock «Fuego en la Carretera» con diez canciones grabadas en estudio analógico junto a músicos invitados y gira de presentación nacional confirmada. Ya disponible para escuchar en https://open.spotify.com/album/7777777777777777777777 con toda la información oficial del lanzamiento.",
            'received_at'  => now(),
        ], $settings);

        $this->assertSame('published_post', $bandRes['status']);
        // Nunca debe quedar autorizada permanentemente ni autorizarse su dominio
        $this->assertSame(0, EmailSenderSource::where('authorized_emails', 'like', '%pedroperezband.example%')->count());

        // Solicitud de reseña / propuesta comercial / conversación / spam -> NO se autopublican
        $review = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<rev-1@band.example>',
            'sender_email' => 'banda@review.example',
            'subject'      => 'Review request: Our debut demo',
            'body'         => 'Hi team, review request for our upcoming demo album.',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('held_review', $review['status']);
        $this->assertSame('review_request', $review['classification']);

        $commercial = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<seo-1@agency.example>',
            'sender_email' => 'sales@seoagency.example',
            'subject'      => 'Propuesta comercial / Guest Post',
            'body'         => 'Ofrecemos backlink exchange and sponsored post packages.',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('held_review', $commercial['status']);
        $this->assertSame('commercial', $commercial['classification']);

        $reply = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<re-1@band.example>',
            'sender_email' => 'amigo@band.example',
            'subject'      => 'Re: entrevista',
            'body'         => 'Muchas gracias por tu respuesta, te confirmo mañana.',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('held_review', $reply['status']);
        $this->assertSame('conversation_reply', $reply['classification']);

        $bounce = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<bounce-1@mail.example>',
            'sender_email' => 'mailer-daemon@googlemail.com',
            'subject'      => 'Delivery Status Notification (Failure)',
            'body'         => 'Undelivered Mail Returned to Sender.',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('discarded', $bounce['status']);
    }

    public function test_brief_promotion_to_full_article_links_records_and_hides_duplicate_on_home(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(true);
        $this->mockSafeArticlePipeline('Pedro Pérez', 'Relámpago');

        $service = app(ExternalNewsIntakeService::class);

        // 1. Llega aviso breve válido (1-2 líneas + enlace Spotify) -> BandNewsBrief
        $briefRes = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<brief-pedro@band.example>',
            'sender_email' => 'pedro@banda.example',
            'sender_name'  => 'Pedro Pérez',
            'subject'      => 'Pedro Pérez presenta «Relámpago»',
            'body'         => 'Pedro Pérez presenta su nuevo sencillo «Relámpago». Escuchar: https://open.spotify.com/track/9999999999999999999999',
            'received_at'  => now(),
        ], $settings);

        $this->assertSame('published_brief', $briefRes['status']);
        /** @var BandNewsBrief $brief */
        $brief = $briefRes['brief'];
        $this->assertSame('Escuchar', $brief->link_label);
        $this->assertTrue($brief->isPubliclyVisible());

        // Notificación del aviso enlaza URL pública estable sin afirmar artículo
        Mail::assertSent(ExternalNewsPublishedMail::class, function (ExternalNewsPublishedMail $mail) use ($brief): bool {
            return $mail->isBriefNotice === true
                && str_contains($mail->publicUrl, "/novedades-bandas/{$brief->slug}")
                && ! str_contains(mb_strtolower($mail->bodyLine), 'artículo');
        });

        // 2. Más tarde llega nota completa ampliando «Relámpago» al otro buzón -> se promueve a Post y se oculta el aviso duplicado
        $articleRes = $service->processIncomingMessage([
            'mailbox'      => 'press.sevenrockradio@gmail.com',
            'message_id'   => '<article-pedro@agency.example>',
            'sender_email' => 'pedro@banda.example',
            'sender_name'  => 'Pedro Pérez',
            'subject'      => 'Nota completa: Pedro Pérez presenta «Relámpago»',
            'body'         => "Pedro Pérez publica oficialmente «Relámpago», adelanto de su próximo trabajo de estudio grabado junto a músicos invitados en Madrid con gira confirmada por cinco ciudades españolas en otoño y detalles de producción revelados en comunicado oficial: https://open.spotify.com/track/9999999999999999999999",
            'received_at'  => now()->addHour(),
        ], $settings);

        $this->assertSame('promoted_brief_to_post', $articleRes['status']);
        $brief->refresh();
        $this->assertSame(BandNewsBrief::STATUS_PROMOTED, $brief->status);
        $this->assertSame($articleRes['post_id'], $brief->promoted_post_id);
        $this->assertFalse($brief->isPubliclyVisible());
    }

    public function test_historical_cut_off_date_and_explicit_and_unannounced_contradictions(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(true);
        $service = app(ExternalNewsIntakeService::class);

        // Correo histórico previo al inicio del circuito -> ignorado sin publicar ni notificar
        $historical = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<old-2025@inverse.fi>',
            'sender_email' => 'info@inverse.fi',
            'subject'      => 'Old Band lanza tema viejo',
            'body'         => 'Old Band estrena sencillo https://open.spotify.com/track/0000000000000000000000',
            'received_at'  => now()->subDays(2),
        ], $settings);

        $this->assertSame('skipped_historical', $historical['status']);
        Mail::assertNothingSent();

        // Noticia publicada originalmente en buzón 1
        $post = Post::create([
            'title'          => 'Thunderaxe anuncia concierto en Sala La Riviera el 14 de marzo',
            'slug'           => 'thunderaxe-concierto-riviera',
            'content'        => [['type' => 'paragraph', 'value' => 'Thunderaxe actuará el 14 de marzo en la Sala La Riviera de Madrid.']],
            'excerpt'        => 'Concierto de Thunderaxe.',
            'status'         => 'published',
            'is_published'   => true,
            'published_at'   => now()->subMinutes(30),
            'author_email'   => 'info@inverse.fi',
            'source_subject' => 'Thunderaxe concierto Madrid',
        ]);

        // 1) Fe de erratas explícita llegada al OTRO buzón
        $explicitCorrection = $service->processIncomingMessage([
            'mailbox'      => 'press.sevenrockradio@gmail.com',
            'message_id'   => '<errata-1@inverse.fi>',
            'sender_email' => 'info@inverse.fi',
            'subject'      => 'Fe de erratas: Thunderaxe concierto Madrid',
            'body'         => 'Fe de erratas sobre Thunderaxe en la Sala La Riviera: el show será el 21 de marzo.',
            'received_at'  => now(),
        ], $settings);

        $this->assertSame('rectification_incident', $explicitCorrection['status']);
        $this->assertNotNull($explicitCorrection['incident_id']);
        $this->assertSame(1, Post::where('slug', 'like', 'thunderaxe%')->count());
        $this->assertSame('published', $post->fresh()->status, 'No debe despublicar ni sobrescribir silenciosamente.');

        // 2) Contradicción factual NO anunciada llegada al otro buzón (cambio de recinto sin decir "fe de erratas")
        $silentContradiction = $service->processIncomingMessage([
            'mailbox'      => 'press.sevenrockradio@gmail.com',
            'message_id'   => '<silent-change-2@inverse.fi>',
            'sender_email' => 'info@inverse.fi',
            'subject'      => 'Thunderaxe concierto Madrid — horario y sala',
            'body'         => 'Thunderaxe actuará finalmente en la Sala Copérnico el 14 de marzo con nuevas bandas invitadas para esta noche especial en la capital.',
            'received_at'  => now()->addMinutes(5),
        ], $settings);

        $this->assertSame('rectification_incident', $silentContradiction['status']);
        $incident = EditorialIncident::findOrFail($silentContradiction['incident_id']);
        $this->assertSame('unannounced_contradiction', $incident->incident_type);
        $this->assertArrayHasKey('before', $incident->detected_diff);
        $this->assertArrayHasKey('after', $incident->detected_diff);
        $this->assertSame(1, Post::where('slug', 'like', 'thunderaxe%')->count());
    }

    public function test_embargo_spoofing_daily_limits_noreply_and_darth_vader_isolation(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(true);
        $settings->email_daily_posts_limit = 1;
        $settings->external_news_brief_daily_limit = 1;
        $settings->save();

        $service = app(ExternalNewsIntakeService::class);

        // Aislamiento estricto de Darth Vader
        $dv = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<dv-1@gmail.com>',
            'sender_email' => Post::DARTH_VADER_EMAIL,
            'subject'      => '[DV-1] Noticias Rock',
            'body'         => 'Entrega de Darth Vader.',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('isolated_darth_vader', $dv['status']);

        // Spoofing detectado en cabeceras
        $spoof = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<spoof-1@evil.example>',
            'sender_email' => 'info@inverse.fi',
            'subject'      => 'Crimson Tide lanza single',
            'body'         => 'Crimson Tide presenta «Ash» en https://open.spotify.com/track/8888888888888888888888',
            'raw_headers'  => 'Authentication-Results: mx.google.com; spf=fail; dkim=fail; dmarc=fail',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('held_security', $spoof['status']);

        // Aviso bajo embargo -> retenido sin salir al cintillo
        $embargoBrief = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<emb-1@band.example>',
            'sender_email' => 'press@band.example',
            'sender_name'  => 'Midnight Wolf',
            'subject'      => 'Midnight Wolf presenta «Moon» [EMBARGO UNTIL 2027-05-01]',
            'body'         => 'EMBARGO STRICT UNTIL 2027-05-01. Midnight Wolf presenta «Moon»: https://open.spotify.com/track/5555555555555555555555',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('held_embargo', $embargoBrief['status']);
        $this->assertSame(0, BandNewsBrief::visibleOnHome()->count());

        // Notificación con no-reply -> se registra salto sin bloquear el aviso publicado
        $validBrief = BandNewsBrief::create([
            'artist_name'  => 'Iron Bells',
            'headline'     => 'Iron Bells estrena videoclip «Strike»',
            'link_url'     => 'https://www.youtube.com/watch?v=abcdefghijk',
            'link_label'   => BandNewsBrief::LABEL_VIDEO,
            'status'       => BandNewsBrief::STATUS_PUBLISHED,
            'published_at' => now(),
            'expires_at'   => now()->addDays(14),
            'sender_email' => 'no-reply@distributor.example',
        ]);
        $notifyRes = app(ExternalNewsPublicationNotifier::class)->notifyIfPublished($validBrief);
        $this->assertFalse($notifyRes['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_SKIPPED_INVALID_RECIPIENT, $notifyRes['status']);
        $this->assertTrue($validBrief->fresh()->isPubliclyVisible());

        // Límite diario de avisos breves aplaza el siguiente en lugar de perderlo
        $deferred = $service->processIncomingMessage([
            'mailbox'      => 'press.sevenrockradio@gmail.com',
            'message_id'   => '<brief-overflow@band.example>',
            'sender_email' => 'contacto@banda2.example',
            'sender_name'  => 'Black Viper',
            'subject'      => 'Black Viper presenta «Venom»',
            'body'         => 'Black Viper estrena su nuevo sencillo «Venom» en https://open.spotify.com/track/1231231231231231231231',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('deferred_limit', $deferred['status']);
        $this->assertSame('deferred_limit', ExternalNewsIngestion::find($deferred['ingestion_id'])->result_status);

        // Gancho promocional futuro permanece inactivo (promo_invite_included = false)
        $this->assertSame(0, ExternalNewsNotification::where('promo_invite_included', true)->count());
    }

    public function test_home_renders_band_news_briefs_strip_states_and_keeps_mailboxes_audit_safe(): void
    {
        $this->prepareBaseSettings(false);

        // 0 avisos: franja oculta
        $this->get('/')
            ->assertOk()
            ->assertDontSee('id="novedades-de-bandas"', false);

        // 1 aviso sin imagen -> se muestra sin animación ni botón Pausar, con respaldo gráfico neutro SRR
        $single = BandNewsBrief::create([
            'artist_name'   => 'Pedro Pérez',
            'headline'      => 'Pedro Pérez presenta su nuevo sencillo «Nombre»',
            'link_url'      => 'https://open.spotify.com/track/123456',
            'link_label'    => BandNewsBrief::LABEL_LISTEN,
            'thumbnail_url' => null,
            'status'        => BandNewsBrief::STATUS_PUBLISHED,
            'published_at'  => now(),
            'expires_at'    => now()->addDays(14),
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('id="novedades-de-bandas"', false)
            ->assertSee('Pedro Pérez presenta su nuevo sencillo «Nombre»')
            ->assertSee('Escuchar')
            ->assertDontSee('band-briefs-track--animate', false);

        // Ruta pública estable del aviso funciona
        $this->get(route('band-news-briefs.show', ['slug' => $single->slug]))
            ->assertOk()
            ->assertSee('Pedro Pérez presenta su nuevo sencillo «Nombre»');

        // >= 2 avisos: activa pista animada lenta + botón accesible Pausar
        BandNewsBrief::create([
            'artist_name'   => 'Luna Eléctrica',
            'headline'      => 'Luna Eléctrica estrena videoclip «Eclipse»',
            'link_url'      => 'https://www.youtube.com/watch?v=abc123',
            'link_label'    => BandNewsBrief::LABEL_VIDEO,
            'thumbnail_url' => null,
            'status'        => BandNewsBrief::STATUS_PUBLISHED,
            'published_at'  => now()->subMinute(),
            'expires_at'    => now()->addDays(14),
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('band-briefs-track--animate', false)
            ->assertSee('Pausar movimiento de novedades de bandas', false);

        // Auditoría de buzones y verificación de programación en console.php
        MarketingMailAccount::create([
            'email'           => 'sevenrockradio@gmail.com',
            'sender_name'     => 'Seven Rock Radio',
            'imap_host'       => 'imap.gmail.com',
            'imap_port'       => 993,
            'imap_encryption' => 'ssl',
            'imap_password'   => 'secret-local-only',
            'smtp_host'       => 'smtp.gmail.com',
            'smtp_port'       => 465,
            'smtp_encryption' => 'ssl',
            'smtp_password'   => 'secret-local-only',
            'is_active'       => true,
        ]);

        $this->artisan('emails:process-external-news --audit')
            ->assertExitCode(0)
            ->expectsOutputToContain('sevenrockradio@gmail.com: CONECTADO')
            ->expectsOutputToContain('press.sevenrockradio@gmail.com: PENDIENTE DE CREDENCIALES');

        $scheduledCommands = collect(app(Schedule::class)->events())->map(fn ($e): string => (string) $e->command)->implode("\n");
        $this->assertStringContainsString('emails:process-external-news', $scheduledCommands);
        $this->assertStringContainsString('emails:process --only-dv1', $scheduledCommands);
    }

    public function test_with_lock_never_reexecutes_on_exception_and_defers_on_lock_timeout_plus_two_workers(): void
    {
        $deduplicator = app(\App\Services\ExternalNewsDeduplicator::class);

        // 1. Excepción dentro del callback: se ejecuta UNA sola vez y propaga sin reintento ciego
        $executions = 0;
        try {
            $deduplicator->withLock('test-lock-exception-' . uniqid(), function () use (&$executions): void {
                $executions++;
                throw new \RuntimeException('Simulated failure inside lock callback');
            });
            $this->fail('Se esperaba RuntimeException propagada.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated failure inside lock callback', $e->getMessage());
        }
        $this->assertSame(1, $executions, 'Nunca debe re-ejecutarse el callback tras una excepción.');

        // 2. Bloqueo ocupado (otro trabajador retiene el cache lock real): callback = 0 ejecuciones, acquired = false
        $busyLockKey = 'test-lock-timeout-' . uniqid();
        $heldLock = Cache::lock($busyLockKey, 30);
        $this->assertTrue($heldLock->get());

        $callsOnTimeout = 0;
        $outcome = $deduplicator->withLock($busyLockKey, function () use (&$callsOnTimeout): string {
            $callsOnTimeout++;

            return 'should-not-run';
        }, 30, 0);

        $heldLock->release();

        $this->assertFalse($outcome['acquired']);
        $this->assertNull($outcome['result']);
        $this->assertSame(0, $callsOnTimeout);

        // 3. Fallo después de crear parcialmente un Post en processIncomingMessage -> rollback atómico, 1 sola ejecución, estado failed
        $settings = $this->prepareBaseSettings(false);
        $pipelineMock = Mockery::mock(EditorialAiPipeline::class);
        $pipelineMock->shouldReceive('process')->once()->andReturn([
            'status'       => 'draft_ready',
            'content_type' => 'musical_news',
            'consistency'  => ['is_consistent' => true, 'discrepancies' => []],
            'stage1_facts' => ['artist_name' => 'Roll Back Band', 'release_title' => 'Crash Song'],
            'draft'        => [
                'title'   => 'Roll Back Band: Crash Song',
                'excerpt' => 'Resumen de prueba',
                'content' => '<p>Cuerpo de noticia suficientemente extenso para probar reversión atómica tras fallo posterior.</p>',
            ],
        ]);
        $this->app->instance(EditorialAiPipeline::class, $pipelineMock);

        $imageMock = Mockery::mock(PostImageResolver::class);
        $imageMock->shouldReceive('resolveForPost')->once()->andReturn(['url' => '/storage/posts/ok.jpg', 'source' => 'attachment']);
        $this->app->instance(PostImageResolver::class, $imageMock);

        $promoPolicyMock = Mockery::mock(\App\Services\PromotionalAutoPublishPolicy::class);
        $promoPolicyMock->shouldReceive('evaluate')->once()->andThrow(new \RuntimeException('DB crash after Post insert'));
        $this->app->instance(\App\Services\PromotionalAutoPublishPolicy::class, $promoPolicyMock);

        $res = app(ExternalNewsIntakeService::class)->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<partial-fail@band.example>',
            'sender_email' => 'band@partialfail.example',
            'sender_name'  => 'Roll Back Band',
            'subject'      => 'Roll Back Band presenta «Crash Song»',
            'body'         => 'Roll Back Band presenta oficialmente su nuevo sencillo «Crash Song» junto con su gira europea de salas y todos los detalles del álbum que verá la luz este año en plataformas digitales oficiales y directos confirmados para España y Latinoamérica: https://open.spotify.com/track/4444444444444444444444',
            'received_at'  => now(),
        ], $settings);

        $this->assertSame('failed', $res['status']);
        $this->assertSame(0, Post::where('slug', 'like', 'roll-back-band%')->count(), 'La transacción parcial debe revertirse.');

        // 4. Concurrencia real con dos procesos PHP independientes compitiendo por el mismo bloqueo compartido en caché de archivo
        $cacheDir = sys_get_temp_dir() . '/srr_lock_test_' . bin2hex(random_bytes(4));
        mkdir($cacheDir, 0777, true);
        $workerScript = base_path('artisan');
        $phpCode = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'file', 'cache.stores.file.path' => $argv[1]]);
$dedup = app(App\Services\ExternalNewsDeduplicator::class);
$out = $dedup->withLock('shared-concurrent-key', function () {
    usleep(350000);
    return 'winner';
}, 30, 0);
echo json_encode(['acquired' => $out['acquired']]);
PHP;
        $tmpScript = $cacheDir . '/worker.php';
        file_put_contents($tmpScript, "<?php\n" . $phpCode);

        $p1 = proc_open([PHP_BINARY, $tmpScript, $cacheDir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1, base_path());
        usleep(80000);
        $p2 = proc_open([PHP_BINARY, $tmpScript, $cacheDir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2, base_path());

        $o1 = stream_get_contents($pipes1[1]);
        $o2 = stream_get_contents($pipes2[1]);
        fclose($pipes1[1]);
        fclose($pipes2[1]);
        proc_close($p1);
        proc_close($p2);

        $r1 = json_decode((string) $o1, true);
        $r2 = json_decode((string) $o2, true);
        @unlink($tmpScript);
        @rmdir($cacheDir);

        $winners = (int) ($r1['acquired'] ?? false) + (int) ($r2['acquired'] ?? false);
        $this->assertSame(1, $winners, 'Exactamente un trabajador real debe adquirir el bloqueo y el segundo debe aplazar.');
    }

    public function test_incremental_cursor_handles_over_25_messages_and_recovers_multi_day_pending_and_embargo(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(false);
        $settings->external_news_brief_daily_limit = 50;
        $settings->save();
        ThemeSetting::clearCache();

        MarketingMailAccount::create([
            'email'           => 'sevenrockradio@gmail.com',
            'sender_name'     => 'Seven Rock Radio',
            'imap_host'       => 'imap.gmail.com',
            'imap_port'       => 993,
            'imap_encryption' => 'ssl',
            'imap_password'   => 'secret',
            'smtp_host'       => 'smtp.gmail.com',
            'smtp_port'       => 465,
            'smtp_encryption' => 'ssl',
            'smtp_password'   => 'secret',
            'is_active'       => true,
        ]);

        // Crear 30 mensajes mockeados con UID 101..130 (en buzón con UIDVALIDITY = 9001) + 2 tras reinicio UIDVALIDITY = 9002
        $makeMsg = static function (int $uid, string $idSuffix, int $minsAgo): object {
            $msg = Mockery::mock(\Webklex\PHPIMAP\Message::class);
            $addr = new \stdClass();
            $addr->mail = "band{$idSuffix}@rockers.example";
            $addr->personal = "Banda Número {$idSuffix}";

            $msg->shouldReceive('getUid')->andReturn($uid);
            $msg->shouldReceive('getMessageId')->andReturn("<uid-{$idSuffix}@rockers.example>");
            $msg->shouldReceive('getSubject')->andReturn("Banda Número {$idSuffix} presenta «Tema {$idSuffix}»");
            $msg->shouldReceive('getHTMLBody')->andReturn("Banda Número {$idSuffix} presenta «Tema {$idSuffix}» en https://open.spotify.com/track/trackid0000000000{$idSuffix}");
            $msg->shouldReceive('getTextBody')->andReturn('');
            $msg->shouldReceive('getFrom')->andReturn(collect([$addr]));
            $msg->shouldReceive('getReplyTo')->andReturn(collect([]));
            $msg->shouldReceive('getFlags')->andReturn(new \Webklex\PHPIMAP\Support\FlagCollection(['Seen']));
            $msg->shouldReceive('getHeader')->andReturn(null);
            $msg->shouldReceive('getInternalDate')->andReturn(now()->subMinutes($minsAgo)->toIso8601String());
            $msg->shouldReceive('getDate')->andReturn(collect([now()->subMinutes($minsAgo)->toIso8601String()]));
            $msg->shouldReceive('getAttachments')->andReturn(new \Webklex\PHPIMAP\Support\AttachmentCollection([]));

            return $msg;
        };

        $batch1 = [];
        for ($i = 1; $i <= 10; $i++) {
            $batch1[] = $makeMsg(100 + $i, (string) $i, 40 - $i);
        }
        $batch2 = [];
        for ($i = 11; $i <= 20; $i++) {
            $batch2[] = $makeMsg(100 + $i, (string) $i, 40 - $i);
        }
        $batch3 = [];
        for ($i = 21; $i <= 30; $i++) {
            $batch3[] = $makeMsg(100 + $i, (string) $i, 40 - $i);
        }
        $resetBatch = [
            $makeMsg(1, 'reset1', 3),
            $makeMsg(2, 'reset2', 2),
        ];

        $currentUidValidity = 9001;
        $requestedUidFilter = null;
        $requestedLimit = null;

        $queryMock = Mockery::mock(\Webklex\PHPIMAP\Query\WhereQuery::class);
        $queryMock->shouldReceive('since')->andReturnUsing(function () use ($queryMock, &$requestedUidFilter, &$requestedLimit) {
            $requestedUidFilter = null;
            $requestedLimit = null;

            return $queryMock;
        });
        $queryMock->shouldReceive('where')->andReturnUsing(function (string $criterion) use ($queryMock, &$requestedUidFilter) {
            $this->assertStringStartsWith('CUSTOM UID ', $criterion);
            $requestedUidFilter = substr($criterion, strlen('CUSTOM UID '));

            return $queryMock;
        });
        $queryMock->shouldReceive('setFetchOrder')->with('asc')->andReturnSelf();
        $queryMock->shouldReceive('limit')->andReturnUsing(function (int $limit, int $page = 1) use ($queryMock, &$requestedLimit) {
            $requestedLimit = $limit;

            return $queryMock;
        });
        $queryMock->shouldReceive('get')->andReturnUsing(function () use (&$currentUidValidity, &$requestedUidFilter, &$requestedLimit, $batch1, $batch2, $batch3, $resetBatch) {
            $this->assertSame(10, $requestedLimit, 'Cada ronda debe acotar la consulta en el servidor IMAP.');
            if ($currentUidValidity === 9002) {
                $this->assertNull($requestedUidFilter, 'Tras cambio de UIDVALIDITY no debe filtrar por UID viejo.');

                return new \Webklex\PHPIMAP\Support\MessageCollection($resetBatch);
            }

            if ($requestedUidFilter === null) {
                return new \Webklex\PHPIMAP\Support\MessageCollection($batch1);
            }
            if ($requestedUidFilter === '111:*') {
                return new \Webklex\PHPIMAP\Support\MessageCollection($batch2);
            }
            if ($requestedUidFilter === '121:*') {
                return new \Webklex\PHPIMAP\Support\MessageCollection($batch3);
            }

            return new \Webklex\PHPIMAP\Support\MessageCollection([]);
        });

        $folderMock = Mockery::mock(\Webklex\PHPIMAP\Folder::class);
        $folderMock->shouldReceive('status')->andReturnUsing(function () use (&$currentUidValidity): array {
            return ['uidvalidity' => $currentUidValidity];
        });
        $folderMock->shouldReceive('query')->andReturn($queryMock);

        $clientMock = Mockery::mock(\Webklex\PHPIMAP\Client::class);
        $clientMock->shouldReceive('connect')->andReturnSelf();
        $clientMock->shouldReceive('getFolder')->with('INBOX')->andReturn($folderMock);

        $cmMock = Mockery::mock(\Webklex\PHPIMAP\ClientManager::class);
        $cmMock->shouldReceive('make')->andReturn($clientMock);
        $this->app->instance(\Webklex\PHPIMAP\ClientManager::class, $cmMock);

        // 1. --dry-run NO debe crear cursores, ingestas, publicaciones ni notificaciones
        $dryRun = app(ExternalNewsIntakeService::class)->pollMailboxes(dryRun: true, batchSize: 10, onlyMailbox: 'sevenrockradio@gmail.com');
        $this->assertCount(10, $dryRun['dry_run_items']);
        $this->assertSame(0, \App\Models\ExternalNewsMailboxCursor::count(), '--dry-run no debe crear cursores en BD.');
        $this->assertSame(0, ExternalNewsIngestion::count(), '--dry-run no debe escribir ingestas.');
        $this->assertSame(0, BandNewsBrief::count(), '--dry-run no debe persistir avisos en BD.');
        $this->assertSame(0, ExternalNewsNotification::count(), '--dry-run no debe escribir notificaciones.');

        // 2. Tres rondas sucesivas realmente incrementales en servidor (10 + 10 + 10 = 30 > 25)
        $r1 = app(ExternalNewsIntakeService::class)->pollMailboxes(dryRun: false, batchSize: 10, onlyMailbox: 'sevenrockradio@gmail.com');
        $this->assertSame(10, $r1['results']['briefs']);
        $cursorRow = \App\Models\ExternalNewsMailboxCursor::where('mailbox', 'sevenrockradio@gmail.com')->firstOrFail();
        $this->assertSame(110, $cursorRow->last_uid);
        $this->assertSame(9001, $cursorRow->uid_validity);

        $r2 = app(ExternalNewsIntakeService::class)->pollMailboxes(dryRun: false, batchSize: 10, onlyMailbox: 'sevenrockradio@gmail.com');
        $this->assertSame(10, $r2['results']['briefs']);
        $this->assertSame(120, $cursorRow->fresh()->last_uid);

        $r3 = app(ExternalNewsIntakeService::class)->pollMailboxes(dryRun: false, batchSize: 10, onlyMailbox: 'sevenrockradio@gmail.com');
        $this->assertSame(10, $r3['results']['briefs']);
        $this->assertSame(130, $cursorRow->fresh()->last_uid);

        // 3. Cambio de UIDVALIDITY (reinicio de UID en servidor) -> reinicia cursor a 0 y no pierde mensajes nuevos (UID 1..2)
        $currentUidValidity = 9002;
        $rReset = app(ExternalNewsIntakeService::class)->pollMailboxes(dryRun: false, batchSize: 10, onlyMailbox: 'sevenrockradio@gmail.com');
        $this->assertSame(2, $rReset['results']['briefs']);
        $this->assertSame(2, $cursorRow->fresh()->last_uid);
        $this->assertSame(9002, $cursorRow->fresh()->uid_validity);

        // Recuperación de pendiente de hace 4 días (deferred_limit) y embargo ya vencido
        $service = app(ExternalNewsIntakeService::class);
        $embargoMsg = [
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<emb-past-4d@band.example>',
            'sender_email' => 'contact@oldband.example',
            'sender_name'  => 'Old Band',
            'subject'      => 'Old Band presenta «Sunrise» [EMBARGO UNTIL ' . now()->subHour()->toDateTimeString() . ']',
            'body'         => 'EMBARGO UNTIL ' . now()->subHour()->toDateTimeString() . '. Old Band presenta «Sunrise»: https://open.spotify.com/track/9191919191919191919191',
            'received_at'  => now()->subMinutes(10),
        ];

        $deferredIng = ExternalNewsIngestion::create([
            'mailbox'        => 'sevenrockradio@gmail.com',
            'message_id'     => 'deferred-4d@band.example',
            'sender_email'   => 'contact@oldband.example',
            'subject'        => 'Pending old release',
            'classification' => 'brief',
            'result_status'  => 'deferred_limit',
            'created_at'     => now()->subDays(4),
            'updated_at'     => now()->subDays(4),
            'details'        => [
                'retry_payload' => [
                    'mailbox'            => 'sevenrockradio@gmail.com',
                    'message_id'         => '<deferred-4d@band.example>',
                    'subject'            => 'Four Days Ago Band presenta «Phoenix»',
                    'body'               => 'Four Days Ago Band presenta «Phoenix» en https://open.spotify.com/track/8282828282828282828282',
                    'sender_email'       => 'band@fourdays.example',
                    'sender_name'        => 'Four Days Ago Band',
                    'received_at'        => now()->subMinutes(5)->toIso8601String(),
                    'is_seen_in_mailbox' => true,
                ],
            ],
        ]);

        // Pre-registrar embargo ya vencido y comprobar que se libera al reintentar
        $futureRes = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<emb-expire-test@band.example>',
            'sender_email' => 'band@embexpire.example',
            'sender_name'  => 'Vault Band',
            'subject'      => 'Vault Band presenta «Vault» [EMBARGO UNTIL ' . now()->addHour()->toDateTimeString() . ']',
            'body'         => 'EMBARGO UNTIL ' . now()->addHour()->toDateTimeString() . '. Vault Band presenta «Vault»: https://open.spotify.com/track/7373737373737373737373',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('held_embargo', $futureRes['status']);

        // Vence el embargo -> actualizar timestamp en aviso breve e ingesta y liberar vía retryPendingIngestions()
        $embIngestion = ExternalNewsIngestion::find($futureRes['ingestion_id']);
        $expiredIso = now()->subMinute()->toIso8601String();
        if ($embIngestion->band_news_brief_id) {
            $embBrief = BandNewsBrief::find($embIngestion->band_news_brief_id);
            if ($embBrief) {
                $briefMeta = $embBrief->meta ?? [];
                $briefMeta['embargo_until'] = $expiredIso;
                $embBrief->update(['meta' => $briefMeta]);
            }
        }
        $details = $embIngestion->details;
        $details['embargo_until'] = $expiredIso;
        $details['retry_payload']['subject'] = 'Vault Band presenta «Vault»';
        $details['retry_payload']['body'] = 'Vault Band presenta «Vault» ya liberado en https://open.spotify.com/track/7373737373737373737373';
        $embIngestion->update(['details' => $details]);

        $recovery = $service->retryPendingIngestions($settings);
        $this->assertSame(2, $recovery['resolved']);
        $this->assertSame('published_brief', $deferredIng->fresh()->result_status);
        $this->assertSame('published_brief', $embIngestion->fresh()->result_status);
    }

    public function test_generic_urls_do_not_falsely_deduplicate_and_untrusted_first_time_band_without_specific_evidence_is_held(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(false);
        $this->artisan('editorial:setup-promotional-autopublish', ['--apply' => true])->assertExitCode(0);
        $service = app(ExternalNewsIntakeService::class);
        $dedup = app(\App\Services\ExternalNewsDeduplicator::class);

        // Dos anuncios distintos de una misma banda compartiendo perfil genérico de Spotify / web raíz -> NO son duplicados
        $fp1 = $dedup->computeFingerprints(
            subject: 'Ravenclaw presenta «Nightfall»',
            cleanText: 'Ravenclaw estrena sencillo «Nightfall».',
            primaryUrl: 'https://open.spotify.com/artist/6qqNVTkY8uBg9cP3Jd7DAH',
            bandName: 'Ravenclaw',
            releaseTitle: 'Nightfall'
        );
        $this->assertNull($fp1['canonical_url']);

        $first = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<gen-1@band.example>',
            'sender_email' => 'info@inverse.fi',
            'sender_name'  => 'Ravenclaw',
            'subject'      => 'Ravenclaw presenta «Nightfall»',
            'body'         => 'Ravenclaw presenta «Nightfall» disponible hoy en su perfil https://open.spotify.com/artist/6qqNVTkY8uBg9cP3Jd7DAH',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('published_brief', $first['status']);

        $second = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<gen-2@band.example>',
            'sender_email' => 'info@inverse.fi',
            'sender_name'  => 'Ravenclaw',
            'subject'      => 'Ravenclaw anuncia concierto en Barcelona',
            'body'         => 'Ravenclaw anuncia su nueva fecha en Barcelona con enlace a https://open.spotify.com/artist/6qqNVTkY8uBg9cP3Jd7DAH',
            'received_at'  => now()->addMinutes(2),
        ], $settings);
        $this->assertSame('published_brief', $second['status']);
        $this->assertSame(2, BandNewsBrief::count());

        // Remitente nuevo con texto largo (>300 chars) pero SIN enlace verificable específico -> RETENIDO (longitud no acredita identidad)
        $longFakeBand = $service->processIncomingMessage([
            'mailbox'      => 'press.sevenrockradio@gmail.com',
            'message_id'   => '<long-no-link@unknown.example>',
            'sender_email' => 'alguien@randomdomain.example',
            'sender_name'  => 'Banda Sin Enlaces',
            'subject'      => 'Banda Sin Enlaces publica nuevo disco «Shadow»',
            'body'         => str_repeat('Nuestra banda Banda Sin Enlaces ha trabajado intensamente en este nuevo álbum de heavy rock llamado Shadow con grandes invitados internacionales y sonido potente para toda España y Latinoamérica. ', 3),
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('held_review', $longFakeBand['status']);

        // Fuente existente suspendida o con auto_publish_allowed=false -> también retiene avisos breves
        $suspendedSource = EmailSenderSource::create([
            'name'                 => 'Agencia Suspendida',
            'slug'                 => 'agencia-suspendida',
            'organization_type'    => 'agency',
            'authorized_emails'    => ['press@suspended.example'],
            'status'               => 'suspended',
            'auto_publish_allowed' => false,
        ]);
        $suspendedBrief = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<susp-brief@suspended.example>',
            'sender_email' => $suspendedSource->authorized_emails[0],
            'sender_name'  => 'Banda Test',
            'subject'      => 'Banda Test presenta «Locked»',
            'body'         => 'Banda Test presenta «Locked» en https://open.spotify.com/track/6464646464646464646464',
            'received_at'  => now(),
        ], $settings);
        $this->assertSame('held_review', $suspendedBrief['status']);
    }

    public function test_imap_internaldate_timezones_and_reply_to_verification_with_test_mode_and_retries(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(true);
        // Fecha de inicio: 18:00 Europe/Madrid (= 17:00 UTC en diciembre)
        $settings->external_news_intake_started_at = \Illuminate\Support\Carbon::parse('2026-12-04 18:00:00', 'Europe/Madrid');
        $settings->save();

        $service = app(ExternalNewsIntakeService::class);

        // 1. mapImapMessage sin INTERNALDATE ni cabecera Received NO debe usar now(), debe quedar como received_at = null y retenerse
        $mockMsgNoDate = Mockery::mock();
        $addr = new \stdClass();
        $addr->mail = 'info@inverse.fi';
        $addr->personal = 'Inverse Records';
        $mockMsgNoDate->shouldReceive('getUid')->andReturn(901);
        $mockMsgNoDate->shouldReceive('getMessageId')->andReturn('<nodate@inverse.fi>');
        $mockMsgNoDate->shouldReceive('getSubject')->andReturn('NoDate Band lanza «Old Track»');
        $mockMsgNoDate->shouldReceive('getHTMLBody')->andReturn('NoDate Band estrena «Old Track»');
        $mockMsgNoDate->shouldReceive('getTextBody')->andReturn('');
        $mockMsgNoDate->shouldReceive('getFrom')->andReturn(collect([$addr]));
        $mockMsgNoDate->shouldReceive('getReplyTo')->andReturn(collect([]));
        $mockMsgNoDate->shouldReceive('getFlags')->andReturn(collect([]));
        $mockMsgNoDate->shouldReceive('getInternalDate')->andReturn(null);
        $mockMsgNoDate->shouldReceive('getDate')->andReturn(collect(['Thu, 01 Jan 2024 10:00:00 +0000']));

        $mapped = $service->mapImapMessage('sevenrockradio@gmail.com', $mockMsgNoDate);
        $this->assertNull($mapped['received_at']);
        $noDateOutcome = $service->processIncomingMessage($mapped, $settings);
        $this->assertSame('held_review', $noDateOutcome['status']);

        // 2. Correo con INTERNALDATE 11:30 America/Caracas (-04:00 => 15:30 UTC) es ANTERIOR a 17:00 UTC (18:00 Europe/Madrid)
        $tzHistorical = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<tz-caracas@inverse.fi>',
            'sender_email' => 'info@inverse.fi',
            'subject'      => 'TZ Band presenta «Early»',
            'body'         => 'TZ Band presenta «Early» en https://open.spotify.com/track/1212121212121212121212',
            'received_at'  => '2026-12-04T11:30:00-04:00',
        ], $settings);
        $this->assertSame('skipped_historical', $tzHistorical['status']);

        // 3. Validación de Reply-To no verificado + fallback al remitente no autenticado -> retiene SOLO notificación sin bloquear aviso
        $notifier = app(ExternalNewsPublicationNotifier::class);
        $brief = BandNewsBrief::create([
            'artist_name'  => 'Silver Ghost',
            'headline'     => 'Silver Ghost estrena «Silver»',
            'link_url'     => 'https://open.spotify.com/track/3131313131313131313131',
            'link_label'   => BandNewsBrief::LABEL_LISTEN,
            'status'       => BandNewsBrief::STATUS_PUBLISHED,
            'published_at' => now(),
            'expires_at'   => now()->addDays(14),
            'sender_email' => 'random@gmail.com',
        ]);

        $replyHold = $notifier->notifyIfPublished($brief, [
            'sender_email'     => 'random@gmail.com',
            'reply_to_email'   => 'stranger@othercompany.example',
            'is_authenticated' => false,
        ]);
        $this->assertFalse($replyHold['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_SKIPPED_UNVERIFIED_REPLY_TO, $replyHold['status']);
        $this->assertTrue($brief->fresh()->isPubliclyVisible(), 'La retención del aviso por correo no debe despublicar la pieza.');

        // 4. Envío de prueba dirigido a José registra sent_test (sin marcar como sent para la agencia) + stale sending -> requires_review
        $settings->external_news_notification_test_recipient = 'jose.pruebas@sevenrockradio.com';
        $settings->save();
        ThemeSetting::clearCache();

        $testRes = $notifier->notifyIfPublished($brief, [
            'sender_email'     => 'press@silverghost.com',
            'reply_to_email'   => 'editor@silverghost.com', // mismo dominio corporativo verificado
            'is_authenticated' => true,
        ]);
        $this->assertSame(ExternalNewsNotification::STATUS_SENT_TEST, $testRes['status']);
        $testNotif = ExternalNewsNotification::findOrFail($testRes['notification_id']);
        $this->assertNull($testNotif->sent_at);

        // Simular estado 'sending' abandonado > 15 min -> debe pasar a requires_review en vez de reenviar
        $stale = ExternalNewsNotification::create([
            'publishable_type' => BandNewsBrief::class,
            'publishable_id'   => $brief->id,
            'recipient_email'  => 'stale@silverghost.com',
            'recipient_type'   => 'band',
            'public_url'       => $brief->public_url,
            'status'           => ExternalNewsNotification::STATUS_SENDING,
            'attempts'         => 1,
        ]);
        \Illuminate\Support\Facades\DB::table('external_news_notifications')
            ->where('id', $stale->id)
            ->update(['updated_at' => now()->subMinutes(20)]);

        $retrySummary = $notifier->retryPendingOrStaleNotifications();
        $this->assertSame(1, $retrySummary['stale_marked_review']);
        $this->assertSame(ExternalNewsNotification::STATUS_REQUIRES_REVIEW, $stale->fresh()->status);
    }

    public function test_publication_confirmation_email_copy_deduplication_held_and_failure_handling(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(true);

        $agency = EmailSenderSource::create([
            'name'                 => 'Blood Blast PR',
            'slug'                 => 'blood-blast-pr',
            'organization_type'    => 'agency',
            'authorized_emails'    => ['laura@bloodblast.example'],
            'status'               => 'authorized',
            'auto_publish_allowed' => true,
        ]);

        $body = str_repeat(
            'La banda Black Thunder anuncia oficialmente el lanzamiento de su nuevo sencillo Stormbreaker con detalles de producción y enlace oficial en plataformas digitales. Para prensa escribir a fake-in-body@unverified-body.example. ',
            3
        ) . 'https://open.spotify.com/track/4cOdK2wGLETKBW3PvgPWqT';

        $this->mockSafeArticlePipeline('Black Thunder', 'Stormbreaker');
        $imageMock = Mockery::mock(PostImageResolver::class);
        $imageMock->shouldReceive('resolveForPost')->andReturn(['url' => '/storage/posts/black-thunder.jpg', 'source' => 'attachment']);
        $this->app->instance(PostImageResolver::class, $imageMock);

        $service = app(ExternalNewsIntakeService::class);

        // 1. Misma noticia llega a los DOS buzones -> 1 Post publicado + 1 único correo al remitente verificado
        $first = $service->processIncomingMessage([
            'mailbox'      => 'press.sevenrockradio@gmail.com',
            'message_id'   => '<bt-1@bloodblast.example>',
            'sender_email' => 'laura@bloodblast.example',
            'sender_name'  => 'Laura Gómez',
            'subject'      => 'Black Thunder anuncia Stormbreaker',
            'body'         => $body,
            'received_at'  => now(),
        ], $settings);

        $second = $service->processIncomingMessage([
            'mailbox'      => 'sevenrockradio@gmail.com',
            'message_id'   => '<bt-2@bloodblast.example>',
            'sender_email' => 'laura@bloodblast.example',
            'sender_name'  => 'Laura Gómez',
            'subject'      => 'FWD: Black Thunder lanza Stormbreaker',
            'body'         => $body,
            'received_at'  => now()->addMinutes(2),
        ], $settings);

        $this->assertSame('published_post', $first['status']);
        $this->assertSame('duplicate', $second['status']);
        $this->assertSame(1, Post::count());
        $this->assertSame(1, ExternalNewsNotification::count());

        $publishedPost = Post::findOrFail($first['post_id']);

        Mail::assertSent(ExternalNewsPublishedMail::class, 1);
        Mail::assertSent(ExternalNewsPublishedMail::class, function (ExternalNewsPublishedMail $mail) use ($publishedPost): bool {
            $rendered = $mail->render();

            return $mail->hasTo('laura@bloodblast.example')
                && ! $mail->hasTo('fake-in-body@unverified-body.example')
                && $mail->greeting === 'Hola, Laura Gómez:'
                && $mail->bodyLine === 'La noticia de Black Thunder sobre «Stormbreaker» ya está publicada en Seven Rock Radio.'
                && $mail->readShareLine === 'Puedes leerla y compartirla aquí:'
                && $mail->publicUrl === $publishedPost->url
                && str_contains($rendered, $publishedPost->url)
                && str_contains($rendered, 'Equipo editorial de Seven Rock Radio')
                && ! str_contains(mb_strtolower($rendered), 'en antena')
                && ! str_contains(mb_strtolower($rendered), 'código')
                && $mail->promoInviteBlock === null;
        });

        // Repetición sobre el mismo Post no reenvía ni crea duplicados
        $notifier = app(ExternalNewsPublicationNotifier::class);
        $repeat = $notifier->notifyIfPublished($publishedPost, [
            'sender_email' => 'otra-persona@bloodblast.example',
            'source'       => $agency,
        ]);
        $this->assertFalse($repeat['sent']);
        $this->assertSame('already_notified', $repeat['status']);
        Mail::assertSent(ExternalNewsPublishedMail::class, 1);

        // 2. Comprobar adaptación natural de vista previa (agencia sin contacto, banda, persona y fallback)
        $agencyTeamPreview = $notifier->previewMessage($publishedPost, [
            'sender_email' => 'press@bloodblast.example',
            'band_name'    => 'Black Thunder',
            'topic'        => 'Stormbreaker',
            'source'       => $agency,
        ]);
        $this->assertSame('Hola, equipo de Blood Blast PR:', $agencyTeamPreview['greeting']);
        $this->assertStringContainsString('vuestro trabajo', $agencyTeamPreview['closing_line']);

        $personPreview = $notifier->previewMessage($publishedPost, [
            'sender_email' => 'carlos@rocker.example',
            'contact_name' => 'Carlos Ruiz',
            'band_name'    => 'Black Thunder',
            'topic'        => 'Stormbreaker',
        ]);
        $this->assertSame('Hola, Carlos Ruiz:', $personPreview['greeting']);
        $this->assertStringContainsString('tus novedades', $personPreview['closing_line']);

        $fallbackPreview = $notifier->previewMessage($publishedPost, []);
        $this->assertSame('Hola:', $fallbackPreview['greeting']);

        // 3. No envía avisos por borradores, noticias retenidas, programadas a futuro ni descartadas
        $draftPost = Post::create([
            'title'        => 'Borrador Externo',
            'slug'         => 'borrador-externo',
            'content'      => '<p>Contenido de borrador.</p>',
            'status'       => 'draft',
            'is_published' => false,
            'author_email' => 'agencia@draft.example',
        ]);
        $heldPost = Post::create([
            'title'         => 'Retenido Externo',
            'slug'          => 'retenido-externo',
            'content'       => '<p>Contenido retenido.</p>',
            'status'        => 'draft',
            'is_published'  => false,
            'author_email'  => 'agencia@held.example',
        ]);
        $scheduledPost = Post::create([
            'title'        => 'Programado Futuro',
            'slug'         => 'programado-futuro',
            'content'      => '<p>Contenido futuro.</p>',
            'status'       => 'published',
            'is_published' => true,
            'published_at' => now()->addDay(),
            'author_email' => 'agencia@future.example',
        ]);
        $heldBrief = BandNewsBrief::create([
            'artist_name'  => 'Held Band',
            'headline'     => 'Held Band retenido',
            'link_url'     => 'https://open.spotify.com/track/5555555555555555555555',
            'link_label'   => BandNewsBrief::LABEL_LISTEN,
            'status'       => BandNewsBrief::STATUS_HELD,
            'sender_email' => 'band@heldbrief.example',
        ]);

        foreach ([$draftPost, $heldPost, $scheduledPost, $heldBrief] as $nonPublic) {
            $res = $notifier->notifyIfPublished($nonPublic, ['sender_email' => 'agencia@ejemplo.example']);
            $this->assertFalse($res['sent']);
            $this->assertSame('not_published', $res['status']);
        }
        Mail::assertSent(ExternalNewsPublishedMail::class, 1);

        // 4. Fallo de envío SMTP registra 'failed' y deja intacta la publicación real
        $publishedPostForFail = Post::create([
            'title'        => 'Black Thunder estrena Thunderstruck II',
            'slug'         => 'black-thunder-estrena-thunderstruck-ii',
            'content'      => '<p>Contenido publicado correctamente.</p>',
            'status'       => 'published',
            'is_published' => true,
            'published_at' => now()->subMinute(),
            'author_email' => 'band@thunder.example',
        ]);

        $pendingMailMock = Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $pendingMailMock->shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('SMTP 550 Mailbox unavailable'));
        Mail::shouldReceive('to')
            ->once()
            ->with('band@thunder.example')
            ->andReturn($pendingMailMock);

        $failRes = $notifier->notifyIfPublished($publishedPostForFail, [
            'sender_email' => 'band@thunder.example',
            'band_name'    => 'Thunder',
            'topic'        => 'Thunderstruck II',
        ]);

        $this->assertFalse($failRes['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_FAILED, $failRes['status']);
        $failedRow = ExternalNewsNotification::findOrFail($failRes['notification_id']);
        $this->assertSame(ExternalNewsNotification::STATUS_FAILED, $failedRow->status);
        $this->assertStringContainsString('SMTP 550 Mailbox unavailable', (string) $failedRow->failure_reason);
        $this->assertTrue($publishedPostForFail->fresh()->is_published);
    }

    public function test_invalid_test_recipient_blocks_fallback_sent_test_never_duplicates_or_leaks_and_unreachable_url_stays_pending(): void
    {
        Mail::fake();
        $settings = $this->prepareBaseSettings(true);

        $notifier = app(ExternalNewsPublicationNotifier::class);

        $post1 = Post::create([
            'title'          => 'Iron Wolf presenta Steel Dawn',
            'slug'           => 'iron-wolf-steel-dawn',
            'content'        => '<p>Noticia publicada de Iron Wolf.</p>',
            'status'         => 'published',
            'is_published'   => true,
            'published_at'   => now()->subMinutes(5),
            'author_email'   => 'laura@ironagency.example',
            'source_subject' => 'Iron Wolf presenta Steel Dawn',
        ]);

        // 1a. Destinatario de prueba con formato inválido -> bloqueado sin caer al contacto real de la agencia
        $settings->external_news_notification_test_recipient = 'destinatario-invalido';
        $settings->save();
        ThemeSetting::clearCache();

        $invalid1 = $notifier->notifyIfPublished($post1, [
            'sender_email' => 'laura@ironagency.example',
            'band_name'    => 'Iron Wolf',
            'topic'        => 'Steel Dawn',
        ]);
        $this->assertFalse($invalid1['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_SKIPPED_INVALID_TEST_RECIPIENT, $invalid1['status']);
        $this->assertStringContainsString('Destinatario de prueba inválido', (string) $invalid1['reason']);
        Mail::assertNothingSent();

        // 1b. Destinatario de prueba noreply bloqueado -> también bloquea sin caer a la agencia
        $settings->external_news_notification_test_recipient = 'noreply@prueba.example';
        $settings->save();
        ThemeSetting::clearCache();

        $invalid2 = $notifier->notifyIfPublished($post1, [
            'sender_email' => 'laura@ironagency.example',
            'band_name'    => 'Iron Wolf',
            'topic'        => 'Steel Dawn',
        ]);
        $this->assertFalse($invalid2['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_SKIPPED_INVALID_TEST_RECIPIENT, $invalid2['status']);
        Mail::assertNothingSent();

        // 2. Envío controlado a prog.sevenrockradio@gmail.com -> marca sent_test, no duplica al repetir y no se convierte en envío a agencia al limpiar el test recipient
        $settings->external_news_notification_test_recipient = 'prog.sevenrockradio@gmail.com';
        $settings->save();
        ThemeSetting::clearCache();

        $firstTest = $notifier->notifyIfPublished($post1, [
            'sender_email' => 'laura@ironagency.example',
            'contact_name' => 'Laura Gómez',
            'band_name'    => 'Iron Wolf',
            'topic'        => 'Steel Dawn',
        ]);
        $this->assertTrue($firstTest['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_SENT_TEST, $firstTest['status']);
        Mail::assertSent(ExternalNewsPublishedMail::class, 1);
        Mail::assertSent(ExternalNewsPublishedMail::class, fn (ExternalNewsPublishedMail $m) => $m->hasTo('prog.sevenrockradio@gmail.com'));

        $testRow = ExternalNewsNotification::findOrFail($firstTest['notification_id']);
        $this->assertNull($testRow->sent_at);

        // Repetir el proceso en modo prueba -> NO reenvía duplicado a prog.sevenrockradio@gmail.com
        $repeatTest = $notifier->notifyIfPublished($post1, [
            'sender_email' => 'laura@ironagency.example',
            'contact_name' => 'Laura Gómez',
            'band_name'    => 'Iron Wolf',
            'topic'        => 'Steel Dawn',
        ]);
        $this->assertFalse($repeatTest['sent']);
        $this->assertSame('already_notified_test', $repeatTest['status']);
        Mail::assertSent(ExternalNewsPublishedMail::class, 1);

        // Activar envíos reales (quitando test_recipient) y repetir -> NO convierte el sent_test previo en envío real a la agencia
        $settings->external_news_notification_test_recipient = null;
        $settings->save();
        ThemeSetting::clearCache();

        $afterActivation = $notifier->notifyIfPublished($post1, [
            'sender_email' => 'laura@ironagency.example',
            'contact_name' => 'Laura Gómez',
            'band_name'    => 'Iron Wolf',
            'topic'        => 'Steel Dawn',
        ]);
        $this->assertFalse($afterActivation['sent']);
        $this->assertSame('already_notified_test', $afterActivation['status']);
        $this->assertSame(ExternalNewsNotification::STATUS_SENT_TEST, $testRow->fresh()->status);
        $this->assertNull($testRow->fresh()->sent_at);
        Mail::assertSent(ExternalNewsPublishedMail::class, 1);
        Mail::assertNotSent(ExternalNewsPublishedMail::class, fn (ExternalNewsPublishedMail $m) => $m->hasTo('laura@ironagency.example'));

        // 3. Comprobación HTTP real del enlace público (503 + timeout -> pending y conserva publicación; luego 200 -> reintento envía)
        config(['services.external_news.verify_public_url_http' => true]);

        $post2 = Post::create([
            'title'          => 'Chrome Riders lanza Midnight Highway',
            'slug'           => 'chrome-riders-midnight-highway',
            'content'        => '<p>Noticia publicada de Chrome Riders.</p>',
            'status'         => 'published',
            'is_published'   => true,
            'published_at'   => now()->subMinutes(3),
            'author_email'   => 'press@chromeriders.example',
            'source_subject' => 'Chrome Riders lanza Midnight Highway',
        ]);

        $probeAttempt = 0;
        \Illuminate\Support\Facades\Http::fake(function () use (&$probeAttempt) {
            $probeAttempt++;
            if ($probeAttempt === 1) {
                return \Illuminate\Support\Facades\Http::response('Service Unavailable', 503);
            }
            if ($probeAttempt === 2) {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 4000 ms');
            }

            return \Illuminate\Support\Facades\Http::response('<html>OK</html>', 200);
        });

        $probe503 = $notifier->notifyIfPublished($post2, [
            'sender_email' => 'press@chromeriders.example',
            'band_name'    => 'Chrome Riders',
            'topic'        => 'Midnight Highway',
        ]);
        $this->assertFalse($probe503['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_PENDING, $probe503['status']);
        $this->assertStringContainsString('HTTP 503', (string) $probe503['reason']);
        $this->assertTrue($post2->fresh()->is_published, 'La publicación se conserva aunque falle la verificación HTTP del enlace.');
        Mail::assertSent(ExternalNewsPublishedMail::class, 1);

        // Simular timeout de red en comprobación de URL -> sigue pending sin enviar correo (intento #2 del callback)

        $probeTimeout = $notifier->notifyIfPublished($post2, [
            'sender_email' => 'press@chromeriders.example',
            'band_name'    => 'Chrome Riders',
            'topic'        => 'Midnight Highway',
        ]);
        $this->assertFalse($probeTimeout['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_PENDING, $probeTimeout['status']);
        $this->assertSame(2, ExternalNewsNotification::findOrFail($probe503['notification_id'])->attempts);
        Mail::assertSent(ExternalNewsPublishedMail::class, 1);

        // Cuando la página pública vuelve a responder 200 (intento #3), retryPendingOrStaleNotifications() envía la confirmación pendiente
        $retryPending = $notifier->retryPendingOrStaleNotifications();
        $this->assertSame(3, $probeAttempt);
        $this->assertSame(1, $retryPending['retried']);
        $this->assertSame(1, $retryPending['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_SENT, ExternalNewsNotification::findOrFail($probe503['notification_id'])->status);
        Mail::assertSent(ExternalNewsPublishedMail::class, 2);
        Mail::assertSent(ExternalNewsPublishedMail::class, fn (ExternalNewsPublishedMail $m) => $m->hasTo('press@chromeriders.example'));
    }

    public function test_invalid_test_recipient_never_overwrites_protected_statuses_and_prevents_resend_after_fix(): void
    {
        Mail::fake();
        config(['services.external_news.verify_public_url_http' => false]);
        $settings = $this->prepareBaseSettings(true);
        $notifier = app(ExternalNewsPublicationNotifier::class);

        // Secuencia A: envío real confirmado (sent) -> test_recipient inválido -> configuración corregida -> CERO reenvíos
        $sentPost = Post::create([
            'title'          => 'Steel Falcon estrena Horizon',
            'slug'           => 'steel-falcon-horizon',
            'content'        => '<p>Noticia real publicada de Steel Falcon.</p>',
            'status'         => 'published',
            'is_published'   => true,
            'published_at'   => now()->subMinutes(10),
            'author_email'   => 'agency@steelfalcon.example',
            'source_subject' => 'Steel Falcon estrena Horizon',
        ]);

        $sentRes = $notifier->notifyIfPublished($sentPost, [
            'sender_email' => 'agency@steelfalcon.example',
            'band_name'    => 'Steel Falcon',
            'topic'        => 'Horizon',
        ]);
        $this->assertTrue($sentRes['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_SENT, $sentRes['status']);
        $sentNotif = ExternalNewsNotification::findOrFail($sentRes['notification_id']);
        $originalSentAt = $sentNotif->sent_at;
        $this->assertNotNull($originalSentAt);
        Mail::assertSent(ExternalNewsPublishedMail::class, 1);

        // Configurar destinatario de prueba inválido después del envío real
        $settings->external_news_notification_test_recipient = 'destinatario-invalido';
        $settings->save();
        ThemeSetting::clearCache();

        $duringInvalid = $notifier->notifyIfPublished($sentPost, [
            'sender_email' => 'agency@steelfalcon.example',
            'band_name'    => 'Steel Falcon',
            'topic'        => 'Horizon',
        ]);
        $this->assertFalse($duringInvalid['sent']);
        $this->assertSame('already_notified', $duringInvalid['status']);
        $this->assertStringContainsString('Destinatario de prueba inválido', (string) $duringInvalid['reason']);
        $this->assertSame(ExternalNewsNotification::STATUS_SENT, $sentNotif->fresh()->status);
        $this->assertSame($originalSentAt->getTimestamp(), $sentNotif->fresh()->sent_at?->getTimestamp());
        $this->assertNull($sentNotif->fresh()->failure_reason);

        // Corregir configuración (real = null y después prueba = prog.sevenrockradio@gmail.com) -> ningún reenvío
        $settings->external_news_notification_test_recipient = null;
        $settings->save();
        ThemeSetting::clearCache();
        $afterFixReal = $notifier->notifyIfPublished($sentPost, ['sender_email' => 'agency@steelfalcon.example']);
        $this->assertFalse($afterFixReal['sent']);
        $this->assertSame('already_notified', $afterFixReal['status']);

        $settings->external_news_notification_test_recipient = 'prog.sevenrockradio@gmail.com';
        $settings->save();
        ThemeSetting::clearCache();
        $afterFixTest = $notifier->notifyIfPublished($sentPost, ['sender_email' => 'agency@steelfalcon.example']);
        $this->assertFalse($afterFixTest['sent']);
        $this->assertSame('already_notified', $afterFixTest['status']);
        Mail::assertSent(ExternalNewsPublishedMail::class, 1);

        // Secuencia B: envío de prueba (sent_test) -> test_recipient inválido -> configuración corregida -> CERO reenvíos
        $testPost = Post::create([
            'title'          => 'Neon Viper anuncia Night Drive',
            'slug'           => 'neon-viper-night-drive',
            'content'        => '<p>Noticia de prueba para Neon Viper.</p>',
            'status'         => 'published',
            'is_published'   => true,
            'published_at'   => now()->subMinutes(8),
            'author_email'   => 'agency@neonviper.example',
            'source_subject' => 'Neon Viper anuncia Night Drive',
        ]);

        $sentTestRes = $notifier->notifyIfPublished($testPost, [
            'sender_email' => 'agency@neonviper.example',
            'band_name'    => 'Neon Viper',
            'topic'        => 'Night Drive',
        ]);
        $this->assertTrue($sentTestRes['sent']);
        $this->assertSame(ExternalNewsNotification::STATUS_SENT_TEST, $sentTestRes['status']);
        $testNotif = ExternalNewsNotification::findOrFail($sentTestRes['notification_id']);
        $originalTestReason = $testNotif->failure_reason;
        $this->assertNull($testNotif->sent_at);
        Mail::assertSent(ExternalNewsPublishedMail::class, 2);

        $settings->external_news_notification_test_recipient = 'noreply@bad-test.example';
        $settings->save();
        ThemeSetting::clearCache();

        $testDuringInvalid = $notifier->notifyIfPublished($testPost, ['sender_email' => 'agency@neonviper.example']);
        $this->assertFalse($testDuringInvalid['sent']);
        $this->assertSame('already_notified_test', $testDuringInvalid['status']);
        $this->assertStringContainsString('Destinatario de prueba bloqueado', (string) $testDuringInvalid['reason']);
        $this->assertSame(ExternalNewsNotification::STATUS_SENT_TEST, $testNotif->fresh()->status);
        $this->assertNull($testNotif->fresh()->sent_at);
        $this->assertSame($originalTestReason, $testNotif->fresh()->failure_reason);

        // Corregir a prog.sevenrockradio@gmail.com y luego a producción (null) -> nunca reenvía ni a pruebas ni a la agencia
        $settings->external_news_notification_test_recipient = 'prog.sevenrockradio@gmail.com';
        $settings->save();
        ThemeSetting::clearCache();
        $this->assertSame('already_notified_test', $notifier->notifyIfPublished($testPost, ['sender_email' => 'agency@neonviper.example'])['status']);

        $settings->external_news_notification_test_recipient = null;
        $settings->save();
        ThemeSetting::clearCache();
        $this->assertSame('already_notified_test', $notifier->notifyIfPublished($testPost, ['sender_email' => 'agency@neonviper.example'])['status']);
        Mail::assertSent(ExternalNewsPublishedMail::class, 2);

        // Secuencia C: sending y requires_review tampoco pueden ser sobrescritos por test_recipient inválido
        $settings->external_news_notification_test_recipient = 'invalido@@test';
        $settings->save();
        ThemeSetting::clearCache();

        foreach ([ExternalNewsNotification::STATUS_SENDING, ExternalNewsNotification::STATUS_REQUIRES_REVIEW] as $idx => $protectedStatus) {
            $p = Post::create([
                'title'          => "Protected Band {$idx}",
                'slug'           => "protected-band-{$idx}",
                'content'        => '<p>Contenido protegido.</p>',
                'status'         => 'published',
                'is_published'   => true,
                'published_at'   => now()->subMinutes(5),
                'author_email'   => "press{$idx}@protected.example",
                'source_subject' => "Protected Band {$idx}",
            ]);

            $notif = ExternalNewsNotification::create([
                'publishable_type' => Post::class,
                'publishable_id'   => $p->id,
                'recipient_email'  => "press{$idx}@protected.example",
                'recipient_type'   => 'agency',
                'public_url'       => $p->url,
                'status'           => $protectedStatus,
                'attempts'         => 1,
            ]);

            $res = $notifier->notifyIfPublished($p, ['sender_email' => "press{$idx}@protected.example"]);
            $this->assertFalse($res['sent']);
            $this->assertSame('already_notified', $res['status']);
            $this->assertSame($protectedStatus, $notif->fresh()->status);
        }

        Mail::assertSent(ExternalNewsPublishedMail::class, 2);
    }
}

