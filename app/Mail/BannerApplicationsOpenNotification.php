<?php

namespace App\Mail;

use App\Models\Banner;
use App\Support\BannerApplicationsNotice;
use App\Mail\Concerns\HasMarketingEmailHeaders;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BannerApplicationsOpenNotification extends Mailable
{
    use HasMarketingEmailHeaders;

    use Queueable, SerializesModels;

    public function __construct(
        public Banner $banner
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: BannerApplicationsNotice::title($this->banner)
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.banner-applications-open',
            text: 'emails.banner-applications-open-text',
            with: [
                'banner' => $this->banner,
                'title' => BannerApplicationsNotice::title($this->banner),
                'bodyText' => BannerApplicationsNotice::body($this->banner),
                'applyUrl' => BannerApplicationsNotice::APPLY_URL,
            ],
        );
    }
}
