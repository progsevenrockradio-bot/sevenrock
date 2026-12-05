<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ExternalNewsPublishedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $mailSubject,
        public string $greeting,
        public string $bodyLine,
        public string $publicUrl,
        public string $ctaLabel,
        public bool $isBriefNotice = false,
        public ?string $promoInviteBlock = null,
        public string $readShareLine = 'Puedes leerla y compartirla aquí:',
        public string $closingLine = 'Gracias por compartir vuestro trabajo con nuestra radio. Seguimos atentos a vuestras novedades.'
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->mailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.external_news_published',
            text: 'emails.external_news_published_text',
        );
    }
}

