<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DeveloperOfferUpdatedNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $developer,
        public int $offerVersion
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Обновлен договор оферты для разработчиков');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.developer-offer-updated',
            with: [
                'developer' => $this->developer,
                'offerVersion' => $this->offerVersion,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
