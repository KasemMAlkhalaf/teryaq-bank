<?php

namespace App\Modules\Identity\Http\Requests;

use App\Shared\Support\SyrianPhone;
use Illuminate\Foundation\Http\FormRequest;

/** auth/login {phone, password} and auth/login/verify {challenge_id, code}. */
class LoginRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => SyrianPhone::normalize($this->input('phone')) ?? $this->input('phone')]);
        }
        if ($this->has('code')) {
            $this->merge(['code' => SyrianPhone::westernDigits(trim((string) $this->input('code')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        if ($this->routeIs('*.login.verify')) {
            return [
                'challenge_id' => ['required', 'string', 'uuid'],
                'code' => ['required', 'string', 'digits:6'],
            ];
        }

        return [
            'phone' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string', 'max:72'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['code.digits' => 'الرمز من 6 أرقام.'];
    }
}
