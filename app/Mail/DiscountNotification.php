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

class DiscountNotification extends Mailable
{
    use HasMarketingEmailHeaders;

    use Queueable, SerializesModels;

    public Watchface $watchface;

    public User $developer;

    public ?string $imageUrl;

    /**
     * Create a new message instance.
     */
    public function __construct(Watchface $watchface, User $developer, ?string $imageUrl = null)
    {
        $this->watchface = $watchface;
        $this->developer = $developer;
        $this->imageUrl = $imageUrl;
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $typeName = match ($this->watchface->type) {
            'watchface' => 'циферблат',
            'app' => 'приложение',
            'game' => 'игра',
            default => 'циферблат',
        };

        $developerName = $this->developer->brand_name ?? $this->developer->name ?? 'Разработчик';
        $discountPercent = $this->watchface->discount_percent ??
            (($this->watchface->price - $this->watchface->discount_price) / $this->watchface->price * 100);

        return new Envelope(
            subject: "Скидка {$discountPercent}% на {$typeName} от {$developerName}: {$this->watchface->title}",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.discount',
            text: 'emails.discount-text',
            with: [
                'watchface' => $this->watchface,
                'developer' => $this->developer,
                'imageUrl' => $this->imageUrl,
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
