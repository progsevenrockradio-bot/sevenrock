<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MasterProgram;
use App\Models\RadioProgram;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PodcastDownloadExpirationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function preparePublishedEpisode(array $overrides = []): array
    {
        Storage::fake('r2');
        $capturedExpirations = [];
        Storage::disk('r2')->buildTemporaryUrlsUsing(
            function (string $path, $expiration, array $options = []) use (&$capturedExpirations): string {
                $capturedExpirations[] = $expiration;

                return 'https://r2-signed.example.test/' . ltrim($path, '/') . '?exp=' . $expiration->getTimestamp();
            }
        );

        $master = MasterProgram::factory()->create([
            'nombre'         => 'ELY ROCK',
            'storage_folder' => 'ely-rock',
            'activo'         => true,
        ]);

        $path = 'programas_procesados/ely-rock/480.- ELY ROCK.mp3';
        Storage::disk('r2')->put($path, "ID3\x03\x00\x00\x00\x00\x00\x21" . str_repeat("\x00", 128));

        $firstPub = CarbonImmutable::parse('2026-12-04 12:00:00', 'UTC');
        $episode = RadioProgram::query()->create(array_merge([
            'master_program_id'          => $master->id,
            'numero_episodio'            => 480,
            'titulo_programa'            => $master->nombre,
            'conductor'                  => 'Ely Rock',
            'live_title'                 => 'Ely Rock #480 Especial',
            'dia_transmision'            => 'VIERNES',
            'hora_inicio'                => '18:00:00',
            'hora_fin'                   => '20:00:00',
            'fecha_emision'              => '2026-12-04',
            'editorial_status'           => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_version'          => 1,
            'editorial_approved_version' => 1,
            'editorial_approved_at'      => $firstPub,
            'first_published_at'         => $firstPub,
            'download_expires_at'        => $firstPub->addDays(7),
            'allow_public_download'      => true,
            'archivo_mp3'                => $path,
            'archivo_mp3_disk'           => 'r2',
            'delivery_metadata'          => ['r2_verified' => true],
        ], $overrides));

        return [$master, $episode, &$capturedExpirations];
    }

    public function test_download_allowed_just_before_expiry_and_capped_to_remaining_time(): void
    {
        Storage::fake('r2');
        $capturedExpiry = null;
        Storage::disk('r2')->buildTemporaryUrlsUsing(
            function (string $path, $expiration) use (&$capturedExpiry): string {
                $capturedExpiry = $expiration;

                return 'https://r2-signed.example.test/' . ltrim($path, '/') . '?exp=' . $expiration->getTimestamp();
            }
        );

        $master = MasterProgram::factory()->create([
            'nombre'         => 'ELY ROCK',
            'storage_folder' => 'ely-rock',
            'activo'         => true,
        ]);

        $path = 'programas_procesados/ely-rock/480.- ELY ROCK.mp3';
        Storage::disk('r2')->put($path, "ID3\x03\x00\x00\x00\x00\x00\x21" . str_repeat("\x00", 128));

        $firstPub = CarbonImmutable::parse('2026-12-04 12:00:00', config('app.timezone', 'Europe/Madrid'));
        $expiresAt = $firstPub->addDays(7); // 2026-12-11 12:00:00 Europe/Madrid

        RadioProgram::query()->create([
            'master_program_id'          => $master->id,
            'numero_episodio'            => 480,
            'titulo_programa'            => $master->nombre,
            'conductor'                  => 'Ely Rock',
            'live_title'                 => 'Ely Rock #480 Especial',
            'dia_transmision'            => 'VIERNES',
            'hora_inicio'                => '18:00:00',
            'hora_fin'                   => '20:00:00',
            'fecha_emision'              => '2026-12-04',
            'editorial_status'           => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_version'          => 1,
            'editorial_approved_version' => 1,
            'editorial_approved_at'      => $firstPub,
            'first_published_at'         => $firstPub,
            'download_expires_at'        => $expiresAt,
            'allow_public_download'      => true,
            'archivo_mp3'                => $path,
            'archivo_mp3_disk'           => 'r2',
            'delivery_metadata'          => ['r2_verified' => true],
        ]);

        // 120 segundos antes del vencimiento (menos de los 10 minutos habituales)
        $justBefore = $expiresAt->subSeconds(120);
        Carbon::setTestNow($justBefore);
        CarbonImmutable::setTestNow($justBefore);

        $this->get('/podcasts/ely-rock/480')
            ->assertOk()
            ->assertSee('Copiar enlace')
            ->assertSee('Descargar MP3')
            ->assertSee('Disponible para descarga hasta el');

        $resp = $this->get('/podcasts/ely-rock/480/descargar');
        $resp->assertRedirect();
        $this->assertNotNull($capturedExpiry);
        // La URL firmada NUNCA supera download_expires_at
        $this->assertLessThanOrEqual($expiresAt->getTimestamp(), $capturedExpiry->getTimestamp());

        // En el instante exacto del vencimiento (incluso consultando con otra zona horaria equivalente) -> BLOQUEADO
        Carbon::setTestNow($expiresAt->setTimezone('America/Caracas'));
        CarbonImmutable::setTestNow($expiresAt->setTimezone('America/Caracas'));

        $this->get('/podcasts/ely-rock/480')
            ->assertOk()
            ->assertSee('Copiar enlace')
            ->assertSee('El plazo de descarga de este episodio ha finalizado')
            ->assertDontSee('Descargar MP3');

        // Solicitud directa bloqueada en servidor aunque intenten pasar parámetros extra
        $this->get('/podcasts/ely-rock/480/descargar?extend=1&allow_public_download=1')
            ->assertForbidden();
    }

    public function test_edits_bot_resends_or_new_versions_do_not_reset_download_deadline_and_shows_newer_episode(): void
    {
        Storage::fake('r2');
        config(['filesystems.disks.r2.url' => 'https://cdn.example.test']);

        $firstPub = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC');
        Carbon::setTestNow($firstPub);
        CarbonImmutable::setTestNow($firstPub);

        $master = MasterProgram::factory()->create([
            'nombre'         => 'ROCK MACHINE',
            'storage_folder' => 'rock-machine',
            'activo'         => true,
        ]);

        $v1 = RadioProgram::query()->create([
            'master_program_id'          => $master->id,
            'numero_episodio'            => 10,
            'titulo_programa'            => $master->nombre,
            'conductor'                  => 'Rock Machine',
            'live_title'                 => 'Rock Machine #10',
            'dia_transmision'            => 'LUNES',
            'hora_inicio'                => '20:00:00',
            'hora_fin'                   => '22:00:00',
            'fecha_emision'              => '2026-12-01',
            'editorial_status'           => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_version'          => 1,
            'editorial_approved_version' => 1,
            'archivo_mp3'                => 'programas_procesados/rock-machine/010.- ROCK MACHINE.mp3',
            'archivo_mp3_disk'           => 'r2',
            'allow_public_download'      => true,
            'delivery_metadata'          => ['r2_verified' => true],
        ]);
        $this->assertTrue($v1->ensureInitialDownloadWindow());

        // Avanzamos 5 días: una segunda versión v2 heredará la fecha inicial del episodio #10 sin reiniciar los 7 días
        Carbon::setTestNow($firstPub->addDays(5));
        CarbonImmutable::setTestNow($firstPub->addDays(5));
        $v2 = RadioProgram::query()->create([
            'master_program_id'          => $master->id,
            'numero_episodio'            => 10,
            'titulo_programa'            => $master->nombre,
            'conductor'                  => 'Rock Machine',
            'live_title'                 => 'Rock Machine #10 (Editado)',
            'dia_transmision'            => 'LUNES',
            'hora_inicio'                => '20:00:00',
            'hora_fin'                   => '22:00:00',
            'fecha_emision'              => '2026-12-01',
            'editorial_status'           => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_version'          => 2,
            'editorial_approved_version' => 2,
            'archivo_mp3'                => 'programas_procesados/rock-machine/010.- ROCK MACHINE v2.mp3',
            'archivo_mp3_disk'           => 'r2',
            'allow_public_download'      => true,
            'delivery_metadata'          => ['r2_verified' => true],
        ]);
        $v2->ensureInitialDownloadWindow();
        $this->assertSame($v1->first_published_at->getTimestamp(), $v2->fresh()->first_published_at->getTimestamp());
        $this->assertSame($v1->download_expires_at->getTimestamp(), $v2->fresh()->download_expires_at->getTimestamp());

        // Publicar episodio más reciente (#11)
        $ep11 = RadioProgram::query()->create([
            'master_program_id'          => $master->id,
            'numero_episodio'            => 11,
            'titulo_programa'            => $master->nombre,
            'conductor'                  => 'Rock Machine',
            'live_title'                 => 'Rock Machine #11',
            'dia_transmision'            => 'LUNES',
            'hora_inicio'                => '20:00:00',
            'hora_fin'                   => '22:00:00',
            'fecha_emision'              => '2026-12-08',
            'editorial_status'           => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_version'          => 1,
            'editorial_approved_version' => 1,
            'archivo_mp3'                => 'programas_procesados/rock-machine/011.- ROCK MACHINE.mp3',
            'archivo_mp3_disk'           => 'r2',
            'delivery_metadata'          => ['r2_verified' => true],
        ]);

        // A los 7 días + 1 minuto desde $firstPub: caduca el #10, sigue abriendo ficha con audio y ofrece enlace al #11
        Carbon::setTestNow($firstPub->addDays(7)->addMinute());
        CarbonImmutable::setTestNow($firstPub->addDays(7)->addMinute());
        $this->get('/podcasts/rock-machine/10')
            ->assertOk()
            ->assertSee('Rock Machine #10 (Editado)')
            ->assertSee('El plazo de descarga de este episodio ha finalizado')
            ->assertSee('/podcasts/rock-machine/11')
            ->assertSee('<audio controls', false);

        // Ambos controles (allow_public_download y caducidad) son independientes
        $v2->forceFill(['allow_public_download' => false])->save();
        $this->assertFalse($v2->fresh()->isPublicDownloadAllowed());
        $this->get('/podcasts/rock-machine/10/descargar')->assertForbidden();
    }

    public function test_historical_episodes_without_expiry_remain_untouched_and_audit_command_lists_them(): void
    {
        $master = MasterProgram::factory()->create([
            'nombre'         => 'HISTORIA ROCK',
            'storage_folder' => 'historia-rock',
            'activo'         => true,
        ]);

        $historical = RadioProgram::query()->create([
            'master_program_id'          => $master->id,
            'numero_episodio'            => 5,
            'titulo_programa'            => $master->nombre,
            'conductor'                  => 'Historia Rock',
            'live_title'                 => 'Episodio Histórico #5',
            'dia_transmision'            => 'DOMINGO',
            'hora_inicio'                => '19:00:00',
            'hora_fin'                   => '21:00:00',
            'fecha_emision'              => '2026-11-01',
            'editorial_status'           => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_approved_at'      => now()->subDays(20),
            'allow_public_download'      => true,
            'archivo_mp3'                => 'programas_procesados/historia-rock/005.- HISTORIA ROCK.mp3',
            'archivo_mp3_disk'           => 'r2',
            'delivery_metadata'          => ['r2_verified' => true],
        ]);

        $this->assertNull($historical->first_published_at);
        $this->assertNull($historical->download_expires_at);
        $this->assertFalse($historical->isDownloadExpired());

        $this->artisan('podcast:audit-download-expiration')
            ->assertExitCode(0)
            ->expectsOutputToContain('Episodio Histórico #5');
    }

    public function test_concurrent_episode_versions_share_initial_deadline_independently_of_telegram_failure(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'https://api.telegram.org/*' => \Illuminate\Support\Facades\Http::response(['ok' => false], 500),
        ]);
        config(['services.external_programs.telegram_bot_token' => 'test-bot-token']);

        $user = \App\Models\User::factory()->create(['is_conductor' => true]);
        \App\Models\ProducerTelegramLink::create([
            'user_id'               => $user->id,
            'telegram_chat_id'      => '444555666',
            'notifications_enabled' => true,
            'linked_at'             => now(),
        ]);

        $master = MasterProgram::factory()->create([
            'nombre'         => 'THUNDER ZONE',
            'storage_folder' => 'thunder-zone',
            'activo'         => true,
        ]);

        $initialTime = CarbonImmutable::parse('2026-12-02 15:00:00', config('app.timezone', 'Europe/Madrid'));
        Carbon::setTestNow($initialTime);
        CarbonImmutable::setTestNow($initialTime);

        $epA = RadioProgram::query()->create([
            'master_program_id'          => $master->id,
            'submitted_by_user_id'       => $user->id,
            'numero_episodio'            => 33,
            'titulo_programa'            => $master->nombre,
            'conductor'                  => 'Thunder Zone',
            'live_title'                 => 'Thunder Zone #33 v1',
            'dia_transmision'            => 'MIERCOLES',
            'hora_inicio'                => '21:00:00',
            'hora_fin'                   => '23:00:00',
            'fecha_emision'              => '2026-12-02',
            'editorial_status'           => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_version'          => 1,
            'editorial_approved_version' => 1,
            'archivo_mp3'                => 'programas_procesados/thunder-zone/033.- THUNDER ZONE.mp3',
            'archivo_mp3_disk'           => 'r2',
            'allow_public_download'      => true,
            'delivery_metadata'          => ['r2_verified' => true],
        ]);

        $epB = RadioProgram::query()->create([
            'master_program_id'          => $master->id,
            'submitted_by_user_id'       => $user->id,
            'numero_episodio'            => 33,
            'titulo_programa'            => $master->nombre,
            'conductor'                  => 'Thunder Zone',
            'live_title'                 => 'Thunder Zone #33 v2',
            'dia_transmision'            => 'MIERCOLES',
            'hora_inicio'                => '21:00:00',
            'hora_fin'                   => '23:00:00',
            'fecha_emision'              => '2026-12-02',
            'editorial_status'           => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_version'          => 2,
            'editorial_approved_version' => 2,
            'archivo_mp3'                => 'programas_procesados/thunder-zone/033.- THUNDER ZONE v2.mp3',
            'archivo_mp3_disk'           => 'r2',
            'allow_public_download'      => true,
            'delivery_metadata'          => ['r2_verified' => true],
        ]);

        $this->assertTrue($epA->ensureInitialDownloadWindow());

        // Avanzar 4 días y fallar el aviso de Telegram: ni el fallo de Telegram ni la v2 alteran el plazo inicial
        Carbon::setTestNow($initialTime->addDays(4));
        CarbonImmutable::setTestNow($initialTime->addDays(4));

        $tgRes = app(\App\Services\ProducerTelegramNotificationService::class)
            ->notifyTransition($epB, \App\Models\ProducerTelegramNotification::EVENT_EPISODE_PUBLISHED);
        $this->assertFalse($tgRes['sent']);

        $epB->ensureInitialDownloadWindow();
        $this->assertSame($epA->first_published_at->getTimestamp(), $epB->fresh()->first_published_at->getTimestamp());
        $this->assertSame($epA->download_expires_at->getTimestamp(), $epB->fresh()->download_expires_at->getTimestamp());
    }
}

