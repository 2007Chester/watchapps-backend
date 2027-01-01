<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DeveloperModerationNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $developer,
        public string $action,
        public ?string $reason = null
    ) {
    }

    public function envelope(): Envelope
    {
        $subject = $this->action === 'banned'
            ? 'Ваш аккаунт разработчика заблокирован'
            : 'Ваш аккаунт разработчика разблокирован';

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.developer-moderation',
            with: [
                'developer' => $this->developer,
                'action' => $this->action,
                'reason' => $this->reason,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
