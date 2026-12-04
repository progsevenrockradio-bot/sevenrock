<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MasterProgram;
use App\Models\ProducerTelegramLink;
use App\Models\ProducerTelegramLinkToken;
use App\Models\ProducerTelegramNotification;
use App\Models\RadioProgram;
use App\Models\User;
use App\Services\ProducerTelegramNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProducerTelegramNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function createConductorWithProgram(): array
    {
        $user = User::factory()->create([
            'is_conductor' => true,
        ]);

        $master = MasterProgram::factory()->create([
            'nombre'         => 'Noche de Rock',
            'storage_folder' => 'noche-de-rock',
            'activo'         => true,
        ]);

        $master->conductors()->attach($user->id, [
            'is_active'     => true,
            'authorized_at' => now(),
        ]);

        return [$user, $master];
    }

    public function test_producer_can_generate_single_use_expiring_link_connect_toggle_and_unlink_via_bot(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 101]], 200)]);
        config([
            'services.external_programs.telegram_bot_token'      => 'test-bot-token',
            'services.external_programs.telegram_webhook_secret' => '',
        ]);

        [$user] = $this->createConductorWithProgram();
        $otherUser = User::factory()->create(['is_conductor' => true]);

        // 1. Sin vincular: botón visible y ninguna preferencia alterada automáticamente
        $this->actingAs($user)
            ->get(route('conductor.episodes.index'))
            ->assertOk()
            ->assertSee('Conectar Telegram');

        $this->assertNull(ProducerTelegramLink::where('user_id', $user->id)->first());

        // 2. Generar token único de 15 minutos desde sesión autenticada
        $service = app(ProducerTelegramNotificationService::class);
        $issued = $service->createSingleUseLinkToken($user);
        $this->assertStringContainsString('https://t.me/SevenRock_Bot?start=link_' . $issued['token'], $issued['deep_link']);

        $webhookPayload = [
            'update_id' => 1001,
            'message'   => [
                'chat' => ['id' => 987654321, 'type' => 'private'],
                'from' => ['id' => 987654321, 'username' => 'rockproducer'],
                'text' => '/start link_' . $issued['token'],
            ],
        ];

        // 2b. Sin secreto configurado en servidor -> 503
        $this->postJson('/api/telegram/webhook', $webhookPayload)->assertStatus(503);

        // 2c. Con secreto configurado: solicitudes sin cabecera o con secreto incorrecto -> 401 sin consumir token
        config(['services.external_programs.telegram_webhook_secret' => 'wh-secret-independent-0123456789']);
        $this->postJson('/api/telegram/webhook', $webhookPayload)->assertStatus(401);
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'secreto-falso'])
            ->postJson('/api/telegram/webhook', $webhookPayload)
            ->assertStatus(401);
        $this->assertNull(ProducerTelegramLink::where('user_id', $user->id)->first());

        // 2d. Intento desde un grupo / supergrupo -> rechazado y NO consume el token
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'wh-secret-independent-0123456789'])
            ->postJson('/api/telegram/webhook', [
                'update_id' => 1002,
                'message'   => [
                    'chat' => ['id' => -100999888, 'type' => 'supergroup'],
                    'from' => ['id' => 987654321, 'username' => 'rockproducer'],
                    'text' => '/start link_' . $issued['token'],
                ],
            ])->assertOk()->assertJson(['status' => 'ignored_non_private']);
        $this->assertNull(ProducerTelegramLink::where('user_id', $user->id)->first());

        // 2e. Discrepancia remitente vs chat privado -> rechazado sin consumir token
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'wh-secret-independent-0123456789'])
            ->postJson('/api/telegram/webhook', [
                'update_id' => 1003,
                'message'   => [
                    'chat' => ['id' => 987654321, 'type' => 'private'],
                    'from' => ['id' => 555444333, 'username' => 'impostor'],
                    'text' => '/start link_' . $issued['token'],
                ],
            ])->assertOk()->assertJson(['status' => 'ignored_non_private']);

        // 3. El webhook privado válido con secreto correcto completa la vinculación exactamente una vez
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'wh-secret-independent-0123456789'])
            ->postJson('/api/telegram/webhook', $webhookPayload)
            ->assertOk()
            ->assertJson(['status' => 'ok']);

        $link = ProducerTelegramLink::where('user_id', $user->id)->firstOrFail();
        $this->assertTrue($link->isLinked());
        $this->assertSame('987654321', $link->telegram_chat_id);
        $this->assertSame('rockproducer', $link->telegram_username);
        $this->assertTrue($link->notifications_enabled);

        // 3b. Otra cuenta intenta apropiarse de chat_id ya vinculado -> NO desvincula silenciosamente a la cuenta original
        $otherIssued = $service->createSingleUseLinkToken($otherUser);
        $conflictAttempt = $service->completeLinkFromWebhook($otherIssued['token'], '987654321', 'rockproducer', '987654321', 'private');
        $this->assertFalse($conflictAttempt['ok']);
        $this->assertSame('chat_already_linked', $conflictAttempt['reason']);
        $this->assertTrue($link->fresh()->isLinked());
        $this->assertSame('987654321', $link->fresh()->telegram_chat_id);
        $this->assertNull(ProducerTelegramLink::where('user_id', $otherUser->id)->first());

        // Reintento del mismo código (de un solo uso) debe rechazarse
        $secondAttempt = $service->completeLinkFromWebhook($issued['token'], '111222333', 'attacker', '111222333', 'private');
        $this->assertFalse($secondAttempt['ok']);
        $this->assertSame('987654321', $link->fresh()->telegram_chat_id);

        // Token caducado tampoco puede vincular
        $expiredIssued = $service->createSingleUseLinkToken($user);
        ProducerTelegramLinkToken::query()->where('user_id', $user->id)->update(['expires_at' => now()->subMinute()]);
        $expiredAttempt = $service->completeLinkFromWebhook($expiredIssued['token'], '555666777', 'late', '555666777', 'private');
        $this->assertFalse($expiredAttempt['ok']);

        // 4. Desactivar avisos y desvincular desde portal del conductor
        $this->actingAs($user)
            ->post(route('conductor.episodes.telegram.toggle'), ['enabled' => '0'])
            ->assertRedirect(route('conductor.episodes.index'));
        $this->assertFalse($link->fresh()->notifications_enabled);

        $this->actingAs($user)
            ->post(route('conductor.episodes.telegram.unlink'))
            ->assertRedirect(route('conductor.episodes.index'));
        $this->assertFalse($link->fresh()->isLinked());
    }

    public function test_confirmed_transitions_notify_once_with_public_sevenrock_link_and_never_leak_r2_or_radioboss(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 700]], 200)]);
        config(['services.external_programs.telegram_bot_token' => 'test-bot-token']);

        [$user, $master] = $this->createConductorWithProgram();

        ProducerTelegramLink::create([
            'user_id'               => $user->id,
            'telegram_chat_id'      => '777888999',
            'notifications_enabled' => true,
            'linked_at'             => now(),
        ]);

        $episode = RadioProgram::create([
            'master_program_id'          => $master->id,
            'submitted_by_user_id'       => $user->id,
            'numero_episodio'            => 12,
            'titulo_programa'            => $master->nombre,
            'conductor'                  => 'Noche de Rock',
            'live_title'                 => 'Especial Hard Rock 12',
            'dia_transmision'            => 'VIERNES',
            'hora_inicio'                => '20:00:00',
            'hora_fin'                   => '22:00:00',
            'fecha_emision'              => now()->addDays(2)->toDateString(),
            'editorial_status'           => RadioProgram::EDITORIAL_STATUS_PENDING,
            'editorial_version'          => 1,
            'archivo_mp3'                => 'podcast-inbox/noche-de-rock/raw.mp3',
            'archivo_mp3_disk'           => 'r2',
            'schedule_inclusion_status'  => 'not_scheduled',
        ]);

        $service = app(ProducerTelegramNotificationService::class);

        // No debe enviar 'final_audio_ready', 'episode_published' ni 'radioboss_included' antes de confirmarse
        $this->assertFalse($service->notifyTransition($episode, ProducerTelegramNotification::EVENT_FINAL_AUDIO_READY)['sent']);
        $this->assertFalse($service->notifyTransition($episode, ProducerTelegramNotification::EVENT_EPISODE_PUBLISHED)['sent']);
        $this->assertFalse($service->notifyTransition($episode, ProducerTelegramNotification::EVENT_RADIOBOSS_INCLUDED)['sent']);

        // Transición 1: Entrega recibida (no menciona emisión ni RadioBOSS)
        $res1 = $service->notifyTransition($episode, ProducerTelegramNotification::EVENT_DELIVERY_RECEIVED);
        $this->assertTrue($res1['sent']);
        // Repetición idempotente no envía dos veces
        $this->assertFalse($service->notifyTransition($episode, ProducerTelegramNotification::EVENT_DELIVERY_RECEIVED)['sent']);

        // Transición 2: Audio definitivo preparado en R2
        $episode->forceFill([
            'archivo_mp3'       => 'programas_procesados/noche-de-rock/012.- NOCHE DE ROCK.mp3',
            'archivo_mp3_disk'  => 'r2',
            'delivery_metadata' => ['r2_verified' => true],
        ])->save();

        $res2 = $service->notifyTransition($episode, ProducerTelegramNotification::EVENT_FINAL_AUDIO_READY);
        $this->assertTrue($res2['sent']);

        // Transición 3: Episodio publicado -> debe incluir "Ver y compartir mi programa" apuntando a sevenrockradio.com
        $episode->forceFill([
            'editorial_status'  => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_approved_at' => now(),
        ])->save();

        $res3 = $service->notifyTransition($episode, ProducerTelegramNotification::EVENT_EPISODE_PUBLISHED);
        $this->assertTrue($res3['sent']);

        // Transición 4: Inclusión real en RadioBOSS
        $episode->forceFill(['schedule_inclusion_status' => 'scheduled_verified'])->save();
        $res4 = $service->notifyTransition($episode, ProducerTelegramNotification::EVENT_RADIOBOSS_INCLUDED);
        $this->assertTrue($res4['sent']);

        $sentBodies = collect(Http::recorded())->map(fn ($pair) => $pair[0]->data());

        // Verificar que entrega_recibida y final_audio_ready no anunciaron RadioBOSS ni emisión
        $msgReceived = $sentBodies->first(fn ($d) => str_contains((string) ($d['text'] ?? ''), 'Entrega recibida'));
        $this->assertNotNull($msgReceived);
        $this->assertStringNotContainsString('RadioBOSS', $msgReceived['text']);

        $msgPublished = $sentBodies->first(fn ($d) => str_contains((string) ($d['text'] ?? ''), 'Episodio publicado'));
        $this->assertNotNull($msgPublished);
        $this->assertStringContainsString('Ver y compartir mi programa', $msgPublished['text']);
        $this->assertStringContainsString('https://sevenrockradio.com/podcasts/noche-de-rock/12', $msgPublished['text']);
        $this->assertStringNotContainsString('r2.cloudflarestorage', $msgPublished['text']);
        $this->assertStringNotContainsString('podcast-inbox', $msgPublished['text']);

        $this->assertSame(4, ProducerTelegramNotification::where('radio_program_id', $episode->id)->where('status', 'sent')->count());
    }

    public function test_telegram_webhook_command_info_reads_status_and_enforces_independent_secret(): void
    {
        config([
            'services.external_programs.telegram_bot_token'      => '123456:fake-bot-token',
            'services.external_programs.telegram_webhook_secret' => '123456:fake-bot-token',
        ]);

        Http::fake([
            'https://api.telegram.org/bot*/getWebhookInfo' => Http::response([
                'ok'     => true,
                'result' => [
                    'url'                  => '',
                    'pending_update_count' => 2,
                ],
            ], 200),
            'https://api.telegram.org/bot*/setWebhook' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        // --info consulta getWebhookInfo sin modificar ni borrar pendientes
        $this->artisan('telegram:webhook', ['--info' => true])
            ->assertExitCode(0)
            ->expectsOutputToContain('Modo activo: sin webhook (compatible con getUpdates)')
            ->expectsOutputToContain('Actualizaciones pendientes: 2');

        // Rechaza configurar webhook si TELEGRAM_WEBHOOK_SECRET coincide con el token del bot
        $this->artisan('telegram:webhook')->assertExitCode(1);

        // Con secreto independiente registra webhook con secret_token
        config(['services.external_programs.telegram_webhook_secret' => 'independent-webhook-secret-9999']);
        $this->artisan('telegram:webhook')->assertExitCode(0);
    }

    public function test_notify_transition_handles_real_two_process_concurrency_api_rejection_network_uncertainty_and_retry(): void
    {
        // 1. Concurrencia real con 2 procesos PHP independientes sobre SQLite compartido + cache file
        $tmpDir = sys_get_temp_dir() . '/srr_tg_conc_' . bin2hex(random_bytes(4));
        $cacheDir = $tmpDir . '/cache';
        $dbFile = $tmpDir . '/conc.sqlite';
        $callsFile = $tmpDir . '/api_calls.log';
        mkdir($cacheDir, 0777, true);
        touch($dbFile);

        $setupCode = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $argv[1],
    'cache.default' => 'file',
    'cache.stores.file.path' => $argv[2],
]);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);

$user = App\Models\User::factory()->create(['is_conductor' => true]);
$master = App\Models\MasterProgram::factory()->create([
    'nombre' => 'Conc Rock',
    'storage_folder' => 'conc-rock',
    'activo' => true,
]);
App\Models\ProducerTelegramLink::create([
    'user_id' => $user->id,
    'telegram_chat_id' => '999000111',
    'notifications_enabled' => true,
    'linked_at' => now(),
]);
$ep = App\Models\RadioProgram::create([
    'master_program_id' => $master->id,
    'submitted_by_user_id' => $user->id,
    'numero_episodio' => 77,
    'titulo_programa' => $master->nombre,
    'conductor' => 'Conc Rock',
    'live_title' => 'Conc Rock 77',
    'dia_transmision' => 'VIERNES',
    'hora_inicio' => '20:00:00',
    'hora_fin' => '22:00:00',
    'fecha_emision' => now()->addDay()->toDateString(),
    'editorial_status' => App\Models\RadioProgram::EDITORIAL_STATUS_PENDING,
    'editorial_version' => 1,
    'archivo_mp3' => 'podcast-inbox/conc-rock/raw.mp3',
    'archivo_mp3_disk' => 'r2',
]);
echo $ep->id;
PHP;
        $setupScript = $tmpDir . '/setup.php';
        file_put_contents($setupScript, "<?php\n" . $setupCode);
        $epId = (int) trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($setupScript) . ' ' . escapeshellarg($dbFile) . ' ' . escapeshellarg($cacheDir)));
        $this->assertGreaterThan(0, $epId);

        $workerCode = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $argv[1],
    'cache.default' => 'file',
    'cache.stores.file.path' => $argv[2],
    'services.external_programs.telegram_bot_token' => 'conc-bot-token',
]);
Illuminate\Support\Facades\DB::purge('sqlite');
$callsFile = $argv[4];
Illuminate\Support\Facades\Http::fake([
    'https://api.telegram.org/*' => function () use ($callsFile) {
        usleep(250000);
        file_put_contents($callsFile, "1\n", FILE_APPEND | LOCK_EX);
        return Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => ['message_id' => 888]], 200);
    },
]);
$ep = App\Models\RadioProgram::findOrFail((int) $argv[3]);
$res = app(App\Services\ProducerTelegramNotificationService::class)
    ->notifyTransition($ep, App\Models\ProducerTelegramNotification::EVENT_DELIVERY_RECEIVED);
echo json_encode($res);
PHP;
        $workerScript = $tmpDir . '/worker.php';
        file_put_contents($workerScript, "<?php\n" . $workerCode);

        $p1 = proc_open([PHP_BINARY, $workerScript, $dbFile, $cacheDir, (string) $epId, $callsFile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1, base_path());
        usleep(60000);
        $p2 = proc_open([PHP_BINARY, $workerScript, $dbFile, $cacheDir, (string) $epId, $callsFile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2, base_path());

        $out1 = json_decode((string) stream_get_contents($pipes1[1]), true);
        $out2 = json_decode((string) stream_get_contents($pipes2[1]), true);
        fclose($pipes1[1]);
        fclose($pipes2[1]);
        fclose($pipes1[2]);
        fclose($pipes2[2]);
        proc_close($p1);
        proc_close($p2);

        $apiCalls = file_exists($callsFile) ? count(file($callsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0;
        @unlink($setupScript);
        @unlink($workerScript);
        @unlink($callsFile);
        @unlink($dbFile);
        foreach (glob($cacheDir . '/*/*/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($cacheDir);
        @rmdir($tmpDir);

        $sentCount = (int) ($out1['sent'] ?? false) + (int) ($out2['sent'] ?? false);
        $this->assertSame(1, $sentCount, 'Solo un trabajador concurrente debe enviar el aviso.');
        $this->assertSame(1, $apiCalls, 'Telegram solo debe recibir una llamada API bajo concurrencia real.');

        // 2. Comprobar resultado de API ok=false (incluso con HTTP 200), recuperación por reintento y manejo de desconexión/incertidumbre
        config(['services.external_programs.telegram_bot_token' => 'test-bot-token']);
        [$user, $master] = $this->createConductorWithProgram();
        ProducerTelegramLink::create([
            'user_id'               => $user->id,
            'telegram_chat_id'      => '333444555',
            'notifications_enabled' => true,
            'linked_at'             => now(),
        ]);

        $episode = RadioProgram::create([
            'master_program_id'    => $master->id,
            'submitted_by_user_id' => $user->id,
            'numero_episodio'      => 20,
            'titulo_programa'      => $master->nombre,
            'conductor'            => 'Noche de Rock',
            'live_title'           => 'Noche de Rock 20',
            'dia_transmision'      => 'VIERNES',
            'hora_inicio'          => '20:00:00',
            'hora_fin'             => '22:00:00',
            'fecha_emision'        => now()->addDays(2)->toDateString(),
            'editorial_status'     => RadioProgram::EDITORIAL_STATUS_PENDING,
            'editorial_version'    => 1,
            'archivo_mp3'          => 'programas_procesados/noche-de-rock/020.- NOCHE DE ROCK.mp3',
            'archivo_mp3_disk'     => 'r2',
            'delivery_metadata'    => ['r2_verified' => true],
        ]);

        // HTTP 200 con {"ok":false} -> NO debe marcarse enviado, queda en 'failed' con detalle para reintento
        Http::fake([
            'https://api.telegram.org/*' => Http::sequence()
                ->push(['ok' => false, 'description' => 'Forbidden: bot was blocked by the user'], 200)
                ->push(['ok' => true, 'result' => ['message_id' => 555]], 200),
        ]);

        $service = app(ProducerTelegramNotificationService::class);
        $rejected = $service->notifyTransition($episode, ProducerTelegramNotification::EVENT_DELIVERY_RECEIVED);
        $this->assertFalse($rejected['sent']);
        $this->assertSame('telegram_rejected', $rejected['reason']);

        $row = ProducerTelegramNotification::where('radio_program_id', $episode->id)
            ->where('event_type', ProducerTelegramNotification::EVENT_DELIVERY_RECEIVED)
            ->firstOrFail();
        $this->assertSame(ProducerTelegramNotification::STATUS_FAILED, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertStringContainsString('Forbidden', (string) $row->error_message);

        // Reintento controlado recupera el fallo cuando Telegram responde ok=true
        $retryRes = $service->retryFailedNotifications();
        $this->assertSame(1, $retryRes['retried']);
        $this->assertSame(1, $retryRes['sent']);
        $this->assertSame(ProducerTelegramNotification::STATUS_SENT, $row->fresh()->status);
        $this->assertSame(2, $row->fresh()->attempts);
        $this->assertSame('555', $row->fresh()->telegram_message_id);

        // Excepción de conexión/timeout tras enviar -> queda en requires_review y no se reintenta a ciegas
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
        });

        $uncertain = $service->notifyTransition($episode, ProducerTelegramNotification::EVENT_FINAL_AUDIO_READY);
        $this->assertFalse($uncertain['sent']);
        $this->assertSame('exception_requires_review', $uncertain['reason']);

        $uncertainRow = ProducerTelegramNotification::where('radio_program_id', $episode->id)
            ->where('event_type', ProducerTelegramNotification::EVENT_FINAL_AUDIO_READY)
            ->firstOrFail();
        $this->assertSame(ProducerTelegramNotification::STATUS_REQUIRES_REVIEW, $uncertainRow->status);

        // Stale 'sending' (>15 min) pasa a requires_review durante retryFailedNotifications()
        $stale = ProducerTelegramNotification::create([
            'radio_program_id' => $episode->id,
            'user_id'          => $user->id,
            'event_type'       => ProducerTelegramNotification::EVENT_RADIOBOSS_INCLUDED,
            'status'           => ProducerTelegramNotification::STATUS_SENDING,
            'attempts'         => 1,
        ]);
        \Illuminate\Support\Facades\DB::table('producer_telegram_notifications')
            ->where('id', $stale->id)
            ->update(['updated_at' => now()->subMinutes(20)]);

        $staleRetry = $service->retryFailedNotifications();
        $this->assertSame(1, $staleRetry['stale_marked_review']);
        $this->assertSame(0, $staleRetry['retried']);
        $this->assertSame(ProducerTelegramNotification::STATUS_REQUIRES_REVIEW, $stale->fresh()->status);
    }
}

