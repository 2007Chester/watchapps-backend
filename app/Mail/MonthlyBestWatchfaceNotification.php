<?php

namespace App\Mail;

use App\Models\User;
use App\Models\Watchface;
use App\Mail\Concerns\HasMarketingEmailHeaders;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class MonthlyBestWatchfaceNotification extends Mailable
{
    use HasMarketingEmailHeaders;

    use Queueable, SerializesModels;

    public function __construct(
        public Watchface $watchface,
        public User $developer,
        public string $periodLabel,
        public string $imageUrl
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Лучший циферблат месяца: '.($this->watchface->title ?: 'WatchApps'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.monthly-best-watchface',
            text: 'emails.monthly-best-watchface-text',
            with: [
                'watchface' => $this->watchface,
                'developer' => $this->developer,
                'periodLabel' => $this->periodLabel,
                'imageUrl' => $this->imageUrl,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
