<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Enums\CodePurpose;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\VerificationCodeService;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_answers_the_same_for_unknown_numbers(): void
    {
        User::factory()->create(['phone' => '+963933123456']);

        $known = $this->postJson('/api/v1/auth/password/forgot', ['phone' => '0933123456'])->assertStatus(202);
        $unknown = $this->postJson('/api/v1/auth/password/forgot', ['phone' => '0944000000'])->assertStatus(202);

        $this->assertSame($known->json('data'), $unknown->json('data'));
        $this->assertCount(1, $this->sms()->messages, 'only the real account gets an SMS');
        $this->assertSame('+963933123456', $this->sms()->messages[0]['to']);

        // A second request inside the cooldown still looks the same (no 429 that would reveal the account).
        $this->postJson('/api/v1/auth/password/forgot', ['phone' => '0933123456'])
            ->assertStatus(202)
            ->assertJsonPath('data', $unknown->json('data'));
    }

    public function test_reset_sets_the_password_and_signs_out_every_device(): void
    {
        $user = User::factory()->unverified()->create(['phone' => '+963933123456', 'password' => 'oldpass123']);
        $oldToken = $user->createToken('phone')->plainTextToken;

        $this->postJson('/api/v1/auth/password/forgot', ['phone' => '0933123456'])->assertStatus(202);
        $code = $this->sms()->lastCodeFor('+963933123456');

        // A reset never signs in: no token, and money is held for 24 hours.
        $this->postJson('/api/v1/auth/password/reset', [
            'phone' => '0933 123 456',
            'code' => $code,
            'password' => 'newpass123',
        ])->assertOk()->assertJsonMissingPath('data.token');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer $oldToken"])->assertUnauthorized();

        $this->postJson('/api/v1/auth/login', ['phone' => '0933123456', 'password' => 'oldpass123'])->assertStatus(401);
        $this->travel(61)->seconds(); // past the SMS resend cooldown
        $headers = $this->signIn($user, 'newpass123');
        $this->getJson('/api/v1/auth/me', $headers)
            ->assertOk()
            ->assertJsonPath('data.security_hold_until', fn ($v) => $v !== null);

        // Getting the SMS proves the number, and the reset is audited without the password.
        $this->assertNotNull($user->fresh()->phone_verified_at);
        $this->assertTrue($user->fresh()->onSecurityHold());
        $entry = AuditLog::where('action', 'auth.password_reset')->firstOrFail();
        $this->assertStringNotContainsString('newpass123', json_encode($entry->properties));

        // The code was single use.
        $this->postJson('/api/v1/auth/password/reset', ['phone' => '0933123456', 'code' => $code, 'password' => 'another123'])
            ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
    }

    public function test_a_code_only_works_for_its_own_purpose(): void
    {
        $user = User::factory()->unverified()->create(['phone' => '+963933123456']);
        $code = $this->app->make(VerificationCodeService::class)->send($user->phone, CodePurpose::Login);

        $this->postJson('/api/v1/auth/password/reset', ['phone' => '0933123456', 'code' => $code, 'password' => 'newpass123'])
            ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
    }

    public function test_reset_for_an_unknown_number_looks_like_a_wrong_code(): void
    {
        $this->postJson('/api/v1/auth/password/reset', ['phone' => '0944000000', 'code' => '123456', 'password' => 'newpass123'])
            ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
    }

    public function test_change_password_checks_the_current_one_and_keeps_only_this_device(): void
    {
        $user = User::factory()->create(['password' => 'oldpass123']);
        $other = $user->createToken('laptop')->plainTextToken;
        $current = $user->createToken('phone')->plainTextToken;
        $headers = ['Authorization' => "Bearer $current"];

        $this->postJson('/api/v1/auth/password/change', ['current_password' => 'wrong12345', 'password' => 'newpass123'], $headers)
            ->assertStatus(422)
            ->assertJsonPath('error.details.current_password.0', 'كلمة المرور الحالية غير صحيحة.');

        $this->postJson('/api/v1/auth/password/change', ['current_password' => 'oldpass123', 'password' => 'oldpass123'], $headers)
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['password']]]);

        $this->postJson('/api/v1/auth/password/change', ['current_password' => 'oldpass123', 'password' => 'newpass123'], $headers)
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me', $headers)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer $other"])->assertUnauthorized();
        $this->assertTrue(AuditLog::where('action', 'auth.password_changed')->exists());
    }

    public function test_profile_update_changes_only_safe_fields(): void
    {
        $user = User::factory()->create(['name' => 'قديم']);
        $headers = $this->asUser($user);

        $this->patchJson('/api/v1/auth/me', [
            'name' => '  اسم جديد ',
            'email' => 'New@Example.com',
            'locale' => 'en',
            'phone' => '+963944111222', // not editable here
            'status' => 'suspended',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.name', 'اسم جديد')
            ->assertJsonPath('data.email', 'new@example.com')
            ->assertJsonPath('data.locale', 'en')
            ->assertJsonPath('data.phone', $user->phone);

        $this->assertTrue($user->fresh()->isActive());
    }
}
