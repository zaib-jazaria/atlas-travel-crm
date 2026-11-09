<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class UserAccessRequested extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $recipientName,
        public string $companyName,
        public string $roleName,
        public string $inviterName,
        public string $setupUrl,
        public ?string $agencyCode = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'You are invited to join '.$this->companyName);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.users.access-requested');
    }
}
