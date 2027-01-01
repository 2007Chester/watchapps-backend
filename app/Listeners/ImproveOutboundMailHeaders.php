<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\EmailUnsubscribeService;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

/**
 * Улучшает доставляемость исходящих писем (Mail.ru / Gmail):
 * Reply-To, List-Id, List-Unsubscribe; для не-транзакционных — Precedence: bulk.
 */
class ImproveOutboundMailHeaders
{
    public function handle(MessageSending $event): ?bool
    {
        $email = $event->message;
        $headers = $email->getHeaders();

        $admin = config('mail.admin_address') ?: null;
        if (is_string($admin) && $admin !== '' && $email->getReplyTo() === []) {
            $email->replyTo(new Address(
                $admin,
                (string) config('mail.from.name', 'WatchApps')
            ));
        }

        if (! $headers->has('List-Id')) {
            $headers->addTextHeader('List-Id', 'Watch Apps <notifications.watchapps.ru>');
        }

        if (! $headers->has('X-Mailer')) {
            $headers->addTextHeader('X-Mailer', 'WatchApps');
        }

        if (! $headers->has('X-WatchApps-Marketing')) {
            return null;
        }
        $headers->remove('X-WatchApps-Marketing');

        $recipient = $email->getTo()[0] ?? null;
        $user = $recipient ? User::where('email', $recipient->getAddress())->first() : null;
        $service = app(EmailUnsubscribeService::class);
        if ($user && $service->isOptedOut($user)) {
            return false;
        }

        $url = $user ? $service->signedUrl($user) : $service->mailtoUnsubscribe();
        $headers->addTextHeader('List-Unsubscribe', '<'.$url.'>');
        if ($user) {
            $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }
        $headers->addTextHeader('Precedence', 'bulk');
        $headers->addTextHeader('X-Auto-Response-Suppress', 'OOF, AutoReply');

        if ($email->getHtmlBody() !== null) {
            $footer = '<p style="text-align:center;font-size:13px;padding:12px">'
                .'<a href="'.e($url).'">Отписаться от рассылки WatchApps</a></p>';
            $html = $email->getHtmlBody();
            $closingBody = strripos($html, '</body>');
            $email->html($closingBody === false ? $html.$footer : substr_replace($html, $footer, $closingBody, 0));
        }
        if ($email->getTextBody() !== null) {
            $email->text(rtrim($email->getTextBody())."\n\nОтписаться от рассылки WatchApps: ".$url."\n");
        }

        return null;
    }
}
