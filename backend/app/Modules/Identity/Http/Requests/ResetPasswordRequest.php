<?php

namespace App\Modules\Identity\Http\Requests;

use App\Shared\Support\SyrianPhone;
use Illuminate\Foundation\Http\FormRequest;

/** Password recovery: `forgot` sends {phone}; `reset` sends {phone, code, password}. */
class ResetPasswordRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['phone' => SyrianPhone::normalize($this->input('phone')) ?? $this->input('phone')]);
        if ($this->has('code')) {
            $this->merge(['code' => SyrianPhone::westernDigits(trim((string) $this->input('code')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = ['phone' => ['required', 'string', 'regex:'.SyrianPhone::PATTERN]];

        if ($this->routeIs('*.password.reset')) {
            $rules['code'] = ['required', 'string', 'digits:6'];
            $rules['password'] = RegisterRequest::passwordRules();
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'phone.regex' => 'رقم الموبايل السوري غير صحيح (مثال: 0912345678).',
            'code.digits' => 'الرمز من 6 أرقام.',
            ...RegisterRequest::passwordMessages(),
        ];
    }
}
