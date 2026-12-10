<?php

namespace Tests\Feature\Merchants;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Merchants\Models\MerchantApiKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MerchantOnboardingTest extends TestCase
{
    use MerchantTestHelpers, RefreshDatabase;

    public function test_an_identity_checked_customer_applies_and_compliance_approves(): void
    {
        $level1 = $this->customerWithWallet();
        $this->postJson('/api/v1/merchants', ['name' => 'مطعم الياسمين', 'category' => 'food'], $this->asUser($level1))
            ->assertForbidden()->assertJsonPath('error.code', 'kyc_level_2_required');

        $owner = $this->customerWithWallet(0, ['kyc_level' => 2]);
        $id = $this->postJson('/api/v1/merchants', ['name' => 'مطعم الياسمين', 'category' => 'food'], $this->asUser($owner))
            ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.qr_payload', null)->json('data.id');
        $this->postJson('/api/v1/merchants', ['name' => 'ثاني', 'category' => 'food'], $this->asUser($owner))->assertStatus(409);

        $this->postJson("/api/v1/admin/merchants/$id/approve", [], $this->asUser($this->userWithRole(RoleName::Support)))->assertForbidden();
        $compliance = $this->asUser($this->userWithRole(RoleName::Compliance));
        $this->getJson('/api/v1/admin/merchants', $compliance)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.owner.kyc_level', 2);
        $this->postJson("/api/v1/admin/merchants/$id/approve", ['fee_bp' => 150], $compliance)
            ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.fee_bp', 150);

        $mine = $this->getJson('/api/v1/merchants/mine', $this->asUser($owner))
            ->assertOk()->assertJsonPath('data.wallet.balance_minor', 0);
        $this->assertSame('teryaqpay://m/'.$mine->json('data.code'), $mine->json('data.qr_payload'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'merchant.approved']);
    }

    public function test_api_keys_show_their_secret_once_and_are_checked_by_hash(): void
    {
        ['owner' => $owner, 'merchant' => $merchant] = $this->activeMerchant();
        $h = $this->asUser($owner);

        $this->postJson('/api/v1/merchants/mine/api-keys', ['name' => 'خادم', 'webhook_url' => 'http://insecure.test/x'], $h)
            ->assertStatus(422);
        $made = $this->postJson('/api/v1/merchants/mine/api-keys', ['name' => 'خادم المتجر', 'webhook_url' => 'https://shop.test/hooks'], $h)
            ->assertCreated()->json('data');
        $this->assertStringStartsWith($made['key_id'].'.', $made['secret']);
        $this->assertStringStartsWith('whsec_', $made['webhook_secret']);

        // Listed later without the secret, and only its hash is stored.
        $list = $this->getJson('/api/v1/merchants/mine/api-keys', $h)->assertOk();
        $this->assertStringNotContainsString(explode('.', $made['secret'])[1], $list->getContent());
        $this->assertNotSame(explode('.', $made['secret'])[1], MerchantApiKey::find($made['id'])->secret_hash);

        $this->getJson('/api/v1/merchant-api/payments', ['Authorization' => 'Bearer '.$made['secret']])->assertOk();
        $this->getJson('/api/v1/merchant-api/payments', ['Authorization' => 'Bearer '.$made['key_id'].'.wrong'])
            ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_api_key');
        $this->getJson('/api/v1/merchant-api/payments', $this->asUser($owner))->assertUnauthorized(); // a user token is not a key

        $this->deleteJson("/api/v1/merchants/mine/api-keys/{$made['id']}", [], $h)->assertOk();
        $this->getJson('/api/v1/merchant-api/payments', ['Authorization' => 'Bearer '.$made['secret']])->assertUnauthorized();

        // A suspended merchant's keys stop working.
        $compliance = $this->asUser($this->userWithRole(RoleName::Compliance));
        $other = $this->postJson('/api/v1/merchants/mine/api-keys', ['name' => 'ثاني'], $h)->json('data.secret');
        $this->postJson("/api/v1/admin/merchants/{$merchant->id}/suspend", ['reason' => 'شكاوى متكررة'], $compliance)->assertOk();
        $this->getJson('/api/v1/merchant-api/payments', ['Authorization' => "Bearer $other"])
            ->assertForbidden()->assertJsonPath('error.code', 'merchant_inactive');
    }
}
