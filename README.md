# OxPay Crypto Payment Gateway for Magento 2 / Adobe Commerce

[![Live Gateway](https://img.shields.io/badge/Live-oxwallet.app%2Foxpay-7c3aed)](https://oxwallet.app/oxpay)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

Accept **USDT (TRC-20, TON, BEP-20, Polygon, Arbitrum, Base, ERC-20), USDC, TON, SOL, BTC & more** directly in **Magento 2.4 / Adobe Commerce** with **0.5% flat fee**, **zero KYC**, and **optional Non-Custodial Direct Wallet settlement** powered by **OxPay / OxWallet**.

## Features

- **Hosted Multi-Chain Checkout:** Redirects customers to the 20-language OxPay checkout page with real-time on-chain confirmation tracking.
- **Non-Custodial OR Custodial Settlement:** Choose `Use Store Default`, `Non-Custodial (Direct to Merchant Wallet)`, or `Custodial (OxPay Merchant Vault)`.
- **HMAC-SHA256 Verified Webhooks:** CSRF-exempt webhook controller (`CsrfAwareActionInterface`) verifying `X-OxPay-Timestamp` + `X-OxPay-Signature` with constant-time `hash_equals`.
- **Idempotent Order & Invoice Automation:**
  - `PAID` / `OVERPAID`: Automatically creates & registers an offline Magento Invoice, stores `txHash`, and sets order state to `processing`.
  - `PARTIALLY_PAID`: Places the order on `holded` with a detailed status history note.
  - `EXPIRED` / `FAILED`: Cancels pending orders automatically.
  - `webhook.test`: Responds with HTTP 200 verification JSON.

## Installation

### Via Composer

```bash
composer require oxlabs/module-oxpay
bin/magento module:enable OxLabs_OxPay
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
bin/magento cache:flush
```

### Manual Installation

Copy this repository into `app/code/OxLabs/OxPay` and run the `bin/magento` commands above.

## Configuration

1. Open **[OxWallet Merchant Hub](https://oxwallet.app/oxpay)** and generate your **API Key (`X-OxPay-Key`)** and **Webhook Secret**.
2. In Magento Admin, navigate to **Stores -> Configuration -> Sales -> Payment Methods -> OxPay Crypto Payment Gateway (OxWallet)**.
3. Configure:
   - **Enabled:** `Yes`
   - **OxPay API Base URL:** `https://oxwallet.app`
   - **OxPay API Key:** Your Live (`oxp_live_...`) or Sandbox (`oxp_test_...`) key
   - **Webhook Secret:** Your HMAC-SHA256 webhook secret
   - **Custody Mode:** `Use Store Default`, `Non-Custodial`, or `Custodial`
4. Set your Webhook URL in OxPay Merchant Hub to:
   `https://yourstore.com/oxpay/payment/webhook`
   and click **Test Webhook**.

## Links

- **OxPay Merchant Portal:** [https://oxwallet.app/oxpay](https://oxwallet.app/oxpay)
- **Repository:** [https://github.com/Oxchanger/oxpay-magento2](https://github.com/Oxchanger/oxpay-magento2)

## License

MIT License — see [LICENSE](LICENSE).
