<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\URL;

class EmailUnsubscribeService
{
    /**
     * Подписанная ссылка для List-Unsubscribe / футера письма.
     */
    public function signedUrl(User $user): string
    {
        return URL::signedRoute('email.unsubscribe', ['user' => $user->id]);
    }

    public function mailtoUnsubscribe(): string
    {
        $address = config('mail.from.address', 'noreply@watchapps.ru');

        return 'mailto:'.$address.'?subject='.rawurlencode('unsubscribe');
    }

    public function optOut(User $user): void
    {
        if ($user->email_marketing_opted_out_at === null) {
            $user->email_marketing_opted_out_at = now();
            $user->save();
        }
    }

    public function clearOptOut(User $user): void
    {
        if ($user->email_marketing_opted_out_at === null) {
            return;
        }

        $user->email_marketing_opted_out_at = null;
        $user->save();
    }

    public function isOptedOut(User $user): bool
    {
        return $user->email_marketing_opted_out_at !== null;
    }
}
