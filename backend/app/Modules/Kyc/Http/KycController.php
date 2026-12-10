<?php

namespace App\Modules\Kyc\Http;

use App\Modules\Kyc\KycService;
use App\Modules\Kyc\Models\KycSubmission;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The customer's own identity verification. */
class KycController
{
    public function __construct(private readonly KycService $kyc) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $last = KycSubmission::where('user_id', $user->id)->latest('id')->first();

        return ApiResponse::ok([
            'level' => (int) $user->kyc_level,
            'label' => config("bank.kyc.levels.{$user->kyc_level}.label_ar"),
            'next_level_limits' => config('bank.kyc.levels.'.min(3, (int) $user->kyc_level + 1)),
            'submission' => $last ? [
                'id' => $last->id,
                'status' => $last->status,
                'status_label' => KycSubmission::STATUS_LABELS[$last->status],
                'id_type' => $last->id_type,
                'rejection_reason' => $last->rejection_reason,
                'submitted_at' => $last->created_at->toIso8601String(),
            ] : null,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['id_number' => SyrianPhone::westernDigits(trim((string) $request->input('id_number')))]);
        $max = (int) config('bank.kyc_documents.max_kb');
        $data = $request->validate([
            'id_type' => ['required', Rule::in(array_keys(KycSubmission::ID_TYPES))],
            'id_number' => ['required', 'string', 'regex:/^[A-Za-z0-9]{6,20}$/'],
            'full_name' => ['required', 'string', 'min:5', 'max:150'],
            'birth_date' => ['required', 'date', 'before:-18 years', 'after:1900-01-01'],
            'front' => ['required', 'file', "max:$max"],
            'back' => ['required_if:id_type,national_id', 'nullable', 'file', "max:$max"],
            'selfie' => ['required', 'file', "max:$max"],
        ], [
            'id_number.regex' => 'رقم الوثيقة غير صحيح.',
            'birth_date.before' => 'يجب أن يكون عمرك 18 سنة على الأقل.',
            'back.required_if' => 'أرفق صورة ظهر البطاقة الشخصية.',
        ]);

        $files = array_filter(['front' => $request->file('front'), 'back' => $request->file('back'), 'selfie' => $request->file('selfie')]);
        $submission = $this->kyc->submit($request->user(), $data, $files);

        return ApiResponse::created([
            'id' => $submission->id,
            'status' => $submission->status,
            'status_label' => KycSubmission::STATUS_LABELS[$submission->status],
            'message' => 'استلمنا وثائقك. سنراجعها ونبلغك بالنتيجة.',
        ]);
    }
}
