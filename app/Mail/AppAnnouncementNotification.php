<?php

namespace App\Mail;

use App\Mail\Concerns\HasMarketingEmailHeaders;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AppAnnouncementNotification extends Mailable
{
    use HasMarketingEmailHeaders;

    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $features
     */
    public function __construct(
        public string $headline,
        public string $intro,
        public string $imageUrl,
        public string $ctaUrl,
        public string $ctaLabel = 'Открыть',
        public string $updateUrl = 'https://play.google.com/store/apps/details?id=com.watchapps.app',
        public string $updateLabel = 'Обновить приложение',
        public string $featuresTitle = '',
        public array $features = [],
        public string $footerNote = '',
        public string $imageAlt = 'Обновление Watch Apps',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->headline
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.app-announcement',
            text: 'emails.app-announcement-text',
            with: [
                'headline' => $this->headline,
                'intro' => $this->intro,
                'imageUrl' => $this->imageUrl,
                'imageAlt' => $this->imageAlt,
                'ctaUrl' => $this->ctaUrl,
                'ctaLabel' => $this->ctaLabel,
                'updateUrl' => $this->updateUrl,
                'updateLabel' => $this->updateLabel,
                'featuresTitle' => $this->featuresTitle,
                'features' => $this->features,
                'footerNote' => $this->footerNote,
                'logoUrl' => config('app.logo_url'),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
