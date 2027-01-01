<?php

namespace App\Mail;

use App\Models\Banner;
use App\Mail\Concerns\HasMarketingEmailHeaders;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class EditorChoiceBannerNotification extends Mailable
{
    use HasMarketingEmailHeaders;

    use Queueable, SerializesModels;

    public function __construct(
        public Banner $banner
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Выбор редакции: '.($this->banner->title ?: 'Новая подборка')
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.editor-choice-banner',
            with: [
                'banner' => $this->banner,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
