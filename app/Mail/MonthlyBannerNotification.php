<?php

namespace App\Mail;

use App\Models\Banner;
use App\Mail\Concerns\HasMarketingEmailHeaders;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class MonthlyBannerNotification extends Mailable
{
    use HasMarketingEmailHeaders;

    use Queueable, SerializesModels;

    public function __construct(
        public Banner $banner,
        public Carbon $periodStart
    ) {}

    public function envelope(): Envelope
    {
        $monthLabel = $this->periodStart->locale('ru')->translatedFormat('F Y');

        return new Envelope(
            subject: "Подборка месяца: {$monthLabel}"
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.monthly-banner',
            with: [
                'banner' => $this->banner,
                'periodStart' => $this->periodStart,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
