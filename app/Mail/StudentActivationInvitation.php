<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class StudentActivationInvitation extends Mailable
{
    public function __construct(
        #[\SensitiveParameter] private readonly string $activationUrl,
        private readonly int $expiresInMinutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Activate your SPS student account');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.student-activation', with: [
            'activationUrl' => $this->activationUrl,
            'expiresInMinutes' => $this->expiresInMinutes,
        ]);
    }
}
