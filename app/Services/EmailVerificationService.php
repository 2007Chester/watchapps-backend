<?php

namespace App\Services;

use App\Mail\VerifyEmail;
use App\Models\EmailVerificationToken;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class EmailVerificationService
{
    public const RESEND_COOLDOWN_SECONDS = 60;

    /**
     * @return array{sent: bool, message: string, error_code: string|null, http_status: int}
     */
    public function send(User $user, string $baseUrl, bool $enforceCooldown = true): array
    {
        if ($user->email_verified_at) {
            return [
                'sent' => false,
                'message' => 'Email уже подтверждён.',
                'error_code' => 'already_verified',
                'http_status' => 422,
            ];
        }

        $cooldownKey = 'email_verification_resend:'.$user->id;
        if ($enforceCooldown && Cache::has($cooldownKey)) {
            $retryAfter = max(1, (int) Cache::get($cooldownKey.'_ttl', self::RESEND_COOLDOWN_SECONDS));

            return [
                'sent' => false,
                'message' => "Письмо уже отправлялось недавно. Повторите через {$retryAfter} сек.",
                'error_code' => 'cooldown',
                'http_status' => 429,
            ];
        }

        EmailVerificationToken::where('user_id', $user->id)->delete();

        $token = Str::random(64);
        EmailVerificationToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'created_at' => now(),
        ]);

        $verificationUrl = "{$baseUrl}/verify-email?token={$token}";

        try {
            Log::info('Attempting to send verification email', [
                'user_id' => $user->id,
                'email' => $user->email,
                'verification_url' => $verificationUrl,
                'mail_driver' => config('mail.default'),
                'smtp_host' => config('mail.mailers.smtp.host'),
            ]);

            Mail::to($user->email)->send(new VerifyEmail($user, $verificationUrl));

            Cache::put($cooldownKey, true, now()->addSeconds(self::RESEND_COOLDOWN_SECONDS));
            Cache::put($cooldownKey.'_ttl', self::RESEND_COOLDOWN_SECONDS, now()->addSeconds(self::RESEND_COOLDOWN_SECONDS));

            Log::info('Verification email sent successfully', [
                'user_id' => $user->id,
                'email' => $user->email,
            ]);

            return [
                'sent' => true,
                'message' => 'Письмо с подтверждением отправлено на ваш email.',
                'error_code' => null,
                'http_status' => 200,
            ];
        } catch (\Throwable $e) {
            Log::error('Failed to send verification email', [
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);

            return [
                'sent' => false,
                'message' => $this->mapMailErrorToUserMessage($e->getMessage()),
                'error_code' => $this->mapMailErrorToCode($e->getMessage()),
                'http_status' => $this->mapMailErrorToHttpStatus($e->getMessage()),
            ];
        }
    }

    public function mapMailErrorToUserMessage(string $errorMessage): string
    {
        if (str_contains($errorMessage, 'rate overlimit') || str_contains($errorMessage, 'Sender rate overlimit')) {
            return 'Сейчас недоступна отправка писем: исчерпан дневной лимит почтового сервера. Попробуйте позже (обычно после полуночи) или напишите в поддержку — мы подтвердим email вручную.';
        }

        if (str_contains($errorMessage, 'parol prilozheniya') ||
            str_contains($errorMessage, 'Application password is REQUIRED')) {
            return 'Ошибка почтового сервера. Обратитесь в поддержку.';
        }

        if (str_contains($errorMessage, 'Authentication failed') || str_contains($errorMessage, '535')) {
            return 'Ошибка аутентификации почтового сервера. Обратитесь в поддержку.';
        }

        if (str_contains($errorMessage, 'Connection') || str_contains($errorMessage, 'timeout')) {
            return 'Не удалось подключиться к почтовому серверу. Попробуйте позже.';
        }

        return 'Не удалось отправить письмо. Попробуйте позже.';
    }

    private function mapMailErrorToCode(string $errorMessage): string
    {
        if (str_contains($errorMessage, 'rate overlimit') || str_contains($errorMessage, 'Sender rate overlimit')) {
            return 'mail_rate_limit';
        }

        if (str_contains($errorMessage, 'Authentication failed') || str_contains($errorMessage, '535')) {
            return 'mail_auth_failed';
        }

        if (str_contains($errorMessage, 'Connection') || str_contains($errorMessage, 'timeout')) {
            return 'mail_connection_failed';
        }

        return 'mail_send_failed';
    }

    private function mapMailErrorToHttpStatus(string $errorMessage): int
    {
        if (str_contains($errorMessage, 'rate overlimit') || str_contains($errorMessage, 'Sender rate overlimit')) {
            return 503;
        }

        return 500;
    }
}
