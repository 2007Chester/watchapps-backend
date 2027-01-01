<?php

namespace App\Mail;

use App\Models\User;
use App\Models\Watchface;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WatchfaceUpdateNotification extends Mailable
{
    use Queueable, SerializesModels;

    public Watchface $watchface;

    public User $developer;

    public function __construct(Watchface $watchface, User $developer)
    {
        $this->watchface = $watchface;
        $this->developer = $developer;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Доступно обновление: '.$this->watchface->title,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.watchface-update',
            with: [
                'watchface' => $this->watchface,
                'developer' => $this->developer,
            ],
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
