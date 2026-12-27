<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\NewRelease;
use App\Models\ReleaseDataRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

class ReleaseDataRequestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public NewRelease $newRelease,
        public ReleaseDataRequest $dataRequest,
        public string $completionUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address('press.sevenrockradio@gmail.com', 'Seven Rock Radio'),
            replyTo: [new Address('press.sevenrockradio@gmail.com', 'Seven Rock Radio')],
            subject: "Completa tu lanzamiento «{$this->newRelease->title}» en Seven Rock Radio [{$this->dataRequest->request_code}]",
        );
    }

    public function headers(): Headers
    {
        $headers = [
            'X-SevenRock-Request-Code' => $this->dataRequest->request_code,
            'X-SevenRock-Release-Id' => (string) $this->newRelease->id,
        ];

        if (filled($this->dataRequest->sent_message_id)) {
            $headers['Message-ID'] = $this->dataRequest->sent_message_id;
        }

        return new Headers(
            messageId: $this->dataRequest->sent_message_id ?: null,
            text: $headers,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.release-data-request',
        );
    }
}

