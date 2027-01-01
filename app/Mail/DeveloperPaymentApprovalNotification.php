<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DeveloperPaymentApprovalNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $developer)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Платежные данные подтверждены');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.developer-payment-approval',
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
