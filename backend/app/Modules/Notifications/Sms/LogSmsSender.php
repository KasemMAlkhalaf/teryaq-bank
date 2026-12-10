<?php

namespace App\Modules\Notifications\Sms;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Development driver: writes the message to the application log instead of
 * sending it (storage/logs/laravel.log). Refuses to run in production, so a
 * missing provider is a loud failure there, not silently lost messages.
 */
class LogSmsSender implements SmsSender
{
    public function send(string $phone, string $message): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('SMS_DRIVER=log cannot be used in production. Configure a real SMS provider.');
        }

        Log::info('[sms:log] رسالة لم تُرسل فعلياً (وضع التطوير)', ['to' => $phone, 'message' => $message]);
    }

    public function deliversToPhones(): bool
    {
        return false;
    }
}
