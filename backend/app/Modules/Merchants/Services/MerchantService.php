<?php

namespace App\Modules\Merchants\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PinService;
use App\Modules\Ledger\Enums\AccountStatus;
use App\Modules\Ledger\Enums\AccountType;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Enums\Side;
use App\Modules\Ledger\Models\JournalEntry;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Posting;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Modules\Ledger\Services\LedgerService;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantApiKey;
use App\Modules\Wallets\Services\Limits;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Merchant lifecycle, API keys, payouts and the daily settlement report. */
class MerchantService
{
    private const CODE_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly Limits $limits,
        private readonly PinService $pins,
        private readonly Audit $audit,
    ) {}

    public function apply(User $owner, string $name, string $category): Merchant
    {
        if ((int) $owner->kyc_level < (int) config('bank.merchants.min_kyc_level')) {
            throw new DomainException('kyc_level_2_required', 'وثّق هويتك (المستوى 2) قبل فتح حساب تاجر.', 403);
        }
        if (Merchant::where('owner_user_id', $owner->id)->exists()) {
            throw new DomainException('merchant_exists', 'لديك حساب تاجر مسبقاً.', 409);
        }

        return DB::transaction(function () use ($owner, $name, $category) {
            $merchant = new Merchant;
            $merchant->forceFill([
                'owner_user_id' => $owner->id,
                'name' => $name,
                'category' => $category,
                'code' => $this->newCode(),
                'status' => 'pending',
                'fee_bp' => (int) config('bank.merchants.default_fee_bp'),
            ])->save();
            $this->audit->record('merchant.applied', $merchant, ['name' => $name], $owner);

            return $merchant;
        });
    }

    /** Approval opens the merchant wallet. [feeBp] overrides the default fee. */
    public function approve(User $actor, Merchant $merchant, ?int $feeBp): Merchant
    {
        if ($merchant->status !== 'pending') {
            throw new DomainException('merchant_not_pending', 'هذا الطلب ليس قيد المراجعة.', 409);
        }

        return DB::transaction(function () use ($actor, $merchant, $feeBp) {
            $wallet = new LedgerAccount;
            $wallet->forceFill([
                'number' => LedgerAccounts::nextWalletNumber(),
                'type' => AccountType::MerchantWallet,
                'name_ar' => $merchant->name,
                'owner_user_id' => $merchant->owner_user_id,
                'currency' => (string) config('bank.currency'),
                'normal_side' => Side::Credit,
                'status' => AccountStatus::Active,
                'allow_negative' => false,
                'balance_minor' => 0,
            ])->save();
            $merchant->forceFill([
                'status' => 'active',
                'wallet_id' => $wallet->id,
                'fee_bp' => $feeBp ?? $merchant->fee_bp,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'status_reason' => null,
            ])->save();
            $this->audit->record('merchant.approved', $merchant, ['fee_bp' => $merchant->fee_bp, 'wallet' => $wallet->number], $actor);

            return $merchant;
        });
    }

    /** reject (pending), suspend (active) or reinstate (suspended). */
    public function setStatus(User $actor, Merchant $merchant, string $action, ?string $reason): Merchant
    {
        [$from, $to] = match ($action) {
            'reject' => ['pending', 'rejected'],
            'suspend' => ['active', 'suspended'],
            'reinstate' => ['suspended', 'active'],
        };
        if ($merchant->status !== $from) {
            throw new DomainException('merchant_status', 'لا يمكن تنفيذ هذا الإجراء على حالة التاجر الحالية.', 409);
        }
        $merchant->forceFill(['status' => $to, 'status_reason' => $reason, 'reviewed_by' => $actor->id, 'reviewed_at' => now()])->save();
        $this->audit->record("merchant.$action", $merchant, ['reason' => $reason], $actor);

        return $merchant;
    }

    /**
     * A new server key. Returns the full secret and the webhook signing
     * secret: they are shown this once and never again.
     *
     * @return array{key: MerchantApiKey, secret: string, webhook_secret: string}
     */
    public function createKey(User $owner, Merchant $merchant, string $name, ?string $webhookUrl): array
    {
        $this->assertActive($merchant);
        if ($webhookUrl !== null) {
            $https = str_starts_with($webhookUrl, 'https://');
            if (! $https && ! (config('bank.webhooks.allow_http') && str_starts_with($webhookUrl, 'http://'))) {
                throw ValidationException::withMessages(['webhook_url' => 'عنوان الإشعارات يجب أن يبدأ بـ https://']);
            }
        }
        if ($merchant->apiKeys()->whereNull('revoked_at')->count() >= 5) {
            throw new DomainException('too_many_keys', 'لديك 5 مفاتيح فعّالة؛ ألغِ أحدها أولاً.', 409);
        }

        $secret = Str::random(40);
        $webhookSecret = 'whsec_'.Str::random(32);
        $key = new MerchantApiKey;
        $key->forceFill([
            'merchant_id' => $merchant->id,
            'name' => $name,
            'key_id' => 'tbk_'.Str::lower(Str::random(16)),
            'secret_hash' => MerchantApiKey::hashSecret($secret),
            'webhook_url' => $webhookUrl,
            'webhook_secret' => $webhookSecret,
            'created_by' => $owner->id,
        ])->save();
        $this->audit->record('merchant.key_created', $merchant, ['key_id' => $key->key_id], $owner);

        return ['key' => $key, 'secret' => $key->key_id.'.'.$secret, 'webhook_secret' => $webhookSecret];
    }

    public function revokeKey(User $owner, MerchantApiKey $key): MerchantApiKey
    {
        if ($key->revoked_at === null) {
            $key->forceFill(['revoked_at' => now()])->save();
            $this->audit->record('merchant.key_revoked', $key->merchant, ['key_id' => $key->key_id], $owner);
        }

        return $key;
    }

    /** Moves merchant money to the owner's own wallet (PIN, idempotent). */
    public function payout(User $owner, Merchant $merchant, int $amount, string $pin, string $idempotencyKey): JournalEntry
    {
        $this->assertActive($merchant);
        Limits::assertMinimum($amount);
        $key = "payout:u{$owner->id}:{$idempotencyKey}";
        if ($done = JournalEntry::where('idempotency_key', $key)->with('lines.account')->first()) {
            return $done;
        }
        $personal = $owner->wallet ?? throw new DomainException('wallet_not_found', 'لا توجد محفظة شخصية لصاحب الحساب.', 404);
        $this->pins->verify($owner, $pin);

        return DB::transaction(function () use ($owner, $merchant, $personal, $amount, $key) {
            $locked = LedgerAccount::whereKey([$merchant->wallet_id, $personal->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $locked[$merchant->wallet_id];
            $to = $locked[$personal->id]->setRelation('owner', $owner);
            if ($from->balance_minor < $amount) {
                throw new DomainException('insufficient_funds', 'رصيد التاجر غير كافٍ.', 422);
            }
            $this->limits->assertCanReceive($to, $amount);
            $entry = $this->ledger->post(EntryType::Transfer, 'تحويل من رصيد التاجر إلى المحفظة الشخصية',
                [Posting::debit($from, $amount), Posting::credit($to, $amount)], $key, $owner, [
                    'payout' => true, 'merchant_id' => $merchant->id, 'fee_minor' => 0,
                    'counterparty' => ['from' => ['name' => $merchant->name, 'wallet' => $from->number], 'to' => ['name' => $owner->name, 'wallet' => $to->number]],
                ]);
            $this->audit->record('merchant.payout', $merchant, ['amount_minor' => $amount, 'entry' => $entry->reference], $owner);

            return $entry;
        });
    }

    /** One day's money for the merchant, in Damascus time. */
    public function settlement(Merchant $merchant, string $date): array
    {
        $tz = (string) config('bank.timezone');
        $from = Carbon::parse($date, $tz)->startOfDay()->utc();
        $to = $from->copy()->addDay();

        $paid = DB::selectOne(
            'SELECT count(*) AS n, COALESCE(sum(amount_minor), 0) AS gross, COALESCE(sum(fee_minor), 0) AS fees
             FROM payment_intents WHERE merchant_id = ? AND status = ? AND paid_at >= ? AND paid_at < ?',
            [$merchant->id, 'succeeded', $from, $to],
        );
        $refunds = DB::selectOne(
            'SELECT count(*) AS n, COALESCE(sum(r.amount_minor), 0) AS amount, COALESCE(sum(r.fee_returned_minor), 0) AS fees
             FROM payment_refunds r JOIN payment_intents i ON i.id = r.intent_id
             WHERE i.merchant_id = ? AND r.created_at >= ? AND r.created_at < ?',
            [$merchant->id, $from, $to],
        );
        $payouts = (int) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->where('l.account_id', $merchant->wallet_id)->where('l.direction', 'debit')
            ->whereRaw("(e.metadata->>'payout')::boolean IS TRUE")
            ->where('e.posted_at', '>=', $from)->where('e.posted_at', '<', $to)->sum('l.amount_minor');

        $net = (int) $paid->gross - (int) $paid->fees - ((int) $refunds->amount - (int) $refunds->fees);

        return [
            'date' => $date,
            'timezone' => $tz,
            'payments' => ['count' => (int) $paid->n, 'gross_minor' => (int) $paid->gross, 'fees_minor' => (int) $paid->fees],
            'refunds' => ['count' => (int) $refunds->n, 'amount_minor' => (int) $refunds->amount, 'fees_returned_minor' => (int) $refunds->fees],
            'net_minor' => $net,
            'payouts_minor' => $payouts,
            'balance_minor' => (int) $merchant->wallet?->fresh()->balance_minor,
        ];
    }

    public function assertActive(Merchant $merchant): void
    {
        if (! $merchant->isActive()) {
            throw new DomainException('merchant_inactive', 'حساب التاجر غير فعّال.', 403);
        }
    }

    private function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (Merchant::where('code', $code)->exists());

        return $code;
    }
}
