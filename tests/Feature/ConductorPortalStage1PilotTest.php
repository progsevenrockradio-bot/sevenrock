<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessMp3Job;
use App\Models\ConductorUploadAuthorization;
use App\Models\ExternalProgramSetting;
use App\Models\MasterProgram;
use App\Models\MasterProgramEmision;
use App\Models\RadioProgram;
use App\Models\User;
use App\Services\FileUploadService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class ConductorPortalStage1PilotTest extends TestCase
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
            'app.timezone' => 'America/Caracas',
            'services.external_programs.telegram_bot_token' => 'test-bot-token',
            'services.external_programs.telegram_chat_id' => '123456789',
        ]);
    }

    public function test_pilot_access_isolation_next_emission_date_and_kill_switch(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 10, 0, 0, 'America/Caracas')); // Domingo

        $admin = User::factory()->create(['is_admin' => true]);
        $pilot = User::factory()->create(['is_conductor' => true, 'email' => 'pilot@example.test']);

        $polucion = MasterProgram::factory()->create([
            'nombre' => 'POLUCION',
            'dia_transmision' => 'JUEVES',
            'hora_transmision' => '18:00:00',
            'timezone' => 'America/Caracas',
            'editorial_mode' => MasterProgram::EDITORIAL_MODE_MANDATORY,
            'activo' => true,
        ]);
        MasterProgramEmision::query()->create([
            'master_program_id' => $polucion->id,
            'tipo' => 'normal',
            'dia_semana' => 'JUEVES',
            'hora_inicio' => '18:00:00',
            'duracion_minutos' => 120,
            'activo' => true,
        ]);

        $otherProgram = MasterProgram::factory()->create([
            'nombre' => 'Otro Programa',
            'activo' => true,
        ]);

        $polucion->authorizeConductor($pilot, $admin->id);

        // 1. Acceso solo a Polución, sugerencia de próxima emisión (jueves 2026-12-03, NO domingo hoy), sin crear episodios
        $this->actingAs($pilot)
            ->get(route('conductor.episodes.create', $polucion))
            ->assertOk()
            ->assertSee('POLUCION')
            ->assertSee('value="2026-12-03"', false)
            ->assertDontSee('Otro Programa');

        $this->assertSame(0, RadioProgram::count());

        // 2. Acceso denegado a programa no autorizado
        $this->actingAs($pilot)
            ->get(route('conductor.episodes.create', $otherProgram))
            ->assertForbidden();

        // 3. Kill-switch administrativo desactiva el portal sin afectar admin
        ExternalProgramSetting::setValue('conductor_portal_enabled', '0');

        $this->actingAs($pilot)
            ->get(route('conductor.episodes.index'))
            ->assertStatus(503);

        $this->actingAs($admin)
            ->get(route('admin.podcast-uploads.index'))
            ->assertOk();

        Carbon::setTestNow();
    }

    public function test_draft_vs_review_r2_presign_single_telegram_alert_and_idempotency(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 10, 0, 0, 'America/Caracas'));
        Bus::fake();
        Mail::fake();
        Storage::fake('r2');
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $mockFileUpload = $this->createMock(FileUploadService::class);
        $mockFileUpload->method('isR2Configured')->willReturn(true);
        $this->app->instance(FileUploadService::class, $mockFileUpload);

        $admin = User::factory()->create(['is_admin' => true, 'email' => 'admin@example.test']);
        $pilot = User::factory()->create(['is_conductor' => true, 'name' => 'Jose Piloto', 'email' => 'pilot@example.test']);

        $polucion = MasterProgram::factory()->create([
            'nombre' => 'POLUCION',
            'dia_transmision' => 'JUEVES',
            'hora_transmision' => '18:00:00',
            'timezone' => 'America/Caracas',
            'editorial_mode' => MasterProgram::EDITORIAL_MODE_MANDATORY,
            'activo' => true,
        ]);
        $polucion->authorizeConductor($pilot, $admin->id);

        // 1. Guardar borrador: sin MP3, sin Telegram, sin correo, sin ProcessMp3Job
        $this->actingAs($pilot)->post(route('conductor.episodes.store'), [
            'master_program_id' => $polucion->id,
            'numero_episodio' => 55,
            'fecha_emision' => '2026-12-03',
            'live_title' => 'Borrador Polucion 55',
            'producer_links' => 'https://instagram.com/polucion',
            'submission_action' => 'draft',
            'submission_idempotency_key' => 'draft-key-55',
        ])->assertRedirect();

        $draft = RadioProgram::query()->where('numero_episodio', 55)->firstOrFail();
        $this->assertSame(RadioProgram::EDITORIAL_STATUS_DRAFT, $draft->editorial_status);
        $this->assertFalse($draft->allow_public_download);
        $this->assertSame($pilot->id, (int) $draft->submitted_by_user_id);
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
        Mail::assertNothingSent();

        // 2. Autorizar subida directa a R2 (/presign) y enviar a revisión
        $presignResp = $this->actingAs($pilot)->postJson(route('conductor.episodes.presign'), [
            'master_program_id' => $polucion->id,
            'filename' => 'polucion-56.mp3',
            'contentType' => 'audio/mpeg',
            'size' => 1024,
            'emission_date' => '2026-12-03',
        ])->assertOk();

        $r2Key = (string) $presignResp->json('key');
        $uploadToken = (string) $presignResp->json('upload_token');
        $this->assertNotEmpty($r2Key);
        $this->assertNotEmpty($uploadToken);

        // Simular el objeto MP3 ya subido directamente a R2 con cabecera ID3 válida
        Storage::disk('r2')->put($r2Key, "ID3\x03\x00\x00\x00\x00\x00\x21" . str_repeat("\x00", 256));

        $submitPayload = [
            'master_program_id' => $polucion->id,
            'numero_episodio' => 56,
            'fecha_emision' => '2026-12-03',
            'live_title' => 'Polucion Episodio 56',
            'editorial_summary' => 'Resumen del episodio 56 de Polucion.',
            'resena' => 'Reseña completa del episodio 56 con bandas invitadas.',
            'r2_key' => $r2Key,
            'upload_token' => $uploadToken,
            'submission_action' => 'submit',
            'submission_idempotency_key' => 'submit-key-56',
        ];

        $this->actingAs($pilot)->post(route('conductor.episodes.store'), $submitPayload)->assertRedirect();

        $submitted = RadioProgram::query()->where('numero_episodio', 56)->firstOrFail();
        $this->assertSame(RadioProgram::EDITORIAL_STATUS_PENDING, $submitted->editorial_status);
        $this->assertFalse($submitted->allow_public_download);
        $this->assertSame($pilot->id, (int) $submitted->submitted_by_user_id);
        $this->assertSame(ConductorUploadAuthorization::STATUS_CONSUMED, ConductorUploadAuthorization::where('r2_key', $r2Key)->value('status'));
        Bus::assertNotDispatched(ProcessMp3Job::class);

        // Exactamente 1 aviso Telegram enviado a @SevenRock_Bot con enlace a revisión
        Http::assertSentCount(1);

        // 3. Reintento con la misma submission_idempotency_key: no duplica episodio ni aviso Telegram
        $this->actingAs($pilot)->post(route('conductor.episodes.store'), $submitPayload)->assertRedirect();
        $this->assertSame(1, RadioProgram::query()->where('numero_episodio', 56)->count());
        Http::assertSentCount(1);

        // 4. Episodio aprobado queda bloqueado para edición desde el portal piloto
        $submitted->forceFill([
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_approved_at' => now(),
        ])->saveQuietly();

        $this->actingAs($pilot)
            ->get(route('conductor.episodes.edit', $submitted))
            ->assertRedirect(route('conductor.episodes.show', $submitted))
            ->assertSessionHas('error');

        Carbon::setTestNow();
    }

    public function test_password_reset_full_lifecycle_superseded_single_use_and_expiry(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 9, 10, 0, 'America/Caracas'));

        $polucion = MasterProgram::factory()->create([
            'nombre' => 'POLUCION',
            'editorial_mode' => MasterProgram::EDITORIAL_MODE_MANDATORY,
            'activo' => true,
        ]);

        $pilot = User::factory()->create([
            'name' => 'Jose Piloto',
            'email' => 'jose.piloto@example.test',
            'is_conductor' => true,
            'is_admin' => false,
        ]);
        $polucion->authorizeConductor($pilot, null);

        $broker = \Illuminate\Support\Facades\Password::broker();

        // 1. Se emite un primer token y luego un segundo token que lo reemplaza
        $supersededToken = $broker->createToken($pilot);
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 9, 12, 0, 'America/Caracas'));
        $activeToken = $broker->createToken($pilot);

        // El enlace anterior avisa que fue reemplazado y no permite cambiar la contraseña ni borra el token vigente
        $this->get(route('conductor.password.reset', ['token' => $supersededToken, 'email' => $pilot->email]))
            ->assertOk()
            ->assertSee('fue reemplazado por un correo más reciente');

        $this->from(route('conductor.password.reset', ['token' => $supersededToken, 'email' => $pilot->email]))
            ->post(route('conductor.password.update'), [
                'token' => $supersededToken,
                'email' => $pilot->email,
                'password' => 'ClaveSeguraPiloto2026!',
                'password_confirmation' => 'ClaveSeguraPiloto2026!',
            ])
            ->assertRedirect(route('conductor.password.reset', ['token' => $supersededToken, 'email' => $pilot->email]))
            ->assertSessionHasErrors('email');

        $this->assertTrue($broker->tokenExists($pilot, $activeToken));

        // 2. El enlace más reciente muestra el formulario limpio y guarda la contraseña (incluso con mayúsculas en el correo)
        $this->get(route('conductor.password.reset', ['token' => $activeToken, 'email' => $pilot->email]))
            ->assertOk()
            ->assertSee('value="' . $activeToken . '"', false)
            ->assertDontSee('fue reemplazado por un correo más reciente');

        $this->post(route('conductor.password.update'), [
            'token' => $activeToken,
            'email' => '  Jose.Piloto@Example.Test ',
            'password' => 'ClaveSeguraPiloto2026!',
            'password_confirmation' => 'ClaveSeguraPiloto2026!',
        ])
            ->assertRedirect(route('conductor.login'))
            ->assertSessionHas('status');

        // 3. Uso único: el token queda eliminado y no puede reutilizarse
        $this->assertFalse($broker->tokenExists($pilot, $activeToken));
        $this->post(route('conductor.password.update'), [
            'token' => $activeToken,
            'email' => $pilot->email,
            'password' => 'OtraClaveDistinta2026!',
            'password_confirmation' => 'OtraClaveDistinta2026!',
        ])->assertSessionHasErrors('email');

        // 4. Inicio de sesión real con la contraseña definida por el usuario (sin permisos admin)
        $this->post(route('conductor.login.store'), [
            'email' => $pilot->email,
            'password' => 'ClaveSeguraPiloto2026!',
        ])->assertRedirect(route('conductor.episodes.index'));

        $this->assertFalse($pilot->fresh()->hasAdminAccess());
        $this->post(route('conductor.logout'))->assertRedirect(route('conductor.login'));

        // 5. Caducidad: un token con más de 60 minutos es rechazado
        $expiringToken = $broker->createToken($pilot);
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 10, 15, 0, 'America/Caracas'));

        $this->get(route('conductor.password.reset', ['token' => $expiringToken, 'email' => $pilot->email]))
            ->assertOk()
            ->assertSee('ha caducado');

        $this->post(route('conductor.password.update'), [
            'token' => $expiringToken,
            'email' => $pilot->email,
            'password' => 'ClaveDespuesCaducidad2026!',
            'password_confirmation' => 'ClaveDespuesCaducidad2026!',
        ])->assertSessionHasErrors('email');

        Carbon::setTestNow();
    }

    public function test_submit_for_review_without_is_admin_column_handles_mail_failure_and_recovers_without_duplicates(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 10, 0, 0, 'America/Caracas'));
        Bus::fake();
        Storage::fake('r2');
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        // Replicar esquema real de producción: SIN columna users.is_admin, CON role y Spatie roles
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'is_admin')) {
            \Illuminate\Support\Facades\Schema::table('users', function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->dropColumn('is_admin');
            });
        }
        if (! \Illuminate\Support\Facades\Schema::hasColumn('users', 'role')) {
            \Illuminate\Support\Facades\Schema::table('users', function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->string('role', 20)->nullable();
            });
        }

        $superAdminRole = \Spatie\Permission\Models\Role::firstOrCreate([
            'name' => 'Super Admin',
            'guard_name' => 'web',
        ]);

        $superAdmin = new User();
        $superAdmin->forceFill([
            'name' => 'Admin Editorial',
            'email' => 'prog.sevenrockradio@gmail.com',
            'password' => bcrypt('SecretAdmin123!'),
            'role' => 'admin',
        ])->save();
        $superAdmin->assignRole($superAdminRole);

        // Usuario con role=admin pero sin rol Super Admin (como bandas/colaboradores antiguos en producción)
        $nonSuperAdmin = new User();
        $nonSuperAdmin->forceFill([
            'name' => 'Colaborador No Super',
            'email' => 'colaborador@example.test',
            'password' => bcrypt('SecretColab123!'),
            'role' => 'admin',
        ])->save();

        $pilot = new User();
        $pilot->forceFill([
            'name' => 'Jose Piloto',
            'email' => 'jose.piloto@example.test',
            'password' => bcrypt('SecretPilot123!'),
            'role' => 'conductor',
            'is_conductor' => true,
        ])->save();

        $polucion = MasterProgram::factory()->create([
            'nombre' => 'POLUCION',
            'dia_transmision' => 'JUEVES',
            'hora_transmision' => '18:00:00',
            'timezone' => 'America/Caracas',
            'storage_folder' => 'polucion',
            'editorial_mode' => MasterProgram::EDITORIAL_MODE_MANDATORY,
            'activo' => true,
        ]);
        $polucion->authorizeConductor($pilot, $superAdmin->id);

        $mockFileUpload = $this->createMock(FileUploadService::class);
        $mockFileUpload->method('isR2Configured')->willReturn(true);
        $this->app->instance(FileUploadService::class, $mockFileUpload);

        $presignResp = $this->actingAs($pilot)->postJson(route('conductor.episodes.presign'), [
            'master_program_id' => $polucion->id,
            'filename' => 'polucion-57.mp3',
            'contentType' => 'audio/mpeg',
            'size' => 1024,
            'emission_date' => '2026-12-03',
        ])->assertOk();

        $r2Key = (string) $presignResp->json('key');
        $uploadToken = (string) $presignResp->json('upload_token');
        Storage::disk('r2')->put($r2Key, "ID3\x03\x00\x00\x00\x00\x00\x21" . str_repeat("\x00", 256));

        // Simular fallo de correo en el primer intento: NO debe devolver HTTP 500
        Mail::shouldReceive('to')
            ->once()
            ->with(['prog.sevenrockradio@gmail.com'])
            ->andThrow(new \RuntimeException('SMTP temporalmente no disponible'));

        $payload = [
            'master_program_id' => $polucion->id,
            'numero_episodio' => 57,
            'fecha_emision' => '2026-12-03',
            'live_title' => 'Prueba del portal — no emitir',
            'editorial_summary' => 'Resumen de prueba para verificar tolerancia a fallos.',
            'resena' => 'Reseña completa del episodio de prueba sin columna is_admin.',
            'r2_key' => $r2Key,
            'upload_token' => $uploadToken,
            'submission_action' => 'submit',
            'submission_idempotency_key' => 'submit-real-schema-57',
        ];

        $response = $this->actingAs($pilot)->post(route('conductor.episodes.store'), $payload);
        $episode = RadioProgram::query()->where('numero_episodio', 57)->firstOrFail();

        $response
            ->assertRedirect(route('conductor.episodes.show', $episode))
            ->assertSessionHas('status', 'Entrega recibida; aviso pendiente');

        $this->assertSame(RadioProgram::EDITORIAL_STATUS_PENDING, $episode->editorial_status);
        $this->assertSame(1, (int) ($episode->delivery_metadata['editorial_telegram_notified_version'] ?? 0));
        $this->assertTrue((bool) ($episode->delivery_metadata['editorial_notification_pending'] ?? false));
        $this->assertNull($episode->delivery_metadata['editorial_email_notified_version'] ?? null);
        Http::assertSentCount(1);
        Bus::assertNotDispatched(ProcessMp3Job::class);

        // Recuperación posterior: envía SOLO el correo pendiente al Super Admin real y NO duplica Telegram
        Mail::swap(new \Illuminate\Support\Testing\Fakes\MailFake(new \Illuminate\Mail\MailManager($this->app)));

        $this->actingAs($pilot)
            ->post(route('conductor.episodes.retry-notification', $episode))
            ->assertRedirect(route('conductor.episodes.show', $episode))
            ->assertSessionHas('status', 'Aviso editorial recuperado y enviado correctamente.');

        Mail::assertSent(\App\Mail\PodcastEditorialReviewMail::class, function (\App\Mail\PodcastEditorialReviewMail $mail): bool {
            return $mail->hasTo('prog.sevenrockradio@gmail.com')
                && ! $mail->hasTo('colaborador@example.test')
                && ! $mail->hasTo('jose.piloto@example.test');
        });
        Mail::assertSentCount(1);
        Http::assertSentCount(1); // Telegram NO se duplicó

        $episode->refresh();
        $this->assertSame(1, (int) ($episode->delivery_metadata['editorial_email_notified_version'] ?? 0));
        $this->assertFalse((bool) ($episode->delivery_metadata['editorial_notification_pending'] ?? true));

        // Repetir recuperación o reintento con misma idempotency_key NO duplica entrega ni avisos
        $this->actingAs($pilot)
            ->post(route('conductor.episodes.retry-notification', $episode))
            ->assertRedirect(route('conductor.episodes.show', $episode));

        $this->actingAs($pilot)
            ->post(route('conductor.episodes.store'), $payload)
            ->assertRedirect();

        $this->assertSame(1, RadioProgram::query()->where('numero_episodio', 57)->count());
        Mail::assertSentCount(1);
        Http::assertSentCount(1);

        Carbon::setTestNow();
    }

    public function test_conductores_entry_route_redirects_and_protections_without_loops(): void
    {
        // 1. Sin sesión: redirige a /conductores/login y responde 200 (sin bucle)
        $guestResponse = $this->get('/conductores');
        $guestResponse->assertRedirect(route('conductor.login'));
        $this->get($guestResponse->headers->get('Location'))->assertOk();

        // 2. Usuario autenticado con acceso al portal: redirige a /conductores/entregas y responde 200 (sin bucle)
        $polucion = MasterProgram::factory()->create([
            'nombre' => 'POLUCION',
            'activo' => true,
        ]);
        $pilot = User::factory()->create(['is_conductor' => true]);
        $polucion->authorizeConductor($pilot, null);

        $pilotResponse = $this->actingAs($pilot)->get('/conductores');
        $pilotResponse->assertRedirect(route('conductor.episodes.index'));
        $this->actingAs($pilot)->get($pilotResponse->headers->get('Location'))->assertOk();

        // 3. Usuario autenticado sin autorización de conductor: 403 con explicación (sin bucle)
        $unauthorized = User::factory()->create(['is_conductor' => false]);
        $this->actingAs($unauthorized)
            ->get('/conductores')
            ->assertForbidden();

        // 4. Portal pausado: 503 tanto sin sesión como con conductor autenticado
        ExternalProgramSetting::setValue('conductor_portal_enabled', '0');

        $this->get('/conductores')->assertStatus(503);
        $this->actingAs($pilot)->get('/conductores')->assertStatus(503);
    }

    public function test_cancelled_test_episode_releases_episode_number_preserves_history_and_blocks_processing(): void
    {
        Bus::fake();
        Mail::fake();

        $polucion = MasterProgram::factory()->create([
            'nombre' => 'POLUCION',
            'dia_transmision' => 'JUEVES',
            'hora_transmision' => '18:00:00',
            'timezone' => 'America/Caracas',
            'editorial_mode' => MasterProgram::EDITORIAL_MODE_MANDATORY,
            'activo' => true,
        ]);

        $pilot = User::factory()->create(['is_conductor' => true]);
        $polucion->authorizeConductor($pilot, null);

        // Episodio real 55 emitido
        RadioProgram::query()->create([
            'master_program_id' => $polucion->id,
            'numero_episodio' => 55,
            'titulo_programa' => 'POLUCION',
            'live_title' => 'POLUCION!!',
            'conductor' => 'Jose Font',
            'dia_transmision' => 'JUEVES',
            'hora_inicio' => '18:00:00',
            'hora_fin' => '20:00:00',
            'pais' => 'Venezuela',
            'fecha_emision' => '2026-11-26',
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_NOT_REQUIRED,
            'delivery_status' => 'delivery_verified',
            'enviado_radioboss' => true,
            'radioboss_status' => 'radioboss_verified',
            'archive_org_status' => 'archive_verified',
        ]);

        // Episodio de prueba 56 retirado/cancelado
        $cancelled = RadioProgram::query()->create([
            'master_program_id' => $polucion->id,
            'submitted_by_user_id' => $pilot->id,
            'numero_episodio' => 56,
            'titulo_programa' => 'POLUCION',
            'live_title' => 'Prueba del portal — no emitir',
            'conductor' => 'Jose Font',
            'dia_transmision' => 'JUEVES',
            'hora_inicio' => '18:00:00',
            'hora_fin' => '20:00:00',
            'pais' => 'Venezuela',
            'fecha_emision' => '2026-12-03',
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_CANCELLED,
            'delivery_status' => 'cancelled',
            'radioboss_status' => 'cancelled',
            'archive_org_status' => 'cancelled',
            'allow_public_download' => false,
            'archivo_mp3' => 'podcast-inbox/polucion/prueba.mp3',
            'archivo_mp3_disk' => 'r2',
        ]);

        // 1. "Nueva entrega" vuelve a sugerir el episodio 56 (sin renumerar el 55 ni borrar la prueba)
        $this->actingAs($pilot)
            ->get(route('conductor.episodes.create', $polucion))
            ->assertOk()
            ->assertSee('value="56"', false);

        // 2. El listado muestra la prueba como cancelada (no pendiente) y bloquea edición
        $this->actingAs($pilot)
            ->get(route('conductor.episodes.index'))
            ->assertOk()
            ->assertSee('Prueba del portal — no emitir')
            ->assertSee('Cancelado (prueba retirada)');

        $this->actingAs($pilot)
            ->get(route('conductor.episodes.edit', $cancelled))
            ->assertRedirect(route('conductor.episodes.show', $cancelled))
            ->assertSessionHas('error');

        // 3. ProcessMp3Job nunca procesa un episodio cancelado
        (new ProcessMp3Job($cancelled, 'podcast-inbox/polucion/prueba.mp3', false))->handle();
        $this->assertNull($cancelled->fresh()->processing_started_at);
        $this->assertSame(RadioProgram::EDITORIAL_STATUS_CANCELLED, $cancelled->fresh()->editorial_status);
        Bus::assertNothingDispatched();
        Mail::assertNothingSent();
    }

    public function test_delivery_guide_renders_collapsed_before_authorized_programs(): void
    {
        $polucion = MasterProgram::factory()->create([
            'nombre' => 'POLUCION',
            'activo' => true,
        ]);
        $pilot = User::factory()->create(['is_conductor' => true]);
        $polucion->authorizeConductor($pilot, null);

        $response = $this->actingAs($pilot)->get(route('conductor.episodes.index'));
        $response->assertOk()
            ->assertSeeInOrder([
                'Cómo entregar tu programa',
                '1. Completa los datos.',
                '2. Selecciona el MP3.',
                '3. Guarda o envía.',
                '4. Consulta el estado.',
                'Enviar a revisión no significa que el episodio esté aprobado ni programado para emisión.',
                'Mis Programas Autorizados',
            ])
            ->assertSee('x-data="{ guideOpen: false }"', false)
            ->assertSee('aria-controls="conductor-delivery-guide"', false)
            ->assertSee(':aria-expanded="guideOpen.toString()"', false)
            ->assertSee('x-show="guideOpen"', false);
    }
}

