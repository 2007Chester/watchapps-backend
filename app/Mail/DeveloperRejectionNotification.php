<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DeveloperRejectionNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $developer, public string $reason) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Заявка на аккаунт разработчика отклонена');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.developer-rejection',
            with: [
                'developer' => $this->developer,
                'reason' => $this->reason,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
