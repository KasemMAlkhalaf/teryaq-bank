<?php

namespace App\Modules\Notifications\Sms;

/**
 * Sends one text message. No SMS provider is assumed for Syria: a real
 * provider is added as another implementation and selected with SMS_DRIVER.
 * Until then, `log` (development) and `array` (tests) are the only drivers.
 */
interface SmsSender
{
    /** [$phone] is E.164 (+9639XXXXXXXX). Throws if the message can't be sent. */
    public function send(string $phone, string $message): void;

    /** Whether messages really reach phones (false for log/array). */
    public function deliversToPhones(): bool;
}
