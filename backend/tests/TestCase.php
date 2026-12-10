<?php

namespace Tests;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Posting;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Modules\Ledger\Services\LedgerService;
use App\Modules\Notifications\Sms\ArraySmsSender;
use App\Modules\Notifications\Sms\SmsSender;
use Database\Seeders\EssentialsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    /** Every test database starts with the real roles, permissions and system accounts. */
    protected $seed = true;

    protected $seeder = EssentialsSeeder::class;

    /**
     * Refuse to run against anything but a *_test database: RefreshDatabase
     * wipes whatever it's pointed at.
     */
    protected function setUpTraits()
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (! str_ends_with($database, '_test')) {
            throw new \RuntimeException("Tests must run on a *_test database, not [$database]. Check phpunit.xml / the environment.");
        }

        return parent::setUpTraits();
    }

    /**
     * Every request authenticates from its own headers. Laravel's guard
     * otherwise remembers the user of the previous request in the same
     * test, so a request with other (or no) headers would run as them.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['auth']->forgetGuards();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function userWithRole(RoleName $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    /** A verified customer (KYC 1) with a wallet holding [balance] minor units. */
    protected function customerWithWallet(int $balance = 0, array $attributes = []): User
    {
        $user = $this->userWithRole(RoleName::Customer, ['kyc_level' => 1, ...$attributes]);
        $wallet = app(LedgerAccounts::class)->openWallet($user);
        if ($balance > 0) {
            $this->deposit($wallet, $balance);
        }

        return $user->fresh();
    }

    protected function deposit(LedgerAccount $wallet, int $amount, ?string $key = null): JournalEntry
    {
        return app(LedgerService::class)->post(
            EntryType::Deposit,
            'إيداع اختبار',
            [Posting::debit($this->system('SYS-SETTLEMENT'), $amount), Posting::credit($wallet, $amount)],
            $key,
        );
    }

    /** Gives [user] the transaction PIN 246810. */
    protected function withPin(User $user, string $pin = '246810'): User
    {
        $user->forceFill(['pin_hash' => Hash::make($pin), 'pin_set_at' => now()])->save();

        return $user;
    }

    /** Headers for a money-moving call: auth + a fresh Idempotency-Key. */
    protected function moneyHeaders(User $user, ?string $key = null): array
    {
        return $this->asUser($user) + ['Idempotency-Key' => $key ?? (string) Str::uuid()];
    }

    protected function system(string $number): LedgerAccount
    {
        return app(LedgerAccounts::class)->system($number);
    }

    /** Headers for an API call as [user], with a real token. */
    protected function asUser(User $user): array
    {
        // The auth guard remembers the last user within one test; forget it
        // so this request really authenticates with the new token.
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    /**
     * Asserts the database refuses [$write]. Runs it in a savepoint: in
     * PostgreSQL a failed statement aborts the surrounding transaction, which
     * would make every later check in the test fail (or pass) for the wrong
     * reason.
     */
    protected function assertDatabaseRejects(callable $write): void
    {
        try {
            DB::transaction($write);
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted a write it should have refused.');
    }

    /** The test SMS driver (SMS_DRIVER=array in phpunit.xml): read what was "sent". */
    protected function sms(): ArraySmsSender
    {
        return $this->app->make(SmsSender::class);
    }

    /**
     * Signs [user] in the way the apps do (password, then the SMS code) and
     * returns the auth headers.
     */
    protected function signIn(User $user, string $password = 'password'): array
    {
        $challenge = $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => $password])
            ->assertStatus(202)->json('data.challenge_id');
        $token = $this->postJson('/api/v1/auth/login/verify', [
            'challenge_id' => $challenge,
            'code' => $this->sms()->lastCodeFor($user->phone),
        ])->assertOk()->json('data.token');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => "Bearer $token"];
    }
}
