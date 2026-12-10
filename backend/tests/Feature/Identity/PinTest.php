<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Services\PinService;
use App\Shared\Audit\AuditLog;
use App\Shared\Exceptions\DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PinTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_pin_is_set_hashed_and_changing_it_needs_the_current_one(): void
    {
        $user = $this->customerWithWallet();
        $headers = $this->asUser($user);

        $this->postJson('/api/v1/me/pin', ['pin' => '٢٤٦٨١٠', 'pin_confirmation' => '246810'], $headers)->assertOk();
        $user->refresh();
        $this->assertTrue($user->hasPin());
        $this->assertNotSame('246810', $user->pin_hash);
        $this->getJson('/api/v1/auth/me', $headers)->assertJsonPath('data.pin_set', true)->assertJsonMissingPath('data.pin_hash');

        $this->postJson('/api/v1/me/pin', ['pin' => '135792', 'pin_confirmation' => '135792'], $headers)
            ->assertStatus(422)->assertJsonPath('error.code', 'current_pin_required');
        $this->postJson('/api/v1/me/pin', ['pin' => '135792', 'pin_confirmation' => '135792', 'current_pin' => '111222'], $headers)
            ->assertStatus(422)->assertJsonPath('error.code', 'pin_invalid');
        $this->postJson('/api/v1/me/pin', ['pin' => '135792', 'pin_confirmation' => '135792', 'current_pin' => '246810'], $headers)->assertOk();

        $this->assertSame(['auth.pin_set', 'auth.pin_changed'], AuditLog::where('action', 'like', 'auth.pin%')->orderBy('id')->pluck('action')->all());
        // The PIN never reaches the audit log.
        $this->assertStringNotContainsString('246810', AuditLog::all()->toJson());
    }

    public function test_weak_and_mistyped_pins_are_refused(): void
    {
        $headers = $this->asUser($this->customerWithWallet());

        foreach (['111111', '123456', '654321', '345678'] as $weak) {
            $this->postJson('/api/v1/me/pin', ['pin' => $weak, 'pin_confirmation' => $weak], $headers)
                ->assertStatus(422)->assertJsonPath('error.code', 'pin_weak');
        }
        $this->postJson('/api/v1/me/pin', ['pin' => '24681', 'pin_confirmation' => '24681'], $headers)
            ->assertStatus(422)->assertJsonPath('error.details.pin.0', 'الرقم السري من 6 أرقام.');
        $this->postJson('/api/v1/me/pin', ['pin' => '246810', 'pin_confirmation' => '246811'], $headers)
            ->assertStatus(422)->assertJsonPath('error.details.pin.0', 'تأكيد الرقم السري غير مطابق.');
    }

    public function test_five_wrong_pins_lock_it_and_the_lock_wins_even_over_the_right_pin(): void
    {
        $user = $this->customerWithWallet();
        $pins = app(PinService::class);
        $pins->set($user, '246810', null);

        foreach (range(4, 1, -1) as $left) {
            try {
                $pins->verify($user, '000001');
                $this->fail('A wrong PIN was accepted.');
            } catch (DomainException $e) {
                $this->assertSame('pin_invalid', $e->errorCode);
                $this->assertSame($left, $e->details['attempts_left']);
            }
        }
        try {
            $pins->verify($user, '000001');
        } catch (DomainException $e) {
            $this->assertSame('pin_locked', $e->errorCode);
            $this->assertSame(423, $e->status);
        }
        try {
            $pins->verify($user, '246810');
            $this->fail('A locked PIN was accepted.');
        } catch (DomainException $e) {
            $this->assertSame('pin_locked', $e->errorCode);
        }

        $this->travel(31)->minutes();
        $pins->verify($user, '246810');
        $this->assertSame(0, $user->fresh()->pin_failed_attempts);
        $this->assertTrue(AuditLog::where('action', 'auth.pin_locked')->exists());
    }

    public function test_a_forgotten_pin_is_reset_by_sms_and_starts_a_security_hold(): void
    {
        $user = $this->customerWithWallet();
        app(PinService::class)->set($user, '246810', null);
        $headers = $this->asUser($user);

        $this->postJson('/api/v1/me/pin/forgot', [], $headers)->assertOk();
        $code = $this->sms()->lastCodeFor($user->phone);

        $this->postJson('/api/v1/me/pin/reset', ['code' => '000000', 'pin' => '135792', 'pin_confirmation' => '135792'], $headers)
            ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
        $this->postJson('/api/v1/me/pin/reset', ['code' => $code, 'pin' => '135792', 'pin_confirmation' => '135792'], $headers)
            ->assertOk();

        $user->refresh();
        $this->assertTrue($user->onSecurityHold());
        $this->getJson('/api/v1/wallet', $headers)->assertJsonPath('data.security_hold_until', fn ($v) => $v !== null);
        app(PinService::class)->verify($user, '135792');

        $this->travel(25)->hours();
        $this->assertFalse($user->fresh()->onSecurityHold());
    }
}
