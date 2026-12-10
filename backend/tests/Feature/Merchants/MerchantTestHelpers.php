<?php

namespace Tests\Feature\Merchants;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Services\MerchantService;
use Illuminate\Support\Str;

trait MerchantTestHelpers
{
    /**
     * An approved merchant (fee 1%) with an API key whose webhooks go to
     * https://shop.test/hooks.
     *
     * @return array{owner: User, merchant: Merchant, secret: string, webhook_secret: string}
     */
    protected function activeMerchant(string $name = 'متجر الاختبار'): array
    {
        $owner = $this->withPin($this->customerWithWallet(0, ['kyc_level' => 2]), '135792');
        $service = app(MerchantService::class);
        $merchant = $service->apply($owner, $name, 'online');
        $service->approve($this->userWithRole(RoleName::Compliance), $merchant, 100);
        $made = $service->createKey($owner, $merchant->fresh(), 'الخادم', 'https://shop.test/hooks');

        return ['owner' => $owner->fresh(), 'merchant' => $merchant->fresh(['wallet']), 'secret' => $made['secret'], 'webhook_secret' => $made['webhook_secret']];
    }

    /** Headers for a merchant server call. */
    protected function keyHeaders(string $secret, ?string $idempotencyKey = null): array
    {
        return ['Authorization' => "Bearer $secret", 'Idempotency-Key' => $idempotencyKey ?? (string) Str::uuid()];
    }
}
