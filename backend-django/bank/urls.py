"""Every route of /api/v1, with Laravel's paths (no trailing slashes)."""
from django.urls import path

from . import agents, aml, bills, cards, health, identity as idn, kyc, ledger, merchants as mc, transfers, wallets
from .shared.http import route

urlpatterns = [
    path("health", health.health),

    # identity
    path("auth/register", idn.register_view),
    path("auth/login", idn.login_view),
    path("auth/login/verify", idn.verify_view),
    path("auth/password/forgot", idn.forgot_password_view),
    path("auth/password/reset", idn.reset_password_view),
    path("auth/me", route(GET=idn.me_view, PATCH=idn.update_profile_view)),
    path("auth/logout", idn.logout_view),
    path("auth/logout-all", idn.logout_all_view),
    path("auth/password/change", idn.change_password_view),
    path("me/pin", idn.set_pin_view),
    path("me/pin/forgot", idn.forgot_pin_view),
    path("me/pin/reset", idn.reset_pin_view),
    path("admin/roles", idn.roles_view),
    path("admin/users", idn.users_index_view),
    path("admin/users/<str:user>", idn.user_show_view),
    path("admin/users/<str:user>/suspend", idn.user_suspend_view),
    path("admin/users/<str:user>/unsuspend", idn.user_unsuspend_view),
    path("admin/users/<str:user>/roles", idn.user_grant_role_view),
    path("admin/users/<str:user>/roles/<str:role>", idn.user_revoke_role_view),
    path("admin/audit-logs", idn.audit_logs_view),

    # ledger
    path("admin/ledger/accounts", ledger.accounts_view),
    path("admin/ledger/accounts/<str:account>", ledger.account_view),
    path("admin/ledger/accounts/<str:account>/lines", ledger.account_lines_view),
    path("admin/ledger/accounts/<str:account>/freeze", ledger.freeze_view),
    path("admin/ledger/accounts/<str:account>/unfreeze", ledger.unfreeze_view),
    path("admin/ledger/entries/<str:reference>", ledger.entry_view),
    path("admin/ledger/verify", ledger.verify_view),
    path("admin/ledger/requests", ledger.requests_view),
    path("admin/ledger/requests/<str:ledger_request>/approve", ledger.approve_view),
    path("admin/ledger/requests/<str:ledger_request>/reject", ledger.reject_view),
    path("admin/overview", ledger.overview_view),

    # wallets, transfers, aml
    path("wallet", wallets.wallet_view),
    path("wallet/transactions", wallets.transactions_view),
    path("transfers/preview", transfers.preview_view),
    path("transfers", transfers.store_view),
    path("admin/aml/alerts", aml.alerts_view),
    path("admin/aml/alerts/<str:alert>/resolve", aml.resolve_view),

    # agents
    path("withdrawals", agents.withdrawals_view),
    path("withdrawals/quote", agents.quote_view),
    path("withdrawals/<str:withdrawal>/cancel", agents.cancel_view),
    path("agent", agents.agent_view),
    path("agent/transactions", agents.agent_transactions_view),
    path("agent/cash-in", agents.cash_in_view),
    path("agent/cash-out", agents.cash_out_view),
    path("admin/agents", agents.admin_agents_view),

    # kyc
    path("kyc", kyc.kyc_view),
    path("admin/kyc", kyc.admin_index_view),
    path("admin/kyc/<str:submission>", kyc.admin_show_view),
    path("admin/kyc/<str:submission>/documents/<str:document>", kyc.admin_document_view),
    path("admin/kyc/<str:submission>/approve", kyc.admin_approve_view),
    path("admin/kyc/<str:submission>/reject", kyc.admin_reject_view),

    # merchants: servers
    path("merchant-api/payments", mc.api_payments_view),
    path("merchant-api/payments/<str:payment>", mc.api_payment_view),
    path("merchant-api/payments/<str:payment>/cancel", mc.api_cancel_view),
    path("merchant-api/payments/<str:payment>/refunds", mc.api_refund_view),
    path("merchant-api/mandates", mc.api_mandates_view),
    path("merchant-api/mandates/<str:mandate>", mc.api_mandate_view),
    path("merchant-api/mandates/<str:mandate>/cancel", mc.api_mandate_cancel_view),
    path("merchant-api/mandates/<str:mandate>/charges", mc.api_mandate_charge_view),
    # merchants: paying customer
    path("pay/mandates", mc.my_mandates_view),
    path("pay/mandates/<str:mandate>", mc.my_mandate_view),
    path("pay/mandates/<str:mandate>/approve", mc.approve_mandate_view),
    path("pay/mandates/<str:mandate>/revoke", mc.revoke_mandate_view),
    path("pay/intents/<str:intent>", mc.pay_intent_view),
    path("pay/merchants/<str:code>", mc.pay_merchant_view),
    # merchants: owner
    path("merchants", mc.apply_view),
    path("merchants/mine", mc.mine_view),
    path("merchants/mine/payments", mc.mine_payments_view),
    path("merchants/mine/payments/<str:payment>", mc.mine_payment_view),
    path("merchants/mine/payments/<str:payment>/cancel", mc.mine_cancel_view),
    path("merchants/mine/payments/<str:payment>/refunds", mc.mine_refund_view),
    path("merchants/mine/settlement", mc.settlement_view),
    path("merchants/mine/payouts", mc.payout_view),
    path("merchants/mine/api-keys", mc.keys_view),
    path("merchants/mine/api-keys/<str:key>", mc.revoke_key_view),
    # merchants: staff
    path("admin/merchants", mc.admin_index_view),
    path("admin/merchants/<str:merchant>/approve", mc.admin_approve_view),
    path("admin/merchants/<str:merchant>/reject", mc.admin_reject_view),
    path("admin/merchants/<str:merchant>/suspend", mc.admin_suspend_view),
    path("admin/merchants/<str:merchant>/reinstate", mc.admin_reinstate_view),

    # bills
    path("bills/billers", bills.billers_view),
    path("bills/inquiry", bills.inquiry_view),
    path("bills/pay", bills.pay_view),
    path("bills/payments", bills.payments_view),
    path("admin/bill-payments", bills.admin_view),

    # cards
    path("cards", cards.cards_view),
    path("cards/<str:card>/status", cards.status_view),
    path("cards/<str:card>/transactions", cards.transactions_view),
    path("card-issuer/events", cards.issuer_events_view),
    path("admin/cards", cards.admin_index_view),
    path("admin/cards/<str:card>/status", cards.admin_status_view),
]
