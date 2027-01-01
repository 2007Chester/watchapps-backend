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

class EditorChoiceWatchfaceNotification extends Mailable
{
    use HasMarketingEmailHeaders;

    use Queueable, SerializesModels;

    public function __construct(
        public Watchface $watchface,
        public User $developer,
        public string $imageUrl,
        public ?int $campaignId = null
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Выбор редакции: '.($this->watchface->title ?: 'WatchApps'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.editor-choice-watchface',
            text: 'emails.editor-choice-watchface-text',
            with: [
                'watchface' => $this->watchface,
                'developer' => $this->developer,
                'imageUrl' => $this->imageUrl,
                'campaignId' => $this->campaignId,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
