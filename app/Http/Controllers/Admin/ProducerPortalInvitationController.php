<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\ProducerPortalInvitationMail;
use App\Models\MasterProgram;
use App\Models\ProducerPortalInvitation;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ProducerPortalInvitationController extends Controller
{
    private const RESEND_COOLDOWN_SECONDS = 60;

    public function preview(Request $request, MasterProgram $masterProgram): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
        ], [
            'email.required' => 'Indica el correo electrónico de la productora o productor.',
            'email.email' => 'El correo electrónico indicado no es válido.',
        ]);

        $email = strtolower(trim((string) $validated['email']));
        $existingUser = $this->findUserByEmail($email);

        if ($existingUser && $existingUser->hasAdminAccess()) {
            return response()->json([
                'success' => false,
                'message' => 'Esta dirección pertenece a una cuenta administrativa y no puede invitarse como cuenta de productor.',
            ], 422);
        }

        $needsPasswordSetup = $this->userNeedsPasswordSetup($existingUser);
        $recipientName = $this->resolveRecipientName($existingUser, $masterProgram, (string) ($validated['name'] ?? ''));
        $expireMinutes = $this->passwordExpireMinutes();

        $mailable = new ProducerPortalInvitationMail(
            program: $masterProgram,
            recipientEmail: $email,
            recipientName: $recipientName,
            needsPasswordSetup: $needsPasswordSetup,
            passwordSetupUrl: null,
            expireMinutes: $expireMinutes,
            isPreview: true,
        );

        return response()->json([
            'success' => true,
            'program' => [
                'id' => (int) $masterProgram->id,
                'name' => trim((string) ($masterProgram->nombre ?: $masterProgram->name)),
                'editorial_mode' => (string) ($masterProgram->editorial_mode ?: MasterProgram::EDITORIAL_MODE_MANDATORY),
            ],
            'recipient' => [
                'email' => $email,
                'name' => $recipientName,
                'user_exists' => $existingUser !== null,
                'already_authorized' => $existingUser ? $existingUser->isAuthorizedForMasterProgram($masterProgram) : false,
                'needs_password_setup' => $needsPasswordSetup,
                'account_mode' => $needsPasswordSetup
                    ? ProducerPortalInvitation::MODE_NEEDS_PASSWORD_SETUP
                    : ProducerPortalInvitation::MODE_EXISTING_ACCOUNT,
            ],
            'email_preview' => [
                'subject' => $mailable->subjectLine(),
                'html' => $mailable->render(),
                'expire_minutes' => $expireMinutes,
            ],
            'last_invitation' => $this->latestInvitationPayload($masterProgram, $email),
        ]);
    }

    public function send(Request $request, MasterProgram $masterProgram): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
        ], [
            'email.required' => 'Indica el correo electrónico de la productora o productor.',
            'email.email' => 'El correo electrónico indicado no es válido.',
        ]);

        $email = strtolower(trim((string) $validated['email']));
        $lockKey = sprintf('producer_portal_invite:%d:%s', (int) $masterProgram->id, sha1($email));
        $lock = Cache::lock($lockKey, 20);

        if (! $lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'Ya hay un envío en curso para este programa y destinatario. Espera unos segundos.',
            ], 409);
        }

        try {
            $existingUser = $this->findUserByEmail($email);
            if ($existingUser && $existingUser->hasAdminAccess()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Esta dirección pertenece a una cuenta administrativa y no puede invitarse como cuenta de productor.',
                ], 422);
            }

            if (Schema::hasTable('producer_portal_invitations')) {
                $recentSent = ProducerPortalInvitation::query()
                    ->where('master_program_id', $masterProgram->id)
                    ->whereRaw('LOWER(email) = ?', [$email])
                    ->where('status', ProducerPortalInvitation::STATUS_SENT)
                    ->where('sent_at', '>=', now()->subSeconds(self::RESEND_COOLDOWN_SECONDS))
                    ->latest('sent_at')
                    ->first();

                if ($recentSent) {
                    return response()->json([
                        'success' => false,
                        'duplicate_blocked' => true,
                        'message' => 'Ya se envió una invitación a ' . $email . ' hace menos de un minuto (' . $recentSent->sent_at?->timezone(config('app.timezone', 'Europe/Madrid'))->format('d/m/Y H:i:s') . '). Espera un momento antes de reenviar.',
                        'last_invitation' => $this->formatInvitation($recentSent),
                    ], 429);
                }
            }

            $needsPasswordSetup = $this->userNeedsPasswordSetup($existingUser);
            $recipientName = $this->resolveRecipientName($existingUser, $masterProgram, (string) ($validated['name'] ?? ''));

            // Garantizar revisión editorial obligatoria sin activar autonomía
            if (Schema::hasColumn($masterProgram->getTable(), 'editorial_mode')
                && $masterProgram->editorial_mode !== MasterProgram::EDITORIAL_MODE_MANDATORY
                && $masterProgram->editorial_mode !== MasterProgram::EDITORIAL_MODE_AUTONOMOUS
            ) {
                $masterProgram->editorial_mode = MasterProgram::EDITORIAL_MODE_MANDATORY;
                $masterProgram->save();
            }

            // Crear o actualizar cuenta sin duplicar usuarios y sin sobrescribir contraseñas existentes
            $user = $existingUser;
            if (! $user) {
                $userPayload = [
                    'name' => $recipientName,
                    'email' => $email,
                    'password' => Hash::make(Str::random(40)),
                    'is_conductor' => true,
                ];
                if (Schema::hasColumn('users', 'is_admin')) {
                    $userPayload['is_admin'] = false;
                }
                if (Schema::hasColumn('users', 'role')) {
                    $userPayload['role'] = 'conductor';
                }
                if (Schema::hasColumn('users', 'password_setup_required')) {
                    $userPayload['password_setup_required'] = true;
                }
                if (Schema::hasColumn('users', 'is_active')) {
                    $userPayload['is_active'] = true;
                }
                if (Schema::hasColumn('users', 'status')) {
                    $userPayload['status'] = 'active';
                }

                $user = User::query()->create($userPayload);
                $needsPasswordSetup = true;
            } else {
                // Conservar contraseña existente; nunca conceder permisos administrativos
                if (! $user->is_conductor) {
                    $user->forceFill(['is_conductor' => true])->save();
                }
            }

            // Autorizar exclusivamente este programa (sin tocar autorizaciones de otros programas)
            $masterProgram->authorizeConductor((int) $user->id, $request->user()?->id);

            // Generar enlace oficial de establecimiento de contraseña SOLO al enviar y solo si corresponde
            $passwordSetupUrl = null;
            if ($needsPasswordSetup) {
                $token = Password::broker()->createToken($user);
                $passwordSetupUrl = route('conductor.password.reset', [
                    'token' => $token,
                    'email' => $user->getEmailForPasswordReset(),
                ]);
            }

            $expireMinutes = $this->passwordExpireMinutes();
            $accountMode = $needsPasswordSetup
                ? ProducerPortalInvitation::MODE_NEEDS_PASSWORD_SETUP
                : ProducerPortalInvitation::MODE_EXISTING_ACCOUNT;

            $mailable = new ProducerPortalInvitationMail(
                program: $masterProgram,
                recipientEmail: $email,
                recipientName: $recipientName,
                needsPasswordSetup: $needsPasswordSetup,
                passwordSetupUrl: $passwordSetupUrl,
                expireMinutes: $expireMinutes,
                isPreview: false,
            );

            try {
                Mail::to($email)->send($mailable);
            } catch (\Throwable $mailException) {
                Log::error('Error enviando invitación al portal de productores', [
                    'master_program_id' => $masterProgram->id,
                    'email' => $email,
                    'exception' => $mailException->getMessage(),
                ]);

                $failedRecord = $this->recordInvitation(
                    masterProgram: $masterProgram,
                    user: $user,
                    email: $email,
                    accountMode: $accountMode,
                    status: ProducerPortalInvitation::STATUS_FAILED,
                    errorMessage: $mailException->getMessage(),
                    sentByUserId: $request->user()?->id,
                );

                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo enviar el correo de invitación: ' . $mailException->getMessage(),
                    'last_invitation' => $failedRecord ? $this->formatInvitation($failedRecord) : null,
                ], 500);
            }

            $sentRecord = $this->recordInvitation(
                masterProgram: $masterProgram,
                user: $user,
                email: $email,
                accountMode: $accountMode,
                status: ProducerPortalInvitation::STATUS_SENT,
                errorMessage: null,
                sentByUserId: $request->user()?->id,
            );

            return response()->json([
                'success' => true,
                'message' => "Invitación al Portal de Productores enviada correctamente a {$email}.",
                'account_mode' => $accountMode,
                'last_invitation' => $sentRecord ? $this->formatInvitation($sentRecord) : null,
            ]);
        } finally {
            optional($lock)->release();
        }
    }

    private function findUserByEmail(string $email): ?User
    {
        return User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
    }

    private function userNeedsPasswordSetup(?User $user): bool
    {
        if (! $user) {
            return true;
        }

        if (Schema::hasColumn('users', 'password_setup_required')) {
            return (bool) ($user->getAttribute('password_setup_required') ?? false);
        }

        return false;
    }

    private function resolveRecipientName(?User $user, MasterProgram $masterProgram, string $inputName): string
    {
        $cleanInput = trim($inputName);
        if ($cleanInput !== '') {
            return $cleanInput;
        }

        if ($user && trim((string) $user->name) !== '') {
            return trim((string) $user->name);
        }

        $conductorLabel = trim((string) ($masterProgram->conductor ?? ''));
        $conductorLabel = preg_replace('/^CONDUCIDO\s+POR\s*:\s*/iu', '', $conductorLabel) ?? $conductorLabel;
        $conductorLabel = trim($conductorLabel);

        return $conductorLabel !== '' ? $conductorLabel : trim((string) ($masterProgram->nombre ?: $masterProgram->name));
    }

    private function passwordExpireMinutes(): int
    {
        $broker = (string) config('auth.defaults.passwords', 'users');

        return max(1, (int) config("auth.passwords.{$broker}.expire", 60));
    }

    private function recordInvitation(
        MasterProgram $masterProgram,
        ?User $user,
        string $email,
        string $accountMode,
        string $status,
        ?string $errorMessage,
        ?int $sentByUserId,
    ): ?ProducerPortalInvitation {
        if (! Schema::hasTable('producer_portal_invitations')) {
            return null;
        }

        return ProducerPortalInvitation::query()->create([
            'master_program_id' => $masterProgram->id,
            'user_id' => $user?->id,
            'email' => $email,
            'account_mode' => $accountMode,
            'status' => $status,
            'error_message' => $errorMessage,
            'sent_by_user_id' => $sentByUserId,
            'sent_at' => $status === ProducerPortalInvitation::STATUS_SENT ? now() : null,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function latestInvitationPayload(MasterProgram $masterProgram, string $email): ?array
    {
        if (! Schema::hasTable('producer_portal_invitations')) {
            return null;
        }

        $latest = ProducerPortalInvitation::query()
            ->where('master_program_id', $masterProgram->id)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->latest('id')
            ->first();

        return $latest ? $this->formatInvitation($latest) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatInvitation(ProducerPortalInvitation $invitation): array
    {
        $tz = (string) config('app.timezone', 'Europe/Madrid');
        $timestamp = $invitation->sent_at ?? $invitation->created_at;

        return [
            'id' => (int) $invitation->id,
            'email' => (string) $invitation->email,
            'status' => (string) $invitation->status,
            'account_mode' => (string) $invitation->account_mode,
            'error_message' => $invitation->error_message,
            'date_formatted' => $timestamp ? $timestamp->copy()->timezone($tz)->format('d/m/Y H:i') : null,
        ];
    }
}
