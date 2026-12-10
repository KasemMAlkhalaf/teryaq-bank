<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_sends_a_code_and_the_first_sign_in_confirms_the_number_and_opens_a_wallet(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'سارة',
            'phone' => '٠٩٣٣ ١٢٣ ٤٥٦', // Arabic digits, spaces
            'password' => 'secret123',
        ]);

        // No token yet: registration only opens a sign-in challenge.
        $response->assertCreated()
            ->assertJsonMissingPath('data.token')
            ->assertJsonPath('data.sent_to', '•••• ••• 456')
            ->assertJsonPath('data.code_sent', true);
        $user = User::where('phone', '+963933123456')->firstOrFail();
        $this->assertSame(0, $user->kyc_level);
        $this->assertNull($user->wallet);

        $code = $this->sms()->lastCodeFor('+963933123456');
        $this->assertSame($code, $response->json('meta.dev_code')); // testing env, no real SMS provider

        $token = $this->postJson('/api/v1/auth/login/verify', ['challenge_id' => $response->json('data.challenge_id'), 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.roles', ['customer'])
            ->assertJsonPath('data.user.phone_verified', true)
            ->assertJsonPath('data.user.kyc.level', 1)
            ->assertJsonPath('data.user.pin_set', false)
            ->assertJsonMissingPath('data.user.password')
            ->json('data.token');

        $this->getJson('/api/v1/wallet', ['Authorization' => "Bearer $token"])
            ->assertOk()
            ->assertJsonPath('data.balance_minor', 0)
            ->assertJsonPath('data.kyc.level', 1);
        $this->assertSame(
            ['auth.phone_verified', 'account.opened', 'auth.login'],
            AuditLog::orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_register_errors_use_the_standard_shape(): void
    {
        User::factory()->create(['phone' => '+963933123456']);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'x',
            'phone' => '0933123456',
            'password' => 'short',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['message', 'details' => ['name', 'phone', 'password']]])
            ->assertJsonPath('error.details.phone.0', 'هذا الرقم مسجّل مسبقاً.');
    }

    public function test_the_password_alone_never_gives_a_token(): void
    {
        $user = User::factory()->create(['phone' => '+963933123456', 'password' => 'secret123']);

        $this->postJson('/api/v1/auth/login', ['phone' => '+963 933 123 456', 'password' => 'secret123'])
            ->assertStatus(202)
            ->assertJsonMissingPath('data.token')
            ->assertJsonStructure(['data' => ['challenge_id', 'expires_at', 'sent_to']]);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertStringContainsString('رمز الدخول إلى ترياق بنك', $this->sms()->messages[0]['message']);
    }

    public function test_login_gives_one_answer_for_unknown_number_and_wrong_password(): void
    {
        User::factory()->create(['phone' => '+963933123456', 'password' => 'secret123']);

        $wrong = $this->postJson('/api/v1/auth/login', ['phone' => '0933123456', 'password' => 'nope12345']);
        $unknown = $this->postJson('/api/v1/auth/login', ['phone' => '0944000000', 'password' => 'nope12345']);

        $wrong->assertStatus(401)->assertJsonPath('error.code', 'invalid_credentials');
        $this->assertSame($wrong->json(), $unknown->json());
        $this->assertSame([], $this->sms()->messages); // no SMS without the right password
    }

    public function test_a_challenge_needs_its_own_users_code_and_works_once(): void
    {
        $sara = User::factory()->create(['phone' => '+963933123456', 'password' => 'secret123']);
        $omar = User::factory()->create(['phone' => '+963944123456', 'password' => 'secret123']);

        $saraChallenge = $this->postJson('/api/v1/auth/login', ['phone' => $sara->phone, 'password' => 'secret123'])->json('data.challenge_id');
        $this->postJson('/api/v1/auth/login', ['phone' => $omar->phone, 'password' => 'secret123']);

        // Omar's code doesn't complete Sara's challenge.
        $this->postJson('/api/v1/auth/login/verify', ['challenge_id' => $saraChallenge, 'code' => $this->sms()->lastCodeFor($omar->phone)])
            ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');

        $code = $this->sms()->lastCodeFor($sara->phone);
        $this->postJson('/api/v1/auth/login/verify', ['challenge_id' => $saraChallenge, 'code' => $code])->assertOk();
        $this->postJson('/api/v1/auth/login/verify', ['challenge_id' => $saraChallenge, 'code' => $code])
            ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');

        // A made-up challenge looks the same as a wrong code.
        $this->postJson('/api/v1/auth/login/verify', ['challenge_id' => '0b0f4d5e-8a52-4a51-9a59-1c7e2b2b0d11', 'code' => '123456'])
            ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
    }

    public function test_challenges_expire(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        $challenge = $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'secret123'])->json('data.challenge_id');
        $code = $this->sms()->lastCodeFor($user->phone);

        $this->travel(6)->minutes();

        $this->postJson('/api/v1/auth/login/verify', ['challenge_id' => $challenge, 'code' => $code])
            ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
    }

    public function test_signing_in_again_within_a_minute_reuses_the_code_already_sent(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'secret123'])->assertStatus(202);
        $code = $this->sms()->lastCodeFor($user->phone);

        $second = $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'secret123'])
            ->assertStatus(202)
            ->assertJsonPath('data.code_sent', false);
        $this->assertCount(1, $this->sms()->messages);

        $this->postJson('/api/v1/auth/login/verify', ['challenge_id' => $second->json('data.challenge_id'), 'code' => $code])->assertOk();
    }

    public function test_logout_revokes_only_this_token_and_logout_all_revokes_every_token(): void
    {
        $user = User::factory()->create();
        $phone = $user->createToken('phone')->plainTextToken;
        $laptop = $user->createToken('laptop')->plainTextToken;

        $this->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer $phone"])->assertNoContent();
        $this->assertSame(1, $user->tokens()->count());
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/auth/logout-all', [], ['Authorization' => "Bearer $laptop"])->assertNoContent();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_tokens_expire_after_a_working_day(): void
    {
        $headers = $this->signIn(User::factory()->create(['password' => 'secret123']), 'secret123');
        $this->assertSame(720, (int) config('sanctum.expiration'));

        $this->travel(721)->minutes();

        $this->getJson('/api/v1/auth/me', $headers)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_a_suspended_account_is_locked_out_at_once(): void
    {
        $user = $this->userWithRole(RoleName::Customer, ['password' => 'secret123']);
        $headers = $this->asUser($user);
        $user->forceFill(['status' => User::STATUS_SUSPENDED])->save();

        $this->getJson('/api/v1/auth/me', $headers)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'account_suspended');
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'secret123'])
            ->assertForbidden();

        // suspend() also signs out every device.
        $user->unsuspend();
        $user->createToken('x');
        $user->suspend('اختبار');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_challenge_opened_before_a_suspension_can_not_be_completed(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        $challenge = $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'secret123'])->json('data.challenge_id');
        $user->suspend('اختبار');

        $this->postJson('/api/v1/auth/login/verify', ['challenge_id' => $challenge, 'code' => $this->sms()->lastCodeFor($user->phone)])
            ->assertStatus(422);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_login_is_rate_limited_per_phone(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'wrong1234']);
        }

        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'secret123'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'too_many_requests');
    }
}
