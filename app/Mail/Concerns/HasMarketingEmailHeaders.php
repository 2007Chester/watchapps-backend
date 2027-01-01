<?php

namespace App\Mail\Concerns;

use Illuminate\Mail\Mailables\Headers;

trait HasMarketingEmailHeaders
{
    public function headers(): Headers
    {
        return new Headers(text: ['X-WatchApps-Marketing' => '1']);
    }
}
