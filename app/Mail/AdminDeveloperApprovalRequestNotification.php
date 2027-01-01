<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AdminDeveloperApprovalRequestNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $developer)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Запрос на подтверждение разработчика');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.admin-developer-approval-request',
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
