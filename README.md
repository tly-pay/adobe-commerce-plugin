# TLY Pay for Adobe Commerce

Accept crypto payments in Adobe Commerce and Magento Open Source. This module adds the **Crypto payment** method to the Luma checkout. Customers pay with stablecoins and other cryptocurrencies through TLY Pay, and each payment goes to your own wallet.

Install the module from the ZIP archive in the TLY Pay merchant app, or with Composer from this repository. This repository contains the exact files included in each release ZIP, so you can review what you install.

Version 1.0.0, module `TlyPay_Payment`, Composer package `tly-pay/magento2-payment`, MIT license. See [CHANGELOG.md](CHANGELOG.md) for release notes. More information: https://tlypay.com/integrations/adobe-commerce

## Requirements

- Magento Open Source or Adobe Commerce 2.4.8-p5 or 2.4.9, with the default Luma checkout.
- PHP 8.3, 8.4, or 8.5 with the latest security fixes (at least 8.3.36, 8.4.27, or 8.5.12; or a patched build from your host).
- Magento cron running.
- A store with a public `https://` Secure Base URL and outbound HTTPS access to TLY Pay.
- A store currency that matches the currency of your TLY Pay store.
- A persistent Magento encryption key. Saved connections are encrypted with it; if the key changes, you will need to connect each Website again.

## Install

From the ZIP archive:

1. Download the ZIP archive from the TLY Pay merchant app. Verify its SHA-256 checksum (for example, with `sha256sum`) against the value published with the download.
2. Extract it into your Magento root directory so the module is located at `app/code/TlyPay/Payment`.

Or with Composer:

```sh
composer config repositories.tly-pay vcs https://github.com/tly-pay/adobe-commerce-plugin
composer require tly-pay/magento2-payment:^1.0
```

Then run:

```sh
bin/magento module:enable TlyPay_Payment
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:flush
```

## Connect

1. Open **Sales > TLY Pay** and go to the **Settings** tab. If you have multiple Websites, choose one.
2. Click **Connect TLY Pay**. The TLY Pay connection page opens in a popup window. If your browser blocks the popup, the page opens in the current tab instead. Sign in, verify the website and currency, and approve the connection. You do not need to copy any keys manually.
3. Check the status in the page header. **Connected** means **Crypto payment** can be offered at checkout. **Wallet setup needed** means the connection is valid, but your wallet in TLY Pay is not ready yet. Finish setting up your wallet in TLY Pay, and the next check will pick it up without requiring you to reconnect.
4. Choose the **Checkout** mode and the coin icons under **Checkout appearance**. A live preview shows how it will look in your store's theme.

Connect each Website separately. Each connection attempt expires after 15 minutes. Use **Reconnect TLY Pay** to approve the same store again. To switch to another TLY Pay store, disconnect first under **Advanced** on the **Settings** tab. You can disable or reorder the payment method under **Stores > Configuration > Sales > Payment Methods**.

## Checkout and orders

- **Embedded** (default): the payment window opens on your checkout page.
- **Hosted**: customers pay on the TLY Pay payment page and return to the order success page.
- Orders are invoiced only after TLY Pay confirms full payment on the blockchain:
  - A partial payment keeps the order in payment review.
  - An overpayment creates a single invoice for the order and is flagged for review.
  - A changed order total, or funds received after a payment has closed, are held for review.
- If a customer closes the payment window before paying, they can resume the same payment from the checkout page.
- Canceling an order in Magento cancels its open TLY Pay payment, so it can no longer be paid.
- **Sales > TLY Pay** lists every payment with its order, status, amount, and checkout mode. **Details** shows the latest status and notification history. **Reconcile** rechecks a payment.

## Scheduled checks

Payment notifications from TLY Pay update orders as they arrive. Keep Magento cron running so it can recheck each connection, retry interrupted notifications and cancellations, and catch up on open payments.

## License

[MIT](LICENSE)
