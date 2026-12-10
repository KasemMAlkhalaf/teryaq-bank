<?php

namespace App\Modules\Identity\Http\Requests;

use App\Shared\Support\SyrianPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The signed-in user's own account: profile, password change, PIN. */
class AccountRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['code', 'pin', 'pin_confirmation', 'current_pin'] as $digits) {
            if ($this->has($digits)) {
                $this->merge([$digits => SyrianPhone::westernDigits(trim((string) $this->input($digits)))]);
            }
        }
        if ($this->has('name')) {
            $this->merge(['name' => trim((string) $this->input('name'))]);
        }
        if ($this->has('email')) {
            $this->merge(['email' => $this->filled('email') ? mb_strtolower(trim((string) $this->input('email'))) : null]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $pin = ['required', 'string', 'digits:6', 'confirmed'];

        return match (true) {
            $this->routeIs('*.pin.set') => [
                'pin' => $pin,
                'current_pin' => ['nullable', 'string', 'digits:6'],
            ],
            $this->routeIs('*.pin.reset') => [
                'code' => ['required', 'string', 'digits:6'],
                'pin' => $pin,
            ],
            $this->routeIs('*.password.change') => [
                'current_password' => ['required', 'string', 'max:72'],
                'password' => [...RegisterRequest::passwordRules(), 'different:current_password'],
            ],
            default => [ // profile
                'name' => ['sometimes', 'string', 'min:2', 'max:100'],
                'email' => ['sometimes', 'nullable', 'email:rfc', 'max:255', Rule::unique('users', 'email')->ignore($this->user()->id)],
                'locale' => ['sometimes', 'in:ar,en'],
            ],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.digits' => 'الرمز من 6 أرقام.',
            'pin.digits' => 'الرقم السري من 6 أرقام.',
            'pin.confirmed' => 'تأكيد الرقم السري غير مطابق.',
            'current_pin.digits' => 'الرقم السري من 6 أرقام.',
            'email.unique' => 'هذا البريد مسجّل مسبقاً.',
            'password.different' => 'اختر كلمة مرور مختلفة عن الحالية.',
            ...RegisterRequest::passwordMessages(),
        ];
    }
}
