<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class UserModerationNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $action,
        public ?string $reason = null
    ) {
    }

    public function envelope(): Envelope
    {
        $subject = $this->action === 'banned'
            ? 'Ваш аккаунт заблокирован'
            : 'Ваш аккаунт разблокирован';

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.user-moderation',
            with: [
                'user' => $this->user,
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
