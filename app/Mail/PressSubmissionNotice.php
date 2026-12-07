<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class PressSubmissionNotice extends Mailable
{
    public function __construct(public string $noticeSubject, public string $noticeText) {}

    public function build(): static
    {
        return $this->subject($this->noticeSubject)->text('emails.press-submission-notice');
    }
}
