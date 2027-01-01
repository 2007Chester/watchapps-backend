<?php

namespace App\Mail;

use App\Mail\Concerns\HasMarketingEmailHeaders;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AppUpdateSborkaNotification extends Mailable
{
    use HasMarketingEmailHeaders;

    use Queueable, SerializesModels;

    public function __construct(
        public string $imageUrl,
        public string $ctaUrl = 'https://watchapps.ru/constructor'
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Новое в Watch Apps: раздел «Сборка»'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.app-update-sborka',
            with: [
                'imageUrl' => $this->imageUrl,
                'ctaUrl' => $this->ctaUrl,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
