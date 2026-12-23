# Teryaq Bank · ترياق بنك

**A digital wallet and payments service with a mobile app and a staff dashboard.**

🔗 **Live demo:** App [bank.kasemalkhalaf.org](https://bank.kasemalkhalaf.org) · Staff dashboard [staff.kasemalkhalaf.org](https://staff.kasemalkhalaf.org) · Demo accounts: [teryaq.kasemalkhalaf.org](https://teryaq.kasemalkhalaf.org)

![Teryaq Bank](docs/screenshots/overview.jpg)

| Sign in | Home | Confirm with PIN | Receipt |
|---|---|---|---|
| ![](apps/mobile/test_screens/goldens/01-login.png) | ![](apps/mobile/test_screens/goldens/03-home.png) | ![](apps/mobile/test_screens/goldens/05-pin.png) | ![](apps/mobile/test_screens/goldens/06-receipt.png) |

- **Customers:** secure sign-in, transaction PIN, send money by phone number, receive with a QR code, scan to pay, cash-out codes, bills and statements.
- **Merchants:** QR payments and a payment API. Teryaq Market and Teryaq Taxi pay through it.
- **Tap to pay (NFC):** the shop enters an amount and the customer touches the shop's Android phone, or a sticker at the counter, then confirms with the PIN. iPhones open the same payment in the web app.
- **Automatic payments:** the customer approves once with the PIN, with a maximum amount and how often it can be taken, and can stop it from the app. [Gym Pro](https://github.com/KasemMAlkhalaf/gym-management) renews its subscriptions this way.
- **Staff dashboard:** identity checks, fraud alerts, customers, merchants, agents, the ledger and an audit log.
- **Every transaction** is recorded in a double-entry ledger, so the balances always add up.

Built with Django, PostgreSQL, Flutter and Next.js. The backend was first written in Laravel (kept under the `laravel-final` tag); the Django version keeps the same API and runs the live demo.

Part of the Teryaq platform: [Maps](https://github.com/KasemMAlkhalaf/teryaq-maps) · [Market](https://github.com/KasemMAlkhalaf/teryaq-market)
