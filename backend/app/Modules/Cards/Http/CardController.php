<?php

namespace App\Modules\Cards\Http;

use App\Modules\Cards\CardService;
use App\Modules\Cards\Models\Card;
use App\Shared\Exceptions\DomainException;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The customer's own cards. */
class CardController
{
    public function __construct(private readonly CardService $cards) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::ok(Card::where('user_id', $request->user()->id)->where('status', '!=', 'closed')->orderBy('id')->get()->map->toApi()->values(), [
            'enabled' => (bool) config('bank.cards.enabled'),
            'min_kyc_level' => (int) config('bank.cards.min_kyc_level'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['pin' => SyrianPhone::westernDigits(trim((string) $request->input('pin')))]);
        $pin = $request->validate(['pin' => ['required', 'string', 'digits:6']], ['pin.digits' => 'الرقم السري من 6 أرقام.'])['pin'];

        return ApiResponse::created($this->cards->issue($request->user(), $pin)->toApi());
    }

    public function status(Request $request, Card $card): JsonResponse
    {
        $this->own($request, $card);
        $action = $request->validate(['action' => ['required', 'in:freeze,unfreeze,close']])['action'];

        return ApiResponse::ok($this->cards->setStatus($card, $action, $request->user())->toApi());
    }

    public function transactions(Request $request, Card $card): JsonResponse
    {
        $this->own($request, $card);

        return ApiResponse::ok($card->transactions()->limit(50)->get()->map->toApi()->values());
    }

    private function own(Request $request, Card $card): void
    {
        if ($card->user_id !== $request->user()->id) {
            throw new DomainException('not_found', 'العنصر المطلوب غير موجود.', 404);
        }
    }
}
