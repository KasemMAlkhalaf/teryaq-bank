<?php

namespace App\Modules\Cards;

use App\Modules\Aml\AmlMonitor;
use App\Modules\Cards\Issuer\CardIssuer;
use App\Modules\Cards\Models\Card;
use App\Modules\Cards\Models\CardTransaction;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PinService;
use App\Modules\Ledger\Enums\EntryType;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Posting;
use App\Modules\Ledger\Services\LedgerAccounts;
use App\Modules\Ledger\Services\LedgerService;
use App\Modules\Wallets\Services\Limits;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Virtual cards on the customer's wallet (groundwork, ADR-12).
 *
 * The issuer partner runs the card; for every purchase it asks us
 * (authorize). We approve only if the card is active, the wallet has the
 * money and every limit allows it (card's own daily limit and the KYC
 * limits). An approval is one ledger entry: wallet → SYS-CARD-SETTLEMENT
 * (what we owe the card network). A reversal (purchase cancelled, merchant
 * refund) undoes it. Each authorization id is answered once; retries get the
 * same answer and never charge twice.
 */
class CardService
{
    public function __construct(
        private readonly CardIssuer $issuer,
        private readonly LedgerService $ledger,
        private readonly LedgerAccounts $accounts,
        private readonly Limits $limits,
        private readonly PinService $pins,
        private readonly AmlMonitor $aml,
        private readonly Audit $audit,
    ) {}

    public function issue(User $user, string $pin): Card
    {
        $cfg = config('bank.cards');
        if (! $cfg['enabled']) {
            throw new DomainException('cards_unavailable', 'البطاقات غير متاحة حالياً.', 403);
        }
        if ((int) $user->kyc_level < (int) $cfg['min_kyc_level']) {
            throw new DomainException('kyc_level_2_required', 'وثّق هويتك (المستوى 2) لتحصل على بطاقة.', 403);
        }
        if (Card::where('user_id', $user->id)->where('status', '!=', 'closed')->count() >= (int) $cfg['max_active_per_user']) {
            throw new DomainException('card_limit', 'لديك العدد الأقصى من البطاقات.', 409);
        }
        $wallet = $user->wallet ?? throw new DomainException('wallet_not_found', 'لا توجد محفظة لهذا الحساب بعد.', 404);
        $this->pins->verify($user, $pin);

        $issued = $this->issuer->issueVirtual(mb_substr($user->name, 0, 60), "u{$user->id}");

        return DB::transaction(function () use ($user, $wallet, $issued, $cfg) {
            $card = new Card;
            $card->forceFill([
                'user_id' => $user->id, 'wallet_id' => $wallet->id, 'issuer_token' => $issued->token,
                'brand' => $issued->brand, 'last4' => $issued->last4, 'exp_month' => $issued->expMonth, 'exp_year' => $issued->expYear,
                'holder_name' => mb_substr($user->name, 0, 60), 'status' => 'active', 'daily_limit_minor' => (int) $cfg['default_daily_limit_minor'],
            ])->save();
            $this->audit->record('card.issued', $card, ['last4' => $card->last4], $user);

            return $card;
        });
    }

    /** freeze | unfreeze | close, by the customer (or staff, actor given). */
    public function setStatus(Card $card, string $action, User $actor): Card
    {
        $to = ['freeze' => 'frozen', 'unfreeze' => 'active', 'close' => 'closed'][$action];
        if ($card->status === 'closed' || ($action === 'freeze' && $card->status !== 'active') || ($action === 'unfreeze' && $card->status !== 'frozen')) {
            throw new DomainException('card_status', 'لا يمكن تنفيذ هذا على حالة البطاقة الحالية.', 409);
        }
        $this->issuer->setStatus($card->issuer_token, $to);
        $card->forceFill(['status' => $to])->save();
        $this->audit->record("card.$action", $card, ['last4' => $card->last4], $actor);

        return $card;
    }

    /**
     * The issuer asks: may this card pay [amount] at [merchant]?
     *
     * @param  array{authorization_id: string, card_token: string, amount_minor: int, currency: string, merchant_name: string, merchant_category?: ?string}  $a
     * @return array{approved: bool, decline_code: ?string, authorization_id: string}
     */
    public function authorize(array $a): array
    {
        if ($existing = CardTransaction::where('authorization_id', $a['authorization_id'])->first()) {
            return $this->answer($existing);
        }
        $card = Card::where('issuer_token', $a['card_token'])->with('user')->first();
        if ($card === null) {
            throw new DomainException('card_unknown', 'Unknown card.', 404);
        }

        try {
            $tx = DB::transaction(function () use ($card, $a) {
                $wallet = LedgerAccount::whereKey($card->wallet_id)->lockForUpdate()->first();
                $card = Card::whereKey($card->id)->lockForUpdate()->first()->setRelation('user', $card->user);
                $amount = (int) $a['amount_minor'];

                $decline = match (true) {
                    $a['currency'] !== $wallet->currency => 'currency_not_supported',
                    $card->status !== 'active' => 'card_inactive',
                    $wallet->balance_minor < $amount => 'insufficient_funds',
                    $this->spentToday($card) + $amount > $card->daily_limit_minor => 'card_daily_limit',
                    default => null,
                };
                if ($decline === null) {
                    try {
                        $this->limits->assertCanSend($card->user->fresh(), $wallet, $amount);
                    } catch (DomainException $e) {
                        $decline = $e->errorCode;
                    }
                }
                if ($decline !== null) {
                    return $this->record($card, $a, 'declined', $decline, null);
                }

                $entry = $this->ledger->post(EntryType::Payment, 'شراء بالبطاقة: '.mb_substr($a['merchant_name'], 0, 80), [
                    Posting::debit($wallet, $amount),
                    Posting::credit($this->accounts->system('SYS-CARD-SETTLEMENT'), $amount),
                ], "card-auth:{$a['authorization_id']}", null, [
                    'card' => $card->last4, 'authorization_id' => $a['authorization_id'], 'fee_minor' => 0,
                    'counterparty' => ['to' => ['name' => mb_substr($a['merchant_name'], 0, 80), 'wallet' => 'بطاقة •••• '.$card->last4]],
                ]);
                $this->aml->check($card->user, $wallet, $entry, $amount, 'out');

                return $this->record($card, $a, 'approved', null, $entry->id);
            });
        } catch (UniqueConstraintViolationException) {
            // The same authorization arrived twice at once: give the first answer.
            $tx = CardTransaction::where('authorization_id', $a['authorization_id'])->firstOrFail();
        }

        return $this->answer($tx);
    }

    /** The purchase was cancelled or refunded by the merchant: give the money back. */
    public function reverse(string $authorizationId): CardTransaction
    {
        return DB::transaction(function () use ($authorizationId) {
            $tx = CardTransaction::where('authorization_id', $authorizationId)->lockForUpdate()->firstOrFail();
            if ($tx->status !== 'approved') {
                return $tx; // declined: nothing to undo; reversed: already done
            }
            $reversal = $this->ledger->reverse($tx->entry, 'إلغاء عملية بطاقة', idempotencyKey: "card-reversal:{$authorizationId}");
            $tx->forceFill(['status' => 'reversed', 'reversal_entry_id' => $reversal->id])->save();

            return $tx;
        });
    }

    private function spentToday(Card $card): int
    {
        $since = Carbon::now((string) config('bank.timezone'))->startOfDay()->utc();

        return (int) CardTransaction::where('card_id', $card->id)->where('status', 'approved')->where('created_at', '>=', $since)->sum('amount_minor');
    }

    private function record(Card $card, array $a, string $status, ?string $decline, ?int $entryId): CardTransaction
    {
        $tx = new CardTransaction;
        $tx->forceFill([
            'card_id' => $card->id, 'authorization_id' => $a['authorization_id'], 'amount_minor' => (int) $a['amount_minor'],
            'merchant_name' => mb_substr($a['merchant_name'], 0, 120), 'merchant_category' => $a['merchant_category'] ?? null,
            'status' => $status, 'decline_code' => $decline, 'entry_id' => $entryId,
        ])->save();

        return $tx;
    }

    private function answer(CardTransaction $tx): array
    {
        return ['approved' => $tx->status !== 'declined', 'decline_code' => $tx->decline_code, 'authorization_id' => $tx->authorization_id];
    }
}
