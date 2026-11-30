<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\MasterProgram;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ProducerPortalInvitationMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public const PORTAL_URL = 'https://sevenrockradio.com/conductores';
    public const PASSWORD_RECOVERY_URL = 'https://sevenrockradio.com/conductores/forgot-password';

    public function __construct(
        public readonly MasterProgram $program,
        public readonly string $recipientEmail,
        public readonly string $recipientName,
        public readonly bool $needsPasswordSetup,
        public readonly ?string $passwordSetupUrl,
        public readonly int $expireMinutes,
        public readonly bool $isPreview = false,
    ) {
    }

    public function subjectLine(): string
    {
        $programName = trim((string) ($this->program->nombre ?: $this->program->name));

        return "Acceso al Portal de Productores · {$programName} · Seven Rock Radio";
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.producer-portal-invitation',
            with: [
                'programName' => trim((string) ($this->program->nombre ?: $this->program->name)),
                'recipientEmail' => $this->recipientEmail,
                'recipientName' => $this->recipientName,
                'needsPasswordSetup' => $this->needsPasswordSetup,
                'passwordSetupUrl' => $this->passwordSetupUrl,
                'expireMinutes' => $this->expireMinutes,
                'portalUrl' => self::PORTAL_URL,
                'recoveryUrl' => self::PASSWORD_RECOVERY_URL,
                'isPreview' => $this->isPreview,
            ],
        );
    }
}
