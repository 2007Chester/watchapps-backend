<?php

namespace App\Mail;

use App\Models\User;
use App\Models\Watchface;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WatchfaceModerationNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Watchface $watchface,
        public User $developer,
        public string $action,
        public ?string $reason = null
    ) {
    }

    public function envelope(): Envelope
    {
        $subject = match ($this->action) {
            'banned' => 'Циферблат заблокирован модерацией',
            'unbanned' => 'Циферблат разблокирован',
            default => 'Статус модерации циферблата изменён',
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.watchface-moderation',
            with: [
                'watchface' => $this->watchface,
                'developer' => $this->developer,
                'action' => $this->action,
                'reason' => $this->reason,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
