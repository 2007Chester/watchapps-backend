<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DeveloperApprovalNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $developer)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Ваш аккаунт разработчика подтвержден');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.developer-approval',
            with: [
                'developer' => $this->developer,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
