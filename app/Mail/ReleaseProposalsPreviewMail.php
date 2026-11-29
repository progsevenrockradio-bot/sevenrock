<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

class ReleaseProposalsPreviewMail extends Mailable
{
    public function __construct(public readonly Collection $releases) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Vista previa: 3 nuevos lanzamientos pendientes · Seven Rock Radio');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.release-proposals-preview', with: ['releases' => $this->releases]);
    }
}
