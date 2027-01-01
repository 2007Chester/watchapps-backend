<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EmailUnsubscribeService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class EmailUnsubscribeController extends Controller
{
    public function __invoke(Request $request, User $user, EmailUnsubscribeService $service): Response
    {
        if ($request->isMethod('post')) {
            $service->optOut($user);
            if ($request->input('List-Unsubscribe') === 'One-Click') {
                return response('OK', 200)->header('Content-Type', 'text/plain; charset=UTF-8');
            }
        }

        $settingsUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/').'/settings';

        return response()
            ->view('emails.unsubscribed', [
                'settingsUrl' => $settingsUrl,
                'email' => $user->email,
                'optedOut' => $service->isOptedOut($user),
                'unsubscribeUrl' => $request->fullUrl(),
            ])
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
