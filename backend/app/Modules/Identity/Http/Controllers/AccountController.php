<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Http\Requests\AccountRequest;
use App\Modules\Identity\Http\Requests\ResetPasswordRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Identity\Services\AccountService;
use App\Modules\Identity\Services\PinService;
use App\Modules\Identity\Services\VerificationCodeService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Password recovery and change, transaction PIN, profile. */
class AccountController
{
    public function __construct(
        private readonly AccountService $account,
        private readonly PinService $pins,
        private readonly VerificationCodeService $codes,
    ) {}

    /** Always 202 with the same message, whether or not the number has an account. */
    public function forgotPassword(ResetPasswordRequest $request): JsonResponse
    {
        $code = $this->account->forgotPassword($request->validated('phone'));

        return $this->codeSent('إذا كان الرقم مسجّلاً فسيصله رمز لاستعادة كلمة المرور.', $code, 202);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $this->account->resetPassword(
            $request->validated('phone'),
            $request->validated('code'),
            $request->validated('password'),
        );

        $hours = (int) config('bank.security_hold_hours');

        return ApiResponse::ok(['message' => "تم تغيير كلمة المرور. سجّل الدخول من جديد. حفاظاً على أمانك لن تتمكن من إرسال أموال خلال {$hours} ساعة."]);
    }

    public function changePassword(AccountRequest $request): JsonResponse
    {
        $this->account->changePassword(
            $request->user(),
            $request->validated('current_password'),
            $request->validated('password'),
            $request->user()->currentAccessToken()?->getKey(),
        );

        return ApiResponse::ok(['message' => 'تم تغيير كلمة المرور، وسُجّل خروجك من باقي الأجهزة.']);
    }

    public function updateProfile(AccountRequest $request): JsonResponse
    {
        $user = $this->account->updateProfile($request->user(), $request->validated());

        return ApiResponse::ok(new UserResource($user->load('roles')));
    }

    public function setPin(AccountRequest $request): JsonResponse
    {
        $this->pins->set($request->user(), $request->validated('pin'), $request->validated('current_pin'));

        return ApiResponse::ok(['message' => 'تم حفظ الرقم السري للعمليات.']);
    }

    public function forgotPin(Request $request): JsonResponse
    {
        $code = $this->pins->sendResetCode($request->user());

        return $this->codeSent('أرسلنا رمز إعادة تعيين الرقم السري إلى رقمك.', $code);
    }

    public function resetPin(AccountRequest $request): JsonResponse
    {
        $this->pins->reset($request->user(), $request->validated('code'), $request->validated('pin'));
        $hours = (int) config('bank.security_hold_hours');

        return ApiResponse::ok(['message' => "تم تعيين الرقم السري. حفاظاً على أمانك لن تتمكن من إرسال أموال خلال {$hours} ساعة."]);
    }

    private function codeSent(string $message, ?string $code, int $status = 200): JsonResponse
    {
        $meta = [];
        if ($code !== null && $this->codes->exposesCodes()) {
            $meta['dev_code'] = $code; // local development only, see exposesCodes()
        }

        return ApiResponse::ok(['message' => $message], $meta, $status);
    }
}
