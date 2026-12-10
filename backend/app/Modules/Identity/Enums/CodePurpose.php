<?php

namespace App\Modules\Identity\Enums;

/**
 * What a one-time SMS code is for. A code only works for its own purpose.
 * The number is confirmed by the first completed sign-in (a Login code).
 */
enum CodePurpose: string
{
    case Login = 'login';
    case PasswordReset = 'password_reset';
    case PinReset = 'pin_reset';

    public function message(string $code, int $minutes): string
    {
        return match ($this) {
            self::Login => "رمز الدخول إلى ترياق بنك: {$code}\nصالح {$minutes} دقائق. لن نطلبه منك أبداً باتصال أو رسالة؛ لا تشاركه مع أحد.",
            self::PasswordReset => "رمز استعادة كلمة المرور في ترياق بنك: {$code}\nصالح {$minutes} دقائق. إذا لم تطلبه فتواصل معنا فوراً.",
            self::PinReset => "رمز تغيير الرقم السري للعمليات في ترياق بنك: {$code}\nصالح {$minutes} دقائق. إذا لم تطلبه فتواصل معنا فوراً.",
        };
    }
}
