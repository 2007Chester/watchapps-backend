<?php

namespace App\Mail;

use App\Mail\Concerns\HasMarketingEmailHeaders;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AdminAudienceBroadcastMail extends Mailable
{
    use HasMarketingEmailHeaders;

    use Queueable, SerializesModels;

    public function __construct(
        public string $title,
        public string $bodyText,
        public ?string $url = null,
        public ?string $imageUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->title,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.admin-audience-broadcast',
            text: 'emails.admin-audience-broadcast-text',
            with: [
                'title' => $this->title,
                'bodyText' => $this->bodyText,
                'url' => $this->url,
                'imageUrl' => $this->imageUrl,
                'logoUrl' => config('app.logo_url'),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
