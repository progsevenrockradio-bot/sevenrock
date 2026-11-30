<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\ProducerPortalInvitationMail;
use App\Models\MasterProgram;
use App\Models\ProducerPortalInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ProducerPortalInvitationTest extends TestCase
{
    use RefreshDatabase;

    private function createProgram(string $name, string $conductor = 'ELY GARCIA'): MasterProgram
    {
        return MasterProgram::create([
            'nombre' => $name,
            'conductor' => $conductor,
            'genero' => 'Rock',
            'dia_transmision' => 'LUNES',
            'hora_transmision' => '21:00:00',
            'timezone' => 'America/Caracas',
            'duracion_minutos' => 120,
            'editorial_mode' => MasterProgram::EDITORIAL_MODE_MANDATORY,
            'activo' => true,
        ]);
    }

    public function test_preview_renders_full_spanish_onboarding_without_creating_user_token_or_sending_mail(): void
    {
        Mail::fake();

        $admin = User::factory()->create(['is_admin' => true]);
        $elyRock = $this->createProgram('ELY ROCK', 'CONDUCIDO POR: ELY GARCIA');

        $response = $this->actingAs($admin)->postJson(
            route('admin.master-programs.portal-invitations.preview', $elyRock),
            ['email' => 'elyrockprograma@gmail.com']
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('program.id', $elyRock->id)
            ->assertJsonPath('program.name', 'ELY ROCK')
            ->assertJsonPath('recipient.email', 'elyrockprograma@gmail.com')
            ->assertJsonPath('recipient.needs_password_setup', true);

        $html = (string) $response->json('email_preview.html');
        $this->assertStringContainsString('ELY ROCK', $html);
        $this->assertStringContainsString('https://sevenrockradio.com/conductores', $html);
        $this->assertStringContainsString('Establecer mi contraseña', $html);
        $this->assertStringContainsString('60 minutos', $html);
        $this->assertStringContainsString('Nueva entrega', $html);
        $this->assertStringContainsString('Guardar borrador', $html);
        $this->assertStringContainsString('Enviar a revisión editorial', $html);
        $this->assertStringContainsString('Ver estado', $html);
        $this->assertStringContainsString('Enviar a revisión no significa que el episodio esté aprobado ni programado para emisión.', $html);

        // Preview MUST NOT create user, token, invitation row, or send email
        $this->assertDatabaseMissing('users', ['email' => 'elyrockprograma@gmail.com']);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertSame(0, ProducerPortalInvitation::count());
        Mail::assertNothingSent();
    }

    public function test_send_authorizes_exclusively_target_program_generates_token_and_blocks_duplicate_sends(): void
    {
        Mail::fake();

        $admin = User::factory()->create(['is_admin' => true]);
        $elyRock = $this->createProgram('ELY ROCK', 'CONDUCIDO POR: ELY GARCIA');
        $otherProgram = $this->createProgram('TARDES LITERARIAS', 'OTRO CONDUCTOR');

        $response = $this->actingAs($admin)->postJson(
            route('admin.master-programs.portal-invitations.send', $elyRock),
            ['email' => 'elyrockprograma@gmail.com']
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('account_mode', ProducerPortalInvitation::MODE_NEEDS_PASSWORD_SETUP)
            ->assertJsonPath('last_invitation.status', ProducerPortalInvitation::STATUS_SENT);

        /** @var User $producer */
        $producer = User::where('email', 'elyrockprograma@gmail.com')->firstOrFail();
        $this->assertTrue($producer->hasConductorAccess());
        $this->assertFalse($producer->hasAdminAccess());
        $this->assertTrue($producer->isAuthorizedForMasterProgram($elyRock));
        $this->assertFalse($producer->isAuthorizedForMasterProgram($otherProgram));
        $this->assertSame(MasterProgram::EDITORIAL_MODE_MANDATORY, $elyRock->fresh()->editorial_mode);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', 'elyrockprograma@gmail.com')->count());

        Mail::assertSent(ProducerPortalInvitationMail::class, function (ProducerPortalInvitationMail $mail): bool {
            return $mail->hasTo('elyrockprograma@gmail.com')
                && $mail->needsPasswordSetup === true
                && is_string($mail->passwordSetupUrl)
                && str_contains($mail->passwordSetupUrl, '/conductores/reset-password/');
        });

        // Rapid duplicate send must be blocked
        $dupResponse = $this->actingAs($admin)->postJson(
            route('admin.master-programs.portal-invitations.send', $elyRock),
            ['email' => 'elyrockprograma@gmail.com']
        );

        $dupResponse->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('duplicate_blocked', true);

        Mail::assertSentCount(1);
    }

    public function test_existing_account_preserves_password_and_does_not_generate_reset_token(): void
    {
        Mail::fake();

        $admin = User::factory()->create(['is_admin' => true]);
        $elyRock = $this->createProgram('ELY ROCK', 'ELY GARCIA');
        $originalHash = Hash::make('MiClaveActual123!');

        $existingUser = User::create([
            'name' => 'Ely Garcia',
            'email' => 'elyrockprograma@gmail.com',
            'password' => $originalHash,
            'is_conductor' => true,
            'password_setup_required' => false,
        ]);
        $savedHashBefore = $existingUser->getRawOriginal('password');

        $response = $this->actingAs($admin)->postJson(
            route('admin.master-programs.portal-invitations.send', $elyRock),
            ['email' => 'elyrockprograma@gmail.com']
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('account_mode', ProducerPortalInvitation::MODE_EXISTING_ACCOUNT);

        $existingUser->refresh();
        $this->assertSame($savedHashBefore, $existingUser->getRawOriginal('password'));
        $this->assertSame(1, User::where('email', 'elyrockprograma@gmail.com')->count());
        $this->assertTrue($existingUser->isAuthorizedForMasterProgram($elyRock));
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'elyrockprograma@gmail.com')->count());

        Mail::assertSent(ProducerPortalInvitationMail::class, function (ProducerPortalInvitationMail $mail): bool {
            return $mail->hasTo('elyrockprograma@gmail.com')
                && $mail->needsPasswordSetup === false
                && $mail->passwordSetupUrl === null;
        });
    }

    public function test_cannot_invite_admin_email_as_producer(): void
    {
        Mail::fake();

        $admin = User::factory()->create([
            'email' => 'admin@sevenrockradio.com',
            'is_admin' => true,
        ]);
        $elyRock = $this->createProgram('ELY ROCK');

        $this->actingAs($admin)->postJson(
            route('admin.master-programs.portal-invitations.send', $elyRock),
            ['email' => 'admin@sevenrockradio.com']
        )->assertStatus(422);

        Mail::assertNothingSent();
    }
}
