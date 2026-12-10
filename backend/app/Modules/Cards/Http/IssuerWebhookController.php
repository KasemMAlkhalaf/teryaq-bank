<?php

namespace App\Modules\Cards\Http;

use App\Modules\Cards\CardService;
use App\Modules\Merchants\Services\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/v1/card-issuer/events — the issuer partner asks us to approve
 * purchases and tells us about reversals. Only signed, recent requests are
 * accepted (same scheme as our own merchant webhooks: `Issuer-Signature:
 * t={unix},v1=HMAC-SHA256(secret, "{t}.{body}")`). The answer must be quick:
 * the cardholder is waiting at the till.
 */
class IssuerWebhookController
{
    public function __invoke(Request $request, CardService $cards): JsonResponse
    {
        $body = $request->getContent();
        if (! self::verify($request->header('Issuer-Signature'), $body, (string) config('bank.cards.webhook_secret'))) {
            return response()->json(['error' => ['code' => 'bad_signature', 'message' => 'Invalid signature.']], 401);
        }
        $event = json_decode($body, true) ?: [];
        $data = $event['data'] ?? [];

        return match ($event['type'] ?? null) {
            'authorization.request' => response()->json(['data' => $cards->authorize([
                'authorization_id' => (string) ($data['authorization_id'] ?? ''),
                'card_token' => (string) ($data['card_token'] ?? ''),
                'amount_minor' => (int) ($data['amount_minor'] ?? 0),
                'currency' => (string) ($data['currency'] ?? ''),
                'merchant_name' => (string) ($data['merchant_name'] ?? ''),
                'merchant_category' => $data['merchant_category'] ?? null,
            ])]),
            'authorization.reversal' => response()->json(['data' => ['status' => $cards->reverse((string) ($data['authorization_id'] ?? ''))->status]]),
            default => response()->json(['error' => ['code' => 'unknown_event', 'message' => 'Unknown event type.']], 422),
        };
    }

    public static function verify(?string $header, string $body, string $secret, int $tolerance = 300): bool
    {
        if ($header === null || $secret === '' || ! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m)) {
            return false;
        }
        if (abs(now()->getTimestamp() - (int) $m[1]) > $tolerance) {
            return false;
        }

        return hash_equals(Webhooks::signature($secret, (int) $m[1], $body), $header);
    }
}
