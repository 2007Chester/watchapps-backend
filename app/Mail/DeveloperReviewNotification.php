<?php

namespace App\Mail;

use App\Models\WatchfaceRating;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DeveloperReviewNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public WatchfaceRating $rating,
        public bool $updated = false
    ) {
    }

    public function envelope(): Envelope
    {
        $subject = $this->updated
            ? 'Отзыв обновлен'
            : 'Новый отзыв на циферблат';

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.developer-review',
            with: [
                'rating' => $this->rating,
                'updated' => $this->updated,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
