# Changelog

## 1.0.0

- First public release, for Magento Open Source and Adobe Commerce 2.4.8-p5 and 2.4.9 with the Luma
  theme. Adds the Crypto payment method: customers pay with stablecoins and coins, and each payment
  goes straight to your own wallet.
- Connect each Website on the module's Settings tab by signing in to TLY Pay and approving. No keys
  are copied by hand.
- At checkout, Crypto payment shows the icons of the coins you choose, with a preview in your store's
  theme, and optionally their names. Customers pay in a window on your store's page or on the hosted
  TLY Pay page, and can continue an unfinished payment from the same checkout.
- An order is invoiced only after TLY Pay confirms the full payment on the blockchain. A partial
  payment keeps it in payment review, and an overpayment or a changed order total is flagged for you
  to review.
- Cancelling an order in Magento cancels its open TLY Pay payment, so it can no longer be paid.
- Sales > TLY Pay lists every payment with its status and history. You can check an order again with
  Reconcile, and missed updates are caught up automatically.
