<?php

namespace App\Modules\Notifications\Sms;

/** Test driver: keeps messages in memory so tests can read the code that was "sent". */
class ArraySmsSender implements SmsSender
{
    /** @var list<array{to: string, message: string}> */
    public array $messages = [];

    public function send(string $phone, string $message): void
    {
        $this->messages[] = ['to' => $phone, 'message' => $message];
    }

    public function deliversToPhones(): bool
    {
        return false;
    }

    /** The last 6-digit code sent to [$phone], or null. */
    public function lastCodeFor(string $phone): ?string
    {
        foreach (array_reverse($this->messages) as $sms) {
            if ($sms['to'] === $phone && preg_match('/\b(\d{6})\b/', $sms['message'], $m)) {
                return $m[1];
            }
        }

        return null;
    }
}
