<?php

namespace App\Modules\Identity\Http\Requests;

use App\Shared\Support\SyrianPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'phone' => SyrianPhone::normalize($this->input('phone')) ?? $this->input('phone'),
            'email' => $this->filled('email') ? mb_strtolower(trim((string) $this->input('email'))) : null,
            'name' => trim((string) $this->input('name')),
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'phone' => ['required', 'string', 'regex:'.SyrianPhone::PATTERN, 'unique:users,phone'],
            'email' => ['nullable', 'email:rfc', 'max:255', 'unique:users,email'],
            'password' => self::passwordRules(),
            'locale' => ['nullable', 'in:ar,en'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'phone.regex' => 'رقم الموبايل السوري غير صحيح (مثال: 0912345678).',
            'phone.unique' => 'هذا الرقم مسجّل مسبقاً.',
            'email.unique' => 'هذا البريد مسجّل مسبقاً.',
            ...self::passwordMessages(),
        ];
    }

    /** The one password policy, used by registration, reset and change. */
    public static function passwordRules(): array
    {
        return ['required', 'string', Password::min(8)->letters()->numbers(), 'max:72'];
    }

    /** @return array<string, string> */
    public static function passwordMessages(string $field = 'password'): array
    {
        return [
            "$field.min" => 'كلمة المرور 8 أحرف على الأقل.',
            "$field.letters" => 'كلمة المرور يجب أن تحتوي حرفاً.',
            "$field.numbers" => 'كلمة المرور يجب أن تحتوي رقماً.',
        ];
    }
}
