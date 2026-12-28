# Buzzjuice Payment Gateway Bridge v18.0.0 — implementation guide

## 1. What changes

The observed cPanel failure `curl: (6) Could not resolve host: buzzjuice.net` is eliminated from the payment handoff. Streams no longer tries to call WooCommerce over the network. Instead it writes a durable, signed payment intent into the WoWonder database and returns a browser URL to WordPress.

WordPress verifies that intent and creates the WooCommerce order locally. It then redirects the browser to WooCommerce's native payment URL (`get_checkout_payment_url(false)`). After payment, WooCommerce remains the payment authority and v18 uses `woocommerce_payment_complete` as the primary fulfillment trigger, with order-status, subscription-status and cron retry paths.

## 2. Files

```text
wp-content/
  mu-plugins/
    bzj-payment-gateway.php
  plugins/
    blue-crown-wp/
      wow-pgb_sync/
        wow-pgb_sync.php        # temporary no-hook compatibility shim

shared/
  payment-gateway/
    pgb-client.php
    pgb-client-streams.php
    core/
      class-pgb-config.php
      class-pgb-logger.php
      class-pgb-database.php
      class-pgb-currency.php
      class-pgb-order.php
      class-pgb-streams.php
      class-pgb-fulfillment.php
      class-pgb-bootstrap.php
    addons/
      pgb-addons-affiliate-wp.php
    int/
      pgb-int-jewel-affiliate.php
    js/
    log/

streams/
  assets/wow-pgb/wow-pgb_init.php
  admin-panel/pages/payment-settings/content-wow-pgb-v18.phtml
  admin-panel/pages/payment-settings/content-wow-pgb-v18-js.phtml
  requests-payment-settings-v18.php.txt
  wow-pgb_webhook.php
```

There is exactly one MU-plugin file.

## 3. Replace/retire

### Replace

`streams/assets/wow-pgb/wow-pgb_init.php`

Use the included v18 file. It requires `streams/assets/init.php` and contains no WordPress functions or Streams-to-WordPress cURL.

### Modify

`streams/requests.php`

Inside the existing `f=update_payment_settings` branch, replace only the WooCommerce/bridge settings writes with `streams/requests-payment-settings-v18.php.txt`.

The existing `f=payment` branch that includes `assets/wow-pgb/wow-pgb_init.php` can stay.

### Modify

`streams/admin-panel/pages/payment-settings/content.phtml`

Replace only the existing WooCommerce bridge settings section with `content-wow-pgb-v18.phtml`. Keep unrelated payment providers and the rest of the page unchanged. Then replace the old `#chck-wow_payment` AJAX handler with `content-wow-pgb-v18-js.phtml` so the new setting field names are actually submitted.

The old API URL/key/secret/webhook-secret controls should no longer be presented.

### Delete

`wp-content/mu-plugins/buzzjuice-affwp-order-complete.php`

The new single MU engine owns the AffiliateWP hook path.

### Temporarily replace

`wp-content/plugins/blue-crown-wp/wow-pgb_sync/wow-pgb_sync.php`

Use the included compatibility shim. It installs no hooks and only preserves the legacy callable during migration. Once a code search confirms no caller remains, delete the legacy sync directory.

### Retire

`streams/wow-pgb_webhook.php`

Disable the WooCommerce webhook pointing to it first. The included endpoint returns HTTP 410 and never mutates financial data.

## 4. Environment

Generate a secret:

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

Add the resulting value as `BZJ_PGB_HANDOFF_SECRET` where both PHP applications can read it. Do not commit it.

## 5. Database integrity

The bridge uses the WoWonder connection returned by `get_wowonder_db()` and creates/repairs `Wo_BZJ_PGB_Orders`.

The schema explicitly contains `signature_hash`, which addresses the earlier v17 `Unknown column 'signature_hash'` failure. It is checked on first run and again whenever the addon/integration file fingerprint changes.

## 6. End-to-end flow

1. User taps the existing Streams payment button.
2. `wow-pgb_init.php` creates one durable pending intent.
3. Streams returns `{status:200, success:true, url:...}`.
4. The existing WoWonder checkout JavaScript follows the URL.
5. WordPress validates request ID, HMAC signature, token hash, expiry and current WP user.
6. WordPress loads the configured Woo product and validates variable/variation relationships.
7. WordPress determines the currency currently active in Woo/WOOCS and converts the Streams amount using the active WOOCS rates.
8. WordPress creates one native `WC_Order` locally.
9. WordPress redirects to `$order->get_checkout_payment_url(false)`.
10. Customer completes payment normally through WooCommerce.
11. WooCommerce marks the order paid and fires `woocommerce_payment_complete`.
12. v18 creates or reuses the corresponding WooCommerce Subscription for PRO orders.
13. v18 updates the WoWonder database directly.
14. The AffiliateWP addon resolves customer/affiliate/lifetime association and creates the referral once.
15. Optional Jewel integration runs through a reusable callback rather than executing the old HTTP endpoint inside WordPress.
16. WooCommerce displays its normal `order-received/<id>/?key=...` Thank You URL with the order details.

## 7. Why the old Thank You URL failed

A bare `/checkout/order-received/` path does not identify a specific order. WooCommerce's normal order-received URL is generated from the order object and includes the order ID and key. v18 never uses the Thank You URL as the payment handoff URL; it uses the native `order-pay` URL first and lets WooCommerce generate the Thank You URL after payment.

## 8. Subscription handling

For PRO orders v18:

- checks `wcs_get_subscriptions_for_order()` first;
- reuses an existing parent subscription if present;
- otherwise calls `wcs_create_subscription()` inside WordPress;
- copies billing/shipping/payment method and line items;
- saves the subscription;
- activates it after the parent order is paid;
- records the subscription ID in both the Woo order metadata and the Streams bridge intent.

This prevents duplicate subscriptions during retries. WooCommerce Subscriptions controls future renewal billing; v18 does not fabricate recurring renewal orders.

## 9. AffiliateWP handling

The current working AffiliateWP strategy is moved to `pgb-addons-affiliate-wp.php` instead of running from a second MU plugin.

It resolves AffiliateWP customers by WP user ID then email, checks Lifetime Commissions and customer metadata, creates missing customers, prevents duplicate referrals by order/reference/context, creates the referral through AffiliateWP, and verifies unpaid earnings before applying the old strict fallback.

Recurring referrals should remain the responsibility of AffiliateWP Recurring Referrals.

## 10. Jewel integration

The old `streams/jewel-affiliate-webhook.php` is treated as an HTTP endpoint, not a library. It must not simply be `require_once`'d from WordPress.

The included adapter calculates a rate/amount and calls this reusable callback when it exists:

`bzj_jewel_affiliate_apply_rebate($payload)`

Do not enable the integration until the current Jewel business rules are exposed through that callable. The default rate is zero to prevent an unverified rebate formula from silently paying money.

## 11. Logging

WordPress logs by component filename:

`shared/payment-gateway/log/class-pgb-bootstrap.log`

`shared/payment-gateway/log/class-pgb-order.log`

`shared/payment-gateway/log/class-pgb-fulfillment.log`

`shared/payment-gateway/log/pgb-addons-affiliate-wp.log`

`shared/payment-gateway/log/pgb-int-jewel-affiliate.log`

Streams logs to:

`shared/payment-gateway/log/pgb-client-streams.log`

Debug logging is disabled by default on WordPress and controlled by `Buzzjuice -> Payment Gateways`. Streams uses the `wow_pgb_debug` payment setting or the environment fallback `BZJ_PGB_STREAMS_DEBUG`.

Secrets, cookies, JWTs, handoff tokens and payment credentials are not logged.

## 12. Deployment sequence

1. Take backups of WordPress, Streams and current payment files.
2. Disable the WooCommerce webhook that targets `streams/wow-pgb_webhook.php`.
3. Install the v18 files.
4. Add `BZJ_PGB_HANDOFF_SECRET`.
5. Replace Streams `wow-pgb_init.php`.
6. Apply the payment-settings block and `requests.php` settings block.
7. Remove the old AffiliateWP MU plugin.
8. Replace the old `wow-pgb_sync.php` with the no-hook compatibility shim.
9. Open `Buzzjuice -> Payment Gateways` and run the schema check.
10. Verify WooCommerce, Subscriptions, WOOCS and AffiliateWP diagnostics.
11. Test each important transaction kind.
12. Confirm the pre-payment URL is `/checkout/order-pay/...` and the post-payment URL is `/checkout/order-received/<id>/?key=...`.
13. Confirm a PRO order creates exactly one `shop_subscription` record.
14. Confirm the Streams payment transaction changes from pending to completed.
15. Confirm Streams account state changes once.
16. Confirm AffiliateWP customer/lifetime mapping and referral.
17. Refresh the Thank You page and retry webhook-style events; nothing should duplicate.
18. Force an integration error and confirm the intent records the failure and schedules a retry.
19. After burn-in, delete the legacy sync and retired endpoint completely.

## 13. Important operational rule

Treat a paid WooCommerce order and its downstream Buzzjuice fulfillment as separate states. The payment is authoritative; subscription creation, Streams updates and commissions are idempotent downstream tasks. A failure in one downstream component therefore becomes retryable instead of becoming a lost order.
