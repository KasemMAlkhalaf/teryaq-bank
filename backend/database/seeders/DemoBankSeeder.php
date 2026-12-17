<?php

namespace Database\Seeders;

use App\Modules\Agents\AgentService;
use App\Modules\Bills\BillPaymentService;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AuthService;
use App\Modules\Kyc\KycService;
use App\Modules\Kyc\Models\KycSubmission;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Models\LedgerRequest;
use App\Modules\Ledger\Posting;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Modules\Ledger\Services\LedgerRequests;
use App\Modules\Ledger\Services\LedgerService;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantApiKey;
use App\Modules\Merchants\Services\MerchantService;
use App\Modules\Wallets\Services\RecipientResolver;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;

/**
 * Fictional demo data (تجريبي) for local development: staff for each role,
 * customers with wallets, and a few deposits posted through the real ledger.
 * Every password is Demo12345; customer 0999000011 has the PIN 246810.
 * Idempotent: running it again changes nothing.
 */
class DemoBankSeeder extends Seeder
{
    private const PASSWORD = 'Demo12345';

    public function run(): void
    {
        $staff = [
            ['+963999000001', 'مدير عام تجريبي', RoleName::SuperAdmin],
            ['+963999000002', 'موظف امتثال تجريبي', RoleName::Compliance],
            ['+963999000003', 'موظف مالية تجريبي', RoleName::Finance],
            ['+963999000004', 'موظف خدمة عملاء تجريبي', RoleName::Support],
        ];
        foreach ($staff as [$phone, $name, $role]) {
            $user = $this->user($phone, $name, verified: true);
            $user->assignRole($role);
        }

        $customers = [
            ['+963999000011', 'عميل تجريبي - رامي', 75_000_000],
            ['+963999000012', 'عميلة تجريبية - لينا', 120_000_000],
            ['+963999000013', 'عميل تجريبي - باسل', 0],
        ];

        $ledger = app(LedgerService::class);
        $accounts = app(LedgerAccounts::class);
        $settlement = $accounts->system('SYS-SETTLEMENT');

        foreach ($customers as $i => [$phone, $name, $deposit]) {
            $user = $this->user($phone, $name, verified: true);
            $user->assignRole(RoleName::Customer);
            $wallet = $accounts->openWallet($user);
            if ($deposit > 0) {
                $ledger->post(
                    EntryType::Deposit,
                    'إيداع نقدي تجريبي لدى وكيل',
                    [Posting::debit($settlement, $deposit), Posting::credit($wallet, $deposit)],
                    idempotencyKey: "demo-deposit-{$i}",
                    metadata: ['channel' => 'agent', 'demo' => true],
                );
            }
        }

        // A deposit entered twice by mistake, and its reversal: shows how the
        // ledger corrects without editing history.
        $rami = User::where('phone', '+963999000011')->first();
        $twice = $ledger->post(
            EntryType::Deposit,
            'إيداع تجريبي مكرر بالخطأ',
            [Posting::debit($settlement, 5_000_000), Posting::credit($rami->wallet, 5_000_000)],
            idempotencyKey: 'demo-deposit-duplicate',
            metadata: ['channel' => 'agent', 'demo' => true],
        );
        if (! JournalEntry::where('reverses_entry_id', $twice->id)->exists()) {
            $ledger->reverse($twice, 'إدخال مكرر (تجريبي)', idempotencyKey: 'demo-reversal-duplicate');
        }

        if (! $rami->hasPin()) {
            $rami->forceFill(['pin_hash' => Hash::make('246810'), 'pin_set_at' => now()])->save();
        }

        // Registered but never completed a sign-in: no confirmed number, no wallet.
        $this->user('+963999000014', 'عميل تجريبي غير مؤكَّد', verified: false)->assignRole(RoleName::Customer);

        $this->agentNetwork();
        $this->sampleTransfer();
        $this->pendingKyc();
        $this->merchants();
        $this->partnerKeys();
        $this->sampleBill();
    }

    /**
     * Public demo: the fixed keys Teryaq Market and Teryaq Taxi are configured
     * with (config bank.demo_partners). Skipped when they aren't set.
     */
    private function partnerKeys(): void
    {
        foreach (config('bank.demo_partners') as $name => $p) {
            if (empty($p['key']) || empty($p['webhook_secret']) || ! str_contains((string) $p['key'], '.')) {
                continue;
            }
            [$keyId, $secret] = explode('.', (string) $p['key'], 2);
            if (MerchantApiKey::where('key_id', $keyId)->exists()) {
                continue;
            }
            $owner = User::where('phone', $p['owner'])->firstOrFail();
            $merchant = Merchant::where('owner_user_id', $owner->id)->firstOrFail();
            (new MerchantApiKey)->forceFill([
                'merchant_id' => $merchant->id,
                'name' => "demo-{$name}",
                'key_id' => $keyId,
                'secret_hash' => MerchantApiKey::hashSecret($secret),
                'webhook_url' => $p['webhook_url'] ?: null,
                'webhook_secret' => $p['webhook_secret'],
                'created_by' => $owner->id,
            ])->save();
        }
    }

    /** Rami paid an electricity bill through the demo biller. */
    private function sampleBill(): void
    {
        $rami = User::where('phone', '+963999000011')->first();
        $bills = app(BillPaymentService::class);
        $due = $bills->inquire('demo-electricity', '10203042');
        $bills->pay($rami, 'demo-electricity', '10203042', $due->amountMinor, '246810', 'demo-bill-1');
    }

    /**
     * Two approved merchants: Teryaq Market (online; its API key is made by
     * the owner in the app and put in the market's .env) and a corner shop
     * with a printed QR. Owners' PIN: 135792.
     */
    private function merchants(): void
    {
        $compliance = User::where('phone', '+963999000002')->first();
        $service = app(MerchantService::class);
        foreach ([
            ['+963999000031', 'مالك تجريبي - ترياق ماركت', 'ترياق ماركت (تجريبي)', 'online'],
            ['+963999000032', 'مالك تجريبي - بقالة الحي', 'بقالة الحي (تجريبي)', 'grocery'],
            ['+963999000033', 'مالك تجريبي - ترياق تاكسي', 'ترياق تاكسي (تجريبي)', 'transport'],
            ['+963999000034', 'مالك تجريبي - جيم برو', 'جيم برو (تجريبي)', 'services'],
        ] as [$phone, $ownerName, $shop, $category]) {
            $owner = $this->user($phone, $ownerName, verified: true);
            $owner->assignRole(RoleName::Customer);
            app(LedgerAccounts::class)->openWallet($owner);
            $owner->forceFill(['kyc_level' => 2])->save();
            if (! $owner->hasPin()) {
                $owner->forceFill(['pin_hash' => Hash::make('135792'), 'pin_set_at' => now()])->save();
            }
            if (! Merchant::where('owner_user_id', $owner->id)->exists()) {
                $service->approve($compliance, $service->apply($owner, $shop, $category), null);
            }
        }
    }

    /**
     * An agent whose float was bought the proper way: finance asked, a
     * second person approved (two-person rule). Agent PIN: 135792.
     */
    private function agentNetwork(): void
    {
        $agentUser = $this->user('+963999000021', 'وكيل تجريبي - محل الأمانة', verified: true);
        $agentUser->assignRole(RoleName::Customer);
        app(LedgerAccounts::class)->openWallet($agentUser);
        $super = User::where('phone', '+963999000001')->first();
        $finance = User::where('phone', '+963999000003')->first();

        $float = $agentUser->agentWallet ?? app(AgentService::class)->register($agentUser, 'محل الأمانة للخدمات (تجريبي)', $super);
        if (! $agentUser->hasPin()) {
            $agentUser->forceFill(['pin_hash' => Hash::make('135792'), 'pin_set_at' => now()])->save();
        }

        if (! LedgerRequest::where('type', 'agent_float')->exists()) {
            $requests = app(LedgerRequests::class);
            $request = $requests->create($finance, 'agent_float', [
                'account' => $float->number, 'amount_minor' => 500_000_000, 'bank_receipt' => 'DEMO-0001',
            ], 'تمويل أولي لرصيد وكيل تجريبي');
            $requests->approve($super, $request, 'تمت مطابقة الإيصال (تجريبي)');
        }
    }

    /** Lina sends Rami 25,000 SYP, so both statements show a transfer. */
    private function sampleTransfer(): void
    {
        $lina = User::where('phone', '+963999000012')->first();
        $rami = User::where('phone', '+963999000011')->first();
        app(LedgerService::class)->post(
            EntryType::Transfer,
            'تحويل',
            [Posting::debit($lina->wallet, 2_500_000), Posting::credit($rami->wallet, 2_500_000)],
            idempotencyKey: 'demo-transfer-1',
            by: $lina,
            metadata: ['fee_minor' => 0, 'note' => 'حصة العشاء (تجريبي)', 'counterparty' => [
                'from' => ['name' => RecipientResolver::maskName($lina->name), 'wallet' => $lina->wallet->number],
                'to' => ['name' => RecipientResolver::maskName($rami->name), 'wallet' => $rami->wallet->number],
            ]],
        );
    }

    /** Basel has sent his ID for level 2: one item in the compliance queue. */
    private function pendingKyc(): void
    {
        $basel = User::where('phone', '+963999000013')->first();
        if (KycSubmission::where('user_id', $basel->id)->exists()) {
            return;
        }
        $files = [];
        foreach (['front' => 'ID FRONT', 'back' => 'ID BACK', 'selfie' => 'SELFIE'] as $kind => $label) {
            $files[$kind] = UploadedFile::fake()->createWithContent("$kind.png", self::demoPng("DEMO - $label"));
        }
        app(KycService::class)->submit($basel, [
            'id_type' => 'national_id',
            'id_number' => '00000000013',
            'full_name' => 'باسل تجريبي',
            'birth_date' => '1995-05-05',
        ], $files);
    }

    /** A grey card with a label, clearly not a real document. */
    private static function demoPng(string $label): string
    {
        $img = imagecreatetruecolor(600, 380);
        imagefill($img, 0, 0, imagecolorallocate($img, 220, 226, 224));
        imagestring($img, 5, 200, 180, $label, imagecolorallocate($img, 8, 80, 60));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private function user(string $phone, string $name, bool $verified): User
    {
        $user = User::firstOrNew(['phone' => $phone]);
        if (! $user->exists) {
            $user->fill(['name' => $name, 'password' => self::PASSWORD, 'locale' => 'ar']);
            $user->forceFill(['status' => User::STATUS_ACTIVE, 'kyc_level' => 0])->save();
        }
        if ($verified && $user->phone_verified_at === null) {
            // Same path as a real first sign-in (but customers' wallets are
            // opened above, after their role is set).
            app(AuthService::class)->markPhoneVerified($user);
        }

        return $user;
    }
}
