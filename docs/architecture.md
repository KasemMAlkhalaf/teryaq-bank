# Teryaq Bank: architecture

> **Backend now in Django** (`backend-django/`, same API and database; see its PORTING.md). This document was written for the first, Laravel version: its file paths and class names refer to that code, kept under the git tag `laravel-final`. The module design, data model and decisions still apply.

```
 Flutter app (Phase 4) ──┐
 Staff dashboard (5) ────┼──> Laravel API (/api/v1, :8200) ──> PostgreSQL 17 (ledger, users, audit)
 Teryaq Market / Taxi ───┘        │                        └─> Redis (cache, queues, rate limits)
   (payment adapters, 3)          └── adapters: SMS now; agents, partner banks, bill payers later
```

The backend is a modular monolith, built the same way as Teryaq Market and reusing its proven shared layer: response format, error rendering, Syrian phones, audit log, roles and permissions. Modules live in `backend/app/Modules` and own their tables. They may call each other's services, but never write each other's tables.

| Module | Owns |
|---|---|
| Identity | users, roles, permissions, tokens, SMS codes, sign-in challenges, transaction PIN, KYC level |
| Ledger | ledger accounts, journal entries and lines, posting, reversal, integrity check, freezes |
| Wallets | the customer-facing wallet and statement; opens the wallet when the number is confirmed; KYC limits (`Limits`), fees (`Fees`), finding a recipient (`RecipientResolver`) |
| Transfers | customer-to-customer transfers |
| Agents | the agent network: agent floats, cash-in, cash-out by code (`CashOutService`) |
| Kyc | identity documents and their review (level 2) |
| Aml | monitoring rules and alerts |
| Merchants | merchants, API keys, payment requests (intents), refunds, webhooks, settlement and payouts |
| Notifications | the SMS adapter |

## The ledger (ADR-2)

All money is in a **double-entry ledger**. Balances are never set; they only move through `LedgerService::post()`.

- **ledger_accounts**:
  - customer wallets (12-digit numbers starting `70`, with a Luhn check digit);
  - the bank's own accounts: `SYS-SETTLEMENT` (money held at partners, which backs the wallets), `SYS-FEES` and `SYS-SUSPENSE`.

  Each account has a **normal side**:
  - A wallet is a liability, the bank owes it to the customer, so credits increase it.
  - Settlement is an asset, so debits increase it.
- **journal_entries**: one business event, with a public reference (`TB261117K7Q2MX9A`), a type (deposit, transfer, reversal…) and an optional idempotency key.
- **journal_lines**: its debits and credits. Each line stores the account's balance right after it, so a statement needs no sums.

Guarantees, enforced by PostgreSQL itself so that a bug can't break them silently:

| Rule | How |
|---|---|
| Every entry balances (per currency) and has 2+ lines | Deferred constraint trigger `journal_lines_balanced`. The service also forces it immediately after posting. |
| History is never edited | Triggers refuse UPDATE/DELETE on entries and lines. Corrections are new **reversal** entries, linked to the original. |
| No overdraft | `CHECK (allow_negative OR balance_minor >= 0)`. Only suspense may go negative. |
| A line's currency is its account's | Composite foreign key `(account_id, currency)` |
| Positive amounts, known types and statuses | CHECK constraints |
| One wallet per customer per currency; one reversal per entry | Unique indexes |

**Concurrency.** A posting locks its accounts `FOR UPDATE` in id order (no deadlocks), checks balances, then writes. Tested with 8 parallel processes spending the same balance: exactly one succeeds.

**Idempotency.** The same key with the same postings returns the first entry; with different postings it answers `409 idempotency_conflict`. Also tested with 8 parallel processes.

**Integrity check.** `LedgerVerifier` (`php artisan ledger:verify`, daily at 02:30, and `GET admin/ledger/verify`) rebuilds every balance from the lines. It also checks that each last line matches and that the trial balance holds: debit-normal balances equal credit-normal balances. It reports and never fixes.

**Money** is `bigint` minor units (SYP has 2) with a currency code. Floats are never used.

## Identity and security

- **Two-step sign-in (ADR-3).**
  1. The password opens a `login_challenge` (a random UUID, valid 5 minutes) and an SMS code goes to the account's number.
  2. Only `login/verify` with that code issues a token.

  Unknown numbers and wrong passwords get the same answer, and no SMS goes out before the password is right. Codes are HMAC-hashed, single use, 5 tries, 60-second resend cooldown, 5 per hour. A second sign-in inside the cooldown reuses the code already sent.
- **The number is confirmed by the first completed sign-in** (or a password reset). That raises KYC to 1 and fires `PhoneVerified`; the Wallets module opens the wallet. Staff get no wallet.
- **Tokens** expire after 12 hours (`SANCTUM_TOKEN_EXPIRATION=720`).
- **Transaction PIN.** Six digits, hashed. Repeated and sequential PINs are refused. Five wrong tries lock it for 30 minutes, and the lock wins even over the right PIN. Changing it needs the current PIN; a forgotten PIN is reset by SMS.
- **Security hold.** A password or PIN reset sets `security_hold_until` (24 hours): no money may leave the account until then (enforced on transfers from Phase 2). A password reset never signs in and signs out every device.
- **KYC levels** (`config/bank.php`):

  | Level | Meaning |
  |---|---|
  | 0 | Registered |
  | 1 | Number confirmed |
  | 2 | Identity document reviewed (Phase 2) |
  | 3 | Full review |

  Each level has a maximum balance and daily and monthly outgoing limits. They are shown now and enforced from Phase 2.
- **Roles:**

  | Role | Can |
  |---|---|
  | customer | Use their own wallet |
  | support | View customers and the ledger |
  | compliance | Also KYC, AML, freezes and audit |
  | finance | Also ledger corrections (Phase 2) and audit |
  | admin | Everything except bank settings |
  | super_admin | Everything |

  Permissions are checked on the server for every request.
- **Audit.** `audit_logs` is append-only (trigger). It records sign-ins, number confirmation, PIN and password events, account opening, staff opening a customer's account, freezes and reversals. Values under secret-looking keys (`password`, `code`, `pin`…) are redacted before writing.
- **Rate limits.** Sign-in is limited to 30 a minute per IP (mobile carriers share IPs) and 5 a minute per phone or challenge. PIN endpoints are limited to 10 a minute per user.

## Money movement, Phase 2

Every movement below is **one** ledger entry, posted inside a transaction that does these steps in order:

1. Lock the accounts involved (in id order).
2. Check balance, limits and statuses.
3. Post the entry.
4. Run the AML rules.

So two parallel payments can neither both slip under a limit nor spend the same money. Both were tested end to end:
- 6 parallel transfers over the daily limit: exactly 1 passes.
- 6 parallel transfers of 200,000 SYP from a 300,000 SYP wallet: exactly 1 succeeds.

| Movement | Debit | Credit |
|---|---|---|
| Transfer | sender wallet (amount + fee) | recipient wallet (amount), SYS-FEES (fee) |
| Cash-in at an agent | agent float (amount) | customer wallet (amount − fee), SYS-FEES (fee) |
| Cash-out, step 1 (customer asks) | customer wallet (amount + fee) | SYS-CASHOUT-HOLD |
| Cash-out, step 2 (agent pays) | SYS-CASHOUT-HOLD | agent float (amount), SYS-FEES (fee) |
| Cash-out cancelled, expired, or 5 wrong codes | reversal of step 1 | |
| Agent buys float (cash at the bank, two people) | SYS-SETTLEMENT | agent float |

- **Agents (the M-Pesa model).**
  - **How it works:** an agent is a shop with a float, which is e-money the bank owes it. Agents buy float with cash at the bank, sell it to customers for cash (cash-in), and earn it back by paying out cash-outs.
  - **No outside provider:** this is the bank's own network, with no external network or provider involved. Partner-bank and e-payment top-ups come later, as adapters.
- **Cash-out codes.**
  - **The code:** six digits, stored encrypted. The customer can show it again until it expires; staff never see it.
  - **Expiry:** codes last 30 minutes. `cashouts:expire` runs every minute and returns the held money.
  - **Payout:** the agent enters the customer's phone, the code and the exact amount.
  - **Wrong codes:** five misses cancel the customer's open cash-outs.
- **Limits.** Defined per KYC level in `config/bank.php` (`kyc.levels`): maximum balance, daily outgoing, monthly outgoing.
  - **Counting:** in Damascus time, on `journal_entries.posted_at`. A reversed outflow, such as a cancelled cash-out, gives its allowance back.
  - **Holds and freezes:** a security hold or a frozen wallet stops sending, never receiving.
  - **Order of checks:** the balance is checked before the limits, so someone without the money is told exactly that.
- **Fees** (`bank.fees`).
  - Transfers and cash-in are free.
  - Cash-out costs 1%, at least 500 and at most 25,000 SYP.
  - The fee is always in the same entry as the movement.
- **Idempotency.**
  - Transfers, cash-outs and agent operations need an `Idempotency-Key` header.
  - The key is scoped per user. A retry returns the first result without asking for the PIN again.
  - The same key with a different payment gets `409`.
- **Recipients.**
  - A recipient is a Syrian mobile number or a Luhn-checked wallet number.
  - The name is shown masked ("سارة م."), so the lookup can't be used to collect names.
  - Rate limit `money`: 30 requests a minute per user.
- **KYC level 2.**
  - **What the customer sends:** ID type and number, name, birth date (18 or older), photos of the front (and the back, for a national ID), and a selfie with the document.
  - **Files:** checked by their content (libmagic), stored on the private disk under random names, never given a URL. They are streamed only to staff with `kyc.review`, and each view is audited.
  - **ID number:** encrypted. An HMAC of it is uniquely indexed among approved submissions, so one identity backs at most one account.
- **AML rules** (`bank.aml`). They raise alerts for compliance, who clear or escalate each one with a note (audited). They never block a payment; limits do the blocking. Each rule fires at most once per customer per window.

  | Rule | Fires when |
  |---|---|
  | Large transaction | A single movement of 500,000 SYP or more |
  | Structuring | 3 or more movements in 24 hours, each between 80% and 100% of the large-transaction threshold |
  | Velocity | 10 or more outgoing movements in an hour |
  | New account | An account under 7 days old moves 200,000 SYP or more |

## Merchants and payments, Phase 3

| Movement | Debit | Credit |
|---|---|---|
| Customer pays a merchant | customer wallet (amount) | merchant wallet (amount − fee), SYS-FEES (fee) |
| Refund (part or all) | merchant wallet (amount − fee share), SYS-FEES (fee share) | customer wallet (amount) |
| Payout | merchant wallet | the owner's own customer wallet |

- **Merchants.**
  - **Who can apply:** a customer with KYC level 2.
  - **Approval:** compliance (`merchants.review`) approves and sets the fee (default 1%). Approval opens the merchant wallet.
  - **Suspension:** a suspended merchant takes no payments, and its keys answer 403.
- **Fees.** The customer never pays one. The merchant fee is in the same entry as the payment. A refund returns the matching share of the fee from the bank, and the last refund takes the remainder, so a fully refunded payment leaves everyone at zero.
- **Payment requests (intents).**
  - **One payer:** an intent is paid at most once (row lock), never by its own merchant's owner, and it expires (default 30 minutes, at most 24 hours).
  - **Database checks:** `refunded_minor <= amount_minor`, and "succeeded ⇔ has a ledger entry".
  - **Shop QR:** a printed shop QR (`teryaqpay://m/{code}`) creates the intent at payment time, with the amount the customer typed.
- **API keys.**
  - **Format:** `{key_id}.{secret}`. Only an HMAC of the secret is kept. The secret and the webhook secret are shown once.
  - **Limits:** at most 5 active keys, and 300 requests a minute per key.
- **Webhooks (ADR-9).**
  - **No lost events:** rows are written in the same transaction as the event, so no event is lost and none is sent for something that rolled back.
  - **Sending:** each one is sent right after the response, then by `webhooks:deliver` with backoff. After 7 tries it is marked failed. A failed webhook never undoes the payment.
- **Settlement.**
  - **The daily report** (Damascus time): count, gross, fees, refunds, net, payouts and balance.
  - **Payouts** go to the owner's own wallet, within their KYC limits. Bank-account payouts need a partner bank.

## Mobile app, Phase 4

Flutter app in `apps/mobile`, laid out like the Teryaq Market app:
- `core/`: API client, models, session, token store, money and link parsing, theme.
- `widgets/`: PIN pad, receipt, statement line.
- `features/`: one folder per area.

- **Screens.** They reach the API and session through `AppScope`. After a movement they call `session.walletChanged()`, and the home screen and statement reload.
- **Session end.** A 401 clears the token and returns to sign-in.
- **Money.** Amounts are typed in whole pounds and sent in minor units (`Money.parse`). They are shown as `750,000 ل.س`, and signed statement amounts are isolated left-to-right so the sign stays with the number.
- **Tests.**
  - **App flows:** a fake bank drives the flows: sign-in, send with a wrong then right PIN and a single Idempotency-Key, pay a request, open a link, cash-out code, server sign-out.
  - **Contract:** a `live`-tagged test runs the real client against the real API.
  - **Pictures:** `test_screens/` renders phone-size pictures with the real fonts for review.

## Staff dashboard, Phase 5

A Next.js app in `apps/staff-dashboard`.

- **The kit is borrowed from Teryaq Market's dashboards:** the UI kit, the formatting helpers, and the backend-for-frontend pattern (`src/kit`).
- **Two-step sign-in.** The BFF supports the bank's two steps; the market's dashboards don't need them.

| Page | Who | What |
|---|---|---|
| Home | all staff | Their queues (`GET admin/overview` returns only the ones their permissions cover). For `ledger.view`: money by account type, the bank's own accounts, today's volume by type, and the ledger check (cached for a minute). |
| Customers | users.view | Search by any phone format or name. The profile shows wallets (freeze and unfreeze), KYC history, open alerts, suspend and roles. |
| KYC | kyc.review | The queue (oldest first) and the review. The three photos come through the session; approve or reject with a reason the customer sees. |
| AML | aml.review | Alerts described in words, cleared or escalated with a note. |
| Merchants | merchants.review | Approve with a fee, reject, suspend, reinstate. |
| Agents | agents.manage | The network and agent registration. Funding goes through requests. |
| Accounts and entries | ledger.view | Every account, its statement, and each entry's debits and credits. «طلب عكس العملية» goes to requests. |
| Requests | ledger.view / adjust / approve | The two-person rule. The requester is never offered "approve"; the API refuses it anyway. |
| Ledger | ledger.view | The integrity check on demand. |
| Audit | audit.view | Append-only log, with Arabic labels per action. |

**Tests.**
- **Unit:** BFF and formatting tests with `node --test`.
- **End to end:** 23 checks through the running dashboard:
  - the two-step cookie, and a customer being refused;
  - the proxy refusing customer and merchant APIs and path traversal;
  - the private document, and the two-person float purchase;
  - the audit trail, and sign-out.
- **Screenshots:** desktop and phone, checked for console errors and horizontal overflow.

## Bills, Taxi and cards, Phase 6

| Movement | Debit | Credit |
|---|---|---|
| Bill payment | customer wallet (amount + fee) | SYS-BILLERS-PAYABLE (amount), SYS-FEES (fee) |
| Biller refused | reversal of the above | |
| Card purchase (approved authorization) | customer wallet | SYS-CARD-SETTLEMENT |
| Card reversal | reversal of the above | |

- **Bills.** The money is taken and committed before the biller is called, so it can't be spent twice. Then:
  - **The biller refuses:** the entry is reversed at once.
  - **No answer:** the payment stays `processing`. The bank never refunds on a guess; `bills:reconcile` asks the biller with `status()`.
  - **Paying the billers:** handing SYS-BILLERS-PAYABLE over to each biller is a two-person ledger request until a settlement partner exists.
- **Billers** live in `config/bank.php` and are reached through `BillerGateway` (driver `fake`). A real biller is a new driver.
- **Teryaq Taxi** (in `teryaq_api`) is an ordinary merchant, like the market.
  1. When a wallet-paid ride completes, it asks for a payment request.
  2. The rider pays in the bank app (`teryaqpay://pay/…`), and the signed webhook marks the ride paid.
  3. If the bank can't be reached or the request expires, the ride falls back to cash.
- **Currency scale.** Taxi fares are in the **new** Syrian pound; the bank and the market still use the old scale. The taxi converts in one setting (`TERYAQ_BANK_MINOR_PER_FARE_UNIT`, 10,000 minor per new pound).
- **Cards (ADR-12).** A licensed issuer partner runs the cards through the `CardIssuer` adapter (driver `fake`). The bank stores only the issuer's token and the last 4 digits; it never stores the card number or CVV (the schema has no such columns).
  - **Authorization.** For every purchase the issuer calls `card-issuer/events` (HMAC-signed, 5-minute window). The bank approves only if the card is active and the wallet is active and funded, within the card's daily limit and the KYC limits.
  - **Retries.** Each `authorization_id` is answered once (unique). Retries get the same answer.
  - **Reversals** undo the entry.

## Decisions

- **ADR-1: a separate service.** The bank has its own repository, database and stack. Market, Taxi and Transport will reach it only through its API and their payment adapters (Phase 3), never through its database. The bank's books stay isolated and auditable.
- **ADR-2: double-entry ledger in PostgreSQL**, with the invariants enforced in the database (above). There is no "balance" column anyone may set.
- **ADR-3: password + SMS code for every sign-in.** SMS is the factor available to everyone in Syria today. A device-bound factor (app key, biometrics) comes with the mobile app (Phase 4).
- **ADR-4: adapters for everything external**, with fake development drivers: SMS now; agents, partner banks, bill payers and card issuers later. No provider integration is invented.
- **ADR-5: Flutter for the mobile app**, like Teryaq Maps and Teryaq Market (the concept poster said React Native).
- **ADR-7: two people for every manual posting.**
  - **What it covers:** agent float purchases, corrections and reversals. Each one is a `ledger_request`.
  - **The rule:** one person asks (`ledger.adjust`), a different person approves (`ledger.approve`), and only then is anything posted.
  - **Enforcement:** in the service, and in the database by a CHECK (`reviewed_by <> requested_by`).
  - **Refused postings:** if the posting itself is refused (no funds, frozen account), the request is marked failed, with the reason.
- **ADR-8: the bank's own agent network first.**
  - **Why:** cash-in and cash-out run through agents on our own ledger, so they need no outside provider.
  - **Later:** top-ups from partner banks or e-payment companies will be adapters, once a contract exists.
- **ADR-9: webhooks are written with the event and signed.**
  - **Signature:** HMAC over `"{timestamp}.{body}"`, with a per-key secret. The timestamp lets receivers refuse replays.
  - **Delivery:** at least once, with an event id for deduplication. Receivers must be idempotent; Teryaq Market is.
- **ADR-10: Teryaq Market is an ordinary merchant.**
  - **No shortcuts:** the market uses the same public merchant API and webhooks as any shop, with no private shortcut into the bank's database.
  - **Refunds:** the market refunds whatever a cancellation means it no longer owes, with idempotency keys derived from the running refund total.
- **ADR-11: the staff dashboard is a backend-for-frontend.** The same design as Teryaq Market's dashboards (their ADR-17).
  - **Why:** a staff token can freeze accounts and approve money movements.
  - **How:** it lives only in an httpOnly cookie on the dashboard's own server, and the proxy reaches only the staff API.
  - **The cost:** script injection in a page could act within that tab, but couldn't take the token elsewhere.
- **ADR-12: cards through a licensed issuer, never card data here.**
  - **Who holds what:** the issuer holds the card numbers and the network membership; the bank holds the money and decides each authorization against the wallet.
  - **Why:** this keeps the bank out of PCI card-data scope.
  - **Real issuing** starts only with a signed partner and that partner's API (a new `CardIssuer` driver).
- **ADR-13: automatic payments are a mandate the bank enforces.**
  - **Consent:** the customer approves one merchant, a maximum per charge and a minimum interval, with the PIN. A higher price needs a new mandate.
  - **Enforcement:** the bank refuses a charge above the maximum or before the interval, whatever the merchant asks. Balance, KYC limits, freezes and the security hold apply as for any payment.
  - **Ending it:** either side, at once. A charge is an ordinary payment intent (`source = mandate`), so refunds, settlement and webhooks work unchanged.
- **ADR-14: tap to pay carries a link, never money or keys.**
  - **What moves over NFC:** only an https link to a payment request (`/t/pay/{id}`) or a shop (`/t/m/{code}`). The customer's app fetches it from the bank and pays with the PIN, exactly like a QR. A copied or replayed tag can only show the same request, which is paid once and expires in 5 minutes.
  - **Phone to phone:** the shop's Android phone emulates a read-only NFC Forum Type 4 tag (host card emulation) and shares only while the request screen is in front. No payment AID, so no card network and no secure element.
  - **iPhone:** the same https link opens the web app, so iPhones pay without a native build. Android opens it in the app through a verified App Link.
  - **Later:** the phone as a contactless card in shop terminals needs the card issuer of ADR-12.
- **ADR-6: the 24-hour security hold after recovery.** Taking over a phone number is the most likely attack. The hold gives the real owner time to notice the SMS and call us.

## Data model

Phase 3 adds:
- the tables `merchants`, `merchant_api_keys`, `payment_intents` (string ids `pi_…`), `payment_refunds` (`re_…`) and `webhook_deliveries`;
- the `merchants.review` permission.

Phase 2 adds:
- the tables `cash_out_requests`, `kyc_submissions`, `kyc_documents`, `aml_alerts` and `ledger_requests`;
- the `agent_wallet` account type;
- the `agent` role;
- the `SYS-CASHOUT-HOLD` account.

### Phase 1

`users` (+ `kyc_level`, `pin_*`, `security_hold_until`), `roles`, `permissions`, `role_user`, `permission_role`, `personal_access_tokens`, `verification_codes`, `login_challenges`, `ledger_accounts`, `journal_entries`, `journal_lines`, `audit_logs`, plus Laravel's `cache`, `jobs` and `sessions`. The sequence `wallet_number_seq` numbers wallets.
