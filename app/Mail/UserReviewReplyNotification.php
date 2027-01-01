<?php

namespace App\Mail;

use App\Models\WatchfaceRatingReply;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class UserReviewReplyNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public WatchfaceRatingReply $reply,
        public bool $updated = false
    ) {
    }

    public function envelope(): Envelope
    {
        $subject = $this->updated
            ? 'Обновлен ответ разработчика'
            : 'Ответ разработчика на ваш отзыв';

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.user-review-reply',
            with: [
                'reply' => $this->reply,
                'updated' => $this->updated,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
