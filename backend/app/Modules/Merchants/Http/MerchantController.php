<?php

namespace App\Modules\Merchants\Http;

use App\Modules\Identity\Services\PinService;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantApiKey;
use App\Modules\Merchants\Models\PaymentIntent;
use App\Modules\Merchants\Services\MerchantService;
use App\Modules\Merchants\Services\PaymentService;
use App\Shared\Exceptions\DomainException;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** /merchants/mine: the owner manages their business from the app. */
class MerchantController
{
    public function __construct(
        private readonly MerchantService $merchants,
        private readonly PaymentService $payments,
    ) {}

    public function apply(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'category' => ['required', Rule::in(array_keys(config('bank.merchants.categories')))],
        ]);

        return ApiResponse::created(self::present($this->merchants->apply($request->user(), $data['name'], $data['category'])));
    }

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::ok(self::present($this->mine($request)->load('wallet')));
    }

    public function payments(Request $request): JsonResponse
    {
        $page = PaymentIntent::where('merchant_id', $this->mine($request)->id)->with('entry')->orderByDesc('created_at')->paginate(25);

        return ApiResponse::ok(collect($page->items())->map->toApi()->values(), [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    /** "Receive": the customer opens it by touching the owner's phone or scanning its QR code. */
    public function requestPayment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'description' => ['nullable', 'string', 'max:140'],
        ]);
        $intent = $this->payments->create(
            $this->mine($request),
            null,
            $data + ['expires_in_minutes' => (int) config('bank.payments.app_ttl_minutes')],
            'app:'.$request->header('Idempotency-Key'),
            'app',
        );

        return ApiResponse::created($intent->toApi());
    }

    public function payment(Request $request, string $payment): JsonResponse
    {
        return ApiResponse::ok($this->findPayment($request, $payment)->load('entry')->toApi());
    }

    /** Only what was asked from the app: an order's request belongs to the shop's server. */
    public function cancelPayment(Request $request, string $payment): JsonResponse
    {
        $intent = $this->findPayment($request, $payment);
        if ($intent->source !== 'app') {
            throw new DomainException('payment_not_cancellable', 'هذا الطلب من نظام المتجر، ويُلغى منه.', 409);
        }

        return ApiResponse::ok($this->payments->cancel($intent)->toApi());
    }

    /** The owner refunds from the app (PIN). */
    public function refund(Request $request, string $payment): JsonResponse
    {
        $request->merge(['pin' => SyrianPhone::westernDigits(trim((string) $request->input('pin')))]);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'pin' => ['required', 'string', 'digits:6'],
        ]);
        app(PinService::class)->verify($request->user(), $data['pin']);
        $intent = $this->findPayment($request, $payment);
        $refund = $this->payments->refund($intent, (int) $data['amount_minor'], $data['reason'], (string) $request->header('Idempotency-Key'));

        return ApiResponse::created($refund->load('entry')->toApi());
    }

    public function settlement(Request $request): JsonResponse
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date']
            ?? now(config('bank.timezone'))->toDateString();

        return ApiResponse::ok($this->merchants->settlement($this->mine($request)->load('wallet'), $date));
    }

    public function payout(Request $request): JsonResponse
    {
        $request->merge(['pin' => SyrianPhone::westernDigits(trim((string) $request->input('pin')))]);
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1'], 'pin' => ['required', 'string', 'digits:6']]);
        $entry = $this->merchants->payout($request->user(), $this->mine($request)->load('wallet'), (int) $data['amount_minor'], $data['pin'], (string) $request->header('Idempotency-Key'));

        return ApiResponse::created(['reference' => $entry->reference, 'amount_minor' => (int) $data['amount_minor'], 'posted_at' => $entry->posted_at->toIso8601String()]);
    }

    public function keys(Request $request): JsonResponse
    {
        return ApiResponse::ok($this->mine($request)->apiKeys()->orderByDesc('id')->get()->map(fn ($k) => self::presentKey($k))->values());
    }

    public function createKey(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'webhook_url' => ['nullable', 'url:http,https', 'max:255'],
        ]);
        $made = $this->merchants->createKey($request->user(), $this->mine($request), $data['name'], $data['webhook_url'] ?? null);

        return ApiResponse::created(self::presentKey($made['key']) + [
            // Shown once. Store them on your server; we keep only a hash of the secret.
            'secret' => $made['secret'],
            'webhook_secret' => $made['webhook_secret'],
        ]);
    }

    public function revokeKey(Request $request, int $key): JsonResponse
    {
        $row = MerchantApiKey::where('merchant_id', $this->mine($request)->id)->findOrFail($key);

        return ApiResponse::ok(self::presentKey($this->merchants->revokeKey($request->user(), $row)));
    }

    private function mine(Request $request): Merchant
    {
        return Merchant::where('owner_user_id', $request->user()->id)->first()
            ?? throw new DomainException('merchant_not_found', 'لا يوجد حساب تاجر لهذا المستخدم.', 404);
    }

    /** Another merchant's payment is simply not found. */
    private function findPayment(Request $request, string $id): PaymentIntent
    {
        return PaymentIntent::where('merchant_id', $this->mine($request)->id)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    public static function present(Merchant $m): array
    {
        return [
            'id' => $m->id,
            'name' => $m->name,
            'category' => $m->category,
            'category_label' => config("bank.merchants.categories.{$m->category}"),
            'code' => $m->code,
            'qr_payload' => $m->isActive() ? $m->qrPayload() : null,
            'status' => $m->status,
            'status_label' => Merchant::STATUS_LABELS[$m->status],
            'status_reason' => $m->status_reason,
            'fee_bp' => $m->fee_bp,
            'wallet' => $m->relationLoaded('wallet') && $m->wallet ? [
                'number' => $m->wallet->number, 'balance_minor' => $m->wallet->balance_minor, 'status' => $m->wallet->status->value,
            ] : null,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function presentKey(MerchantApiKey $k): array
    {
        return [
            'id' => $k->id,
            'name' => $k->name,
            'key_id' => $k->key_id,
            'secret_hint' => $k->key_id.'.'.Str::repeat('•', 8),
            'webhook_url' => $k->webhook_url,
            'last_used_at' => $k->last_used_at?->toIso8601String(),
            'revoked_at' => $k->revoked_at?->toIso8601String(),
            'created_at' => $k->created_at?->toIso8601String(),
        ];
    }
}
