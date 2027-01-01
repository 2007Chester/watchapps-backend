<?php

namespace App\Mail;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DeveloperRevenuePayoutNotification extends Mailable
{
    use Queueable, SerializesModels;

    public string $monthPeriod;

    public function __construct(
        public User $developer,
        public string $monthKey,
    ) {
        $this->monthPeriod = Carbon::createFromFormat('Y-m', $monthKey)
            ->locale('ru')
            ->translatedFormat('F Y');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Выплата дохода с WatchApps',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.developer-revenue-payout',
            with: [
                'developer' => $this->developer,
                'monthPeriod' => $this->monthPeriod,
                'monthKey' => $this->monthKey,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
