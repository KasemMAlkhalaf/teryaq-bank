<?php

namespace App\Modules\Merchants\Services;

use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantApiKey;
use App\Modules\Merchants\Models\WebhookDelivery;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Event notifications to merchants (ADR-9).
 *
 * - Rows are written inside the same transaction as the event, so an event
 *   is never lost and never sent for something that rolled back.
 * - They are sent right after the response ({@see flush()}), then retried by
 *   `webhooks:deliver` after 1m, 5m, 30m, 2h, 6h and 24h.
 * - Each request is signed: `Teryaq-Signature: t={unix},v1={hex}` where
 *   hex = HMAC-SHA256(webhook_secret, "{t}.{raw body}"). Receivers check it
 *   and refuse old timestamps; the event id makes duplicates detectable.
 */
class Webhooks
{
    /** @var list<int> deliveries to try after this request */
    private array $pending = [];

    /**
     * [key]: the API key that created the object, if any; otherwise every
     * active key of the merchant with a webhook URL.
     */
    public function emit(Merchant $merchant, ?int $keyId, string $event, array $data): void
    {
        $keys = MerchantApiKey::where('merchant_id', $merchant->id)
            ->whereNull('revoked_at')->whereNotNull('webhook_url')
            ->when($keyId, fn ($q) => $q->whereKey($keyId))
            ->get();

        foreach ($keys as $key) {
            $delivery = new WebhookDelivery;
            $delivery->forceFill([
                'merchant_id' => $merchant->id,
                'api_key_id' => $key->id,
                'event' => $event,
                'payload' => ['type' => $event, 'created_at' => now()->toIso8601String(), 'data' => $data],
                'url' => $key->webhook_url,
                'status' => 'pending',
                'next_attempt_at' => now(),
            ])->save();
            $this->pending[] = $delivery->id;
        }
    }

    /** Sends what this request produced (called when the app terminates). */
    public function flush(): void
    {
        $ids = $this->pending;
        $this->pending = [];
        if ($ids === []) {
            return; // most requests: nothing to send, no query
        }
        foreach (WebhookDelivery::whereKey($ids)->where('status', 'pending')->get() as $delivery) {
            $this->deliver($delivery);
        }
    }

    /** Retries everything due. Returns how many were attempted. */
    public function deliverDue(int $limit = 100): int
    {
        $due = WebhookDelivery::where('status', 'pending')->where('next_attempt_at', '<=', now())->orderBy('id')->limit($limit)->get();
        $due->each(fn ($d) => $this->deliver($d));

        return $due->count();
    }

    public function deliver(WebhookDelivery $delivery): void
    {
        $key = $delivery->apiKey;
        $body = json_encode(['id' => 'evt_'.$delivery->id] + $delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $t = now()->getTimestamp();

        $code = null;
        $error = null;
        try {
            $response = Http::timeout((int) config('bank.webhooks.timeout_seconds'))
                ->withHeaders([
                    'Teryaq-Event' => $delivery->event,
                    'Teryaq-Delivery' => 'evt_'.$delivery->id,
                    'Teryaq-Signature' => self::signature((string) $key->webhook_secret, $t, $body),
                    'User-Agent' => 'TeryaqBank-Webhooks/1',
                ])
                ->withBody($body, 'application/json')
                ->post($delivery->url);
            $code = $response->status();
            if ($response->successful()) {
                $delivery->forceFill([
                    'status' => 'delivered', 'attempts' => $delivery->attempts + 1, 'last_response_code' => $code,
                    'last_error' => null, 'delivered_at' => now(), 'next_attempt_at' => null,
                ])->save();

                return;
            }
            $error = "HTTP $code";
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 255);
        }

        $attempts = $delivery->attempts + 1;
        $schedule = config('bank.webhooks.retry_minutes');
        $give_up = $attempts > count($schedule);
        $delivery->forceFill([
            'status' => $give_up ? 'failed' : 'pending',
            'attempts' => $attempts,
            'last_response_code' => $code,
            'last_error' => $error,
            'next_attempt_at' => $give_up ? null : now()->addMinutes($schedule[$attempts - 1]),
        ])->save();
    }

    public static function signature(string $secret, int $timestamp, string $body): string
    {
        return "t=$timestamp,v1=".hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }
}
