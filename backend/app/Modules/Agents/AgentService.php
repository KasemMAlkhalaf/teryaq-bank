<?php

namespace App\Modules\Agents;

use App\Modules\Aml\AmlMonitor;
use App\Modules\Identity\Enums\RoleName;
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
use App\Modules\Wallets\Fees;
use App\Modules\Wallets\Services\Limits;
use App\Modules\Wallets\Services\RecipientResolver;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;

/**
 * The agent network: shops that turn cash into wallet money and back.
 *
 * An agent holds a float (agent_wallet): e-money the bank owes them. They
 * buy float by bringing cash to the bank (a ledger request approved by two
 * staff), sell it to customers for cash (cash-in), and get it back when they
 * pay a customer's cash-out ({@see CashOutService}).
 */
class AgentService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly LedgerAccounts $accounts,
        private readonly RecipientResolver $recipients,
        private readonly Limits $limits,
        private readonly PinService $pins,
        private readonly AmlMonitor $aml,
        private readonly Audit $audit,
    ) {}

    /** Makes [user] an agent with a float account named after their shop. */
    public function register(User $user, string $businessName, User $actor): LedgerAccount
    {
        if (! $user->isActive() || $user->phone_verified_at === null) {
            throw new DomainException('user_not_eligible', 'يجب أن يكون الحساب فعّالاً ومؤكَّد الرقم.', 422);
        }
        if ($user->agentWallet()->exists()) {
            throw new DomainException('already_agent', 'هذا المستخدم وكيل مسبقاً.', 409);
        }

        return DB::transaction(function () use ($user, $businessName, $actor) {
            $user->assignRole(RoleName::Agent);
            $account = new LedgerAccount;
            $account->forceFill([
                'number' => LedgerAccounts::nextWalletNumber(),
                'type' => AccountType::AgentWallet,
                'name_ar' => $businessName,
                'owner_user_id' => $user->id,
                'currency' => (string) config('bank.currency'),
                'normal_side' => Side::Credit,
                'status' => AccountStatus::Active,
                'allow_negative' => false,
                'balance_minor' => 0,
            ])->save();
            $this->audit->record('agent.registered', $account, ['user_id' => $user->id, 'business' => $businessName], $actor);

            return $account;
        });
    }

    public function float(User $agent): LedgerAccount
    {
        return $agent->agentWallet ?? throw new DomainException('not_agent', 'هذا الحساب ليس وكيلاً.', 403);
    }

    /** The customer paid the agent cash; the agent's float moves to the customer's wallet. */
    public function cashIn(User $agent, string $to, int $amount, string $pin, string $idempotencyKey): JournalEntry
    {
        Limits::assertMinimum($amount);
        $float = $this->float($agent);
        $customer = $this->recipients->resolve($to);
        $key = "cashin:a{$agent->id}:{$idempotencyKey}";

        if ($done = JournalEntry::where('idempotency_key', $key)->with('lines.account')->first()) {
            $same = $done->lines->contains(fn ($l) => $l->account_id === $customer->id && $l->amount_minor === $amount);
            if (! $same) {
                throw new DomainException('idempotency_conflict', 'استُخدم مفتاح العملية نفسه لعملية مختلفة.', 409);
            }

            return $done;
        }
        if ($customer->owner_user_id === $agent->id) {
            throw new DomainException('self_cash_in', 'لا يمكن للوكيل الإيداع في محفظته الشخصية من رصيده.', 422);
        }
        $this->pins->verify($agent, $pin);
        $fee = Fees::for('cash_in', $amount);

        return DB::transaction(function () use ($agent, $float, $customer, $amount, $fee, $key) {
            $locked = LedgerAccount::whereKey([$float->id, $customer->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $locked[$float->id];
            $to = $locked[$customer->id]->setRelation('owner', $customer->owner);
            if ($from->status !== AccountStatus::Active) {
                throw new DomainException('account_frozen', 'رصيد الوكيل مجمّد.', 409);
            }
            if ($from->balance_minor < $amount) {
                throw new DomainException('insufficient_float', 'رصيد الوكيل لا يكفي لهذا الإيداع.', 422);
            }
            $this->limits->assertCanReceive($to, $amount - $fee);

            $postings = [Posting::debit($from, $amount), Posting::credit($to, $amount - $fee)];
            if ($fee > 0) {
                $postings[] = Posting::credit($this->accounts->system('SYS-FEES'), $fee);
            }
            $entry = $this->ledger->post(EntryType::Deposit, 'إيداع نقدي لدى وكيل', $postings, $key, $agent, [
                'channel' => 'agent',
                'fee_minor' => $fee,
                'counterparty' => [
                    'from' => ['name' => $from->name_ar, 'wallet' => $from->number],
                    'to' => ['name' => RecipientResolver::maskName($to->owner->name), 'wallet' => $to->number],
                ],
            ]);
            $this->aml->check($to->owner, $to, $entry, $amount, 'in');

            return $entry;
        });
    }
}
