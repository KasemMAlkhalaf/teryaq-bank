<?php

namespace App\Modules\Cards\Http;

use App\Modules\Cards\CardService;
use App\Modules\Cards\Models\Card;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Staff: a customer's cards, and freezing one (compliance). */
class AdminCardsController
{
    public function __construct(private readonly CardService $cards) {}

    public function index(Request $request): JsonResponse
    {
        $userId = $request->validate(['user_id' => ['required', 'integer']])['user_id'];
        $cards = Card::where('user_id', $userId)->with('transactions')->orderBy('id')->get();

        return ApiResponse::ok($cards->map(fn (Card $c) => $c->toApi() + [
            'transactions' => $c->transactions->take(10)->map->toApi()->values(),
        ])->values());
    }

    public function status(Request $request, Card $card): JsonResponse
    {
        $action = $request->validate(['action' => ['required', 'in:freeze,unfreeze,close']])['action'];

        return ApiResponse::ok($this->cards->setStatus($card, $action, $request->user())->toApi());
    }
}
