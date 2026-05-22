# HayBTech for WooCommerce

Official WooCommerce payment gateway for HayBTech — accept payments on your WordPress store.

[![WordPress](https://img.shields.io/badge/WordPress-5.8+-21759B.svg)](https://wordpress.org/)
[![WooCommerce](https://img.shields.io/badge/WooCommerce-6.0+-96588A.svg)](https://woocommerce.com/)
[![PHP](https://img.shields.io/badge/PHP-7.4_to_8.5-blue.svg)](https://php.net/)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)

---

## What's new in 1.1.0

### Functional

- **PHP 7.4 → 8.5 compatibility** — single codebase, no `readonly`/constructor-promotion lock-in. Matches WooCommerce's own minimum (7.4) and runs cleanly on the latest 8.5.
- **Refunds** — full + partial refund support via `POST /v1/refunds` (visible in **WooCommerce > Orders > Refund**).
- **WC Blocks Checkout** — appears natively in the React Cart/Checkout blocks (WC 8.3+).
- **HPOS (Custom Order Tables)** — declared compatible with WC 8.2+ high-performance order storage.
- **REST API webhook endpoint** — clean URL `/wp-json/haybtech/v1/webhook` (legacy `wc-api` URL still works).
- **Dual-format webhook handling** — accepts both legacy and v2026-06-01 (Stripe-compatible) payload envelopes.
- **New webhook events** — `payment.refunded`, `payment.partially_refunded` are now applied to orders.
- **Idempotency-Key** — automatic on payment creation and refunds; prevents duplicate charges on browser retries.
- **Currency guard** — gateway hides itself for non-supported currencies instead of failing silently.
- **Multi-currency aware** — handles XOF/XAF/GNF (0 decimals) and EUR/USD (cents).
- **WC Logger** — events flow into **WooCommerce > Status > Logs** (source: `haybtech-gateway`); toggleable.

### Hardening sprint (security, defense-in-depth)

- **AES-256-GCM at-rest encryption** — API keys and webhook secret are encrypted in `wp_options` via a KEK derived from your WordPress salts (`AUTH_KEY`, `SECURE_AUTH_KEY`, …). A DB dump never exposes plaintext credentials. Legacy plaintext values are migrated transparently on activation and on next save.
- **Per-IP rate limit on the webhook endpoint** — 60 requests/min/IP token-bucket (WP transients), shields the WC log and audit table from forged-signature floods.
- **Persistent webhook event deduplication** — custom table `wp_haybtech_webhook_events` (PRIMARY KEY = `SHA256(event_id)`) survives order deletion and is race-safe via `INSERT IGNORE`. Pruned after 30 days.
- **Security audit log** — custom table `wp_haybtech_audit_log` captures every webhook decision, settings change, refund attempt, and payment outcome. Sensitive keys auto-redacted (`secret`, `key`, `token`, `pin`, …). Pruned after 90 days.
- **Constant-time response on signature failure** — replies pad to ≥ 50 ms so an attacker probing the HMAC cannot derive timing-based hints.
- **IP allowlist hook** — optional `haybtech_webhook_ip_allowlist` filter (IPs + CIDR, IPv4/IPv6) further restricts who can hit the webhook endpoint.
- **HTTPS guard on callback URL** — `process_payment` refuses to initiate a payment if the site's REST URL isn't HTTPS (local `.test`/`.local`/`localhost` exempted).
- **`.htaccess` direct-execution shield** — Apache rules written into `includes/` and `includes/sdk/` on activation, blocking direct PHP execution if the plugin dir is exposed by a misconfigured host.
- **Refund whitelist** — transaction id format validated (regex `^[A-Za-z0-9_\-]{8,128}$`), amount capped at order total, reason stripped + length-capped.
- **Customer-safe error messages** — admin sees raw API errors in WC logs, customers only see neutral i18n strings (`customer_message_for`) — no leak of internal references.
- **Daily maintenance cron** — `haybtech_daily_maintenance` prunes audit + event-store rows.

---

## Features

- Native WooCommerce payment gateway with full admin settings panel
- Seamless redirect to the HayBTech hosted checkout
- HMAC-SHA256 webhook signature verification with constant-time comparison and 5-minute replay window
- Full refund + partial refund (`process_refund`) wired to `/v1/refunds`
- Cart/Checkout Blocks integration
- HPOS-ready (WC 8.2+)
- Test and Live modes with separate keys
- Zero external Composer dependencies (embedded SDK)

---

## Requirements

| Requirement  | Version                          |
|:-------------|:---------------------------------|
| WordPress    | 5.8+                             |
| WooCommerce  | 6.0+                             |
| PHP          | **7.4 → 8.5** (forward compat)   |

The plugin refuses activation on PHP < 7.4 with a friendly admin notice. It runs unchanged from PHP 7.4 through 8.5+, matching WooCommerce's own minimum requirement.

Supported currencies: **XOF**, **XAF**, **GNF**, **EUR**, **USD**.

---

## Installation

### Via WordPress Admin

1. Download the plugin as a `.zip` archive.
2. **Plugins > Add New > Upload Plugin**, select the zip, **Install Now**, **Activate**.

### Manual

```bash
unzip haybtech-woocommerce-gateway.zip -d wp-content/plugins/
```

### Via WP-CLI

```bash
wp plugin install haybtech-gateway.zip --activate
```

---

## Configuration

1. **WooCommerce > Settings > Payments**.
2. Click **HayBTech**.
3. Fill in:

| Field                 | Description                                                                                                  |
|:----------------------|:-------------------------------------------------------------------------------------------------------------|
| **Enable/Disable**    | Toggle the payment method                                                                                    |
| **Title**             | Shown at checkout                                                                                            |
| **Description**       | Shown under the title                                                                                        |
| **Test Mode**         | Use sandbox credentials (defaults to ON)                                                                     |
| **Secret Key (Live)** | `sk_live_...` from your HayBTech dashboard — **encrypted at rest** after save                                |
| **Secret Key (Test)** | `sk_test_...` for sandbox — **encrypted at rest** after save                                                 |
| **Webhook Secret**    | `whsec_...` from Dashboard > Webhooks (paste only once; re-saved encrypted)                                  |
| **Success URL**       | *Optional.* Override the post-payment redirect. Supports `{order_id}` / `{order_key}`. HTTPS required in Live. |
| **Cancel/Failed URL** | *Optional.* Override the post-cancel / post-failure redirect (single URL — HayBTech & Wave convention).      |
| **Debug log**         | Send events to WooCommerce > Status > Logs                                                                   |

> **Security note** — Secrets pasted in plaintext are immediately re-encrypted with **AES-256-GCM** (KEK derived from your WordPress salts) on save. Subsequent reads decrypt transparently. Rotate your salts → secrets become unreadable, just like a `wp-config.php` salt rotation invalidates active sessions; you'll need to re-paste them. This is intentional and matches WordPress's own security model.

1. **Save changes**. The plugin will install custom tables on first activation (see [Custom Tables](#custom-tables)) and schedule a daily maintenance cron.

---

## Webhook Setup

In your HayBTech Dashboard, add a new endpoint:

```text
https://your-store.com/wp-json/haybtech/v1/webhook
```

Subscribe to (at least) these events:

- `payment.success`
- `payment.failed`
- `payment.refunded`
- `payment.partially_refunded`

Copy the endpoint secret (`whsec_...`) and paste it into the gateway settings.

> Stores configured before 1.1.0 with the legacy URL (`?wc-api=wc_haybtech_gateway`) keep working — no migration required.

---

## Custom Redirect URLs

By default the customer is sent back to WooCommerce's own thank-you / cancel-order pages after paying. Stores running a custom funnel (campaign landing pages, abandoned cart recovery, A/B-tested confirmation flows) can override either redirect from the gateway settings:

- **Success URL** — replaces WC's thank-you page (called after `payment.success`).
- **Cancel/Failed URL** — replaces WC's cancel-order page (called both on user cancellation and PSP failure — single URL by design).

Just paste a plain URL — no templating syntax needed. The plugin **automatically appends** two query parameters so your landing page can identify and authenticate the order:

| Param     | Value                                                                                          |
|:----------|:-----------------------------------------------------------------------------------------------|
| `order_id`| WooCommerce order numeric id (e.g. `29`)                                                       |
| `key`     | WooCommerce order key (e.g. `wc_order_abc123`) — opaque, server-side verifiable, anti-IDOR     |

Example:

You configure → `https://shop.example/merci`
Customer is redirected to → `https://shop.example/merci?order_id=29&key=wc_order_abc123`

If your URL already has its own query string (e.g. for UTM tracking), the plugin merges correctly:

You configure → `https://shop.example/merci?utm_source=hbt`
Customer is redirected to → `https://shop.example/merci?utm_source=hbt&order_id=29&key=wc_order_abc123`

On your landing page, verify the order belongs to the visitor before showing details:

```php
$order = wc_get_order((int) $_GET['order_id']);
if (! $order || ! hash_equals($order->get_order_key(), (string) $_GET['key'])) {
    wp_die('Lien invalide.');
}
echo 'Merci pour votre commande #' . $order->get_id();
```

**HTTPS guard** — in Live mode (Test Mode unchecked), an HTTP URL is rejected and the plugin silently falls back to the WC default. An entry is written to the audit log with event `redirect_url_rejected_insecure` so you can detect misconfiguration. Local hostnames (`.test`, `.local`, `localhost`, `127.0.0.1`) are always allowed for dev work.

If either field is left blank, the WC default kicks in — no migration required from 1.1.x.

---

## Refunds

From WooCommerce 1.1.0 onward, refunds initiated in **WC > Orders > [order] > Refund** are pushed to HayBTech automatically. Both full and partial refunds are supported.

Error codes you may see in the admin notice:

| Code                          | Meaning                                              |
|:------------------------------|:-----------------------------------------------------|
| `transaction_not_found`       | No HayBTech transaction is linked to this order      |
| `transaction_not_refundable`  | Payment state does not allow a refund (e.g. failed)  |
| `refund_exceeds_refundable`   | Amount > what's left of the original payment         |

---

## How It Works

1. Customer selects **HayBTech** at checkout.
2. Plugin creates a HayBTech payment (`POST /v1/payments`) with an `Idempotency-Key` tied to the order key.
3. Customer is redirected to the HayBTech hosted page and pays with their preferred provider.
4. HayBTech signs the webhook (`X-Haybtech-Signature`) and `POST`s to your endpoint.
5. Plugin verifies the HMAC signature, normalises the envelope, deduplicates by `event.id`, and updates the order.
6. Customer returns to the WooCommerce confirmation page.

---

## Plugin Structure

```text
haybtech-woocommerce-gateway/
├── haybtech-gateway.php                       # Bootstrap (HPOS, Blocks, REST route, PHP 7.4 guard)
├── assets/
│   └── js/
│       └── blocks.js                          # Cart/Checkout Blocks integration
├── includes/
│   ├── class-wc-haybtech-gateway.php          # Gateway: process_payment + process_refund + webhook
│   ├── class-wc-haybtech-blocks.php           # AbstractPaymentMethodType registration
│   └── sdk/                                   # Embedded PHP SDK (zero deps, PHP 7.4-compatible)
│       ├── polyfills.php                      # str_starts_with / str_contains for PHP 7.4
│       ├── HayBTech.php                       # Static facade
│       ├── HayBTechClient.php                 # cURL transport
│       ├── HayBTechResponse.php               # ArrayAccess response wrapper
│       ├── Webhook.php                        # HMAC-SHA256 verifier
│       ├── Resources/
│       │   ├── Payments.php
│       │   ├── Refunds.php                    # NEW in 1.1.0
│       │   └── Webhooks.php
│       └── Exceptions/
│           ├── HayBTechException.php
│           ├── ApiException.php
│           └── SignatureException.php
```

---

## Security

The plugin layers eight independent defenses on the webhook entry point — any one of them is enough to reject a forgery.

| # | Layer                                  | What it does                                                                                   |
|:-:|:---------------------------------------|:-----------------------------------------------------------------------------------------------|
| 1 | Per-IP rate limit                      | 60 hits/min/IP (transient token-bucket). Caps log + audit flooding.                            |
| 2 | Optional IP allowlist                  | Filter `haybtech_webhook_ip_allowlist` accepts IPs + CIDR (v4/v6).                             |
| 3 | Payload size cap                       | 1 MB hard cap on the raw body (anti-OOM).                                                      |
| 4 | HMAC-SHA256 verification               | `hash_equals` constant-time comparison, 5-minute replay window.                                |
| 5 | Constant-time response padding         | Failed responses padded to ≥ 50 ms (anti timing-oracle on HMAC).                               |
| 6 | Persistent event deduplication         | `wp_haybtech_webhook_events.event_hash` PK + `INSERT IGNORE` (race-safe across workers).       |
| 7 | Strict structural validation           | Event type regex `^[a-z][a-z0-9_.]{2,63}$`, event id `^[A-Za-z0-9_\-]{8,128}$`.                |
| 8 | Audit trail                            | `wp_haybtech_audit_log` records every decision branch (rate-limited / denied / signed / processed). |

Other safeguards across the plugin:

- **Secrets at rest** — AES-256-GCM (KEK from WP salts), authenticated → DB tampering surfaces as decrypt failure (no silent garbage). Legacy plaintext migrated transparently.
- **HTTPS guard** — `process_payment` refuses non-HTTPS callback URL in non-test mode (anti-MITM webhook).
- **CRLF guard** on the API key (`HayBTechClient` rejects `\r\n` to prevent header injection).
- **Sensitive key masking** in `__debugInfo()` and `ApiException::getRawResponse()` (recursive walk on keys `secret`/`password`/`token`/`key`/`pin`/`cvv`).
- **Audit log redaction** — same recursive walk before persisting context.
- **Refund whitelist** — transaction id format checked, amount capped at order total, reason stripped + length-capped (anti log/audit pollution).
- **Customer-facing error mapping** — API error codes mapped to neutral i18n strings; raw error detail stays in WC logs only.
- **Idempotency-Key** on payments and refunds (browser back, slow connection, WC retry).
- **`.htaccess` hardening** dropped into `includes/` and `includes/sdk/` on activation (blocks direct PHP execution if the plugin dir is web-exposed by a misconfigured host).
- **`__sleep` poison** on `HayBTechClient` (`serialize()` throws — prevents accidental session/cache leakage of the API key).

---

## Custom Tables

The plugin's activator creates two tables. `dbDelta()` is used so re-activation is idempotent.

### `wp_haybtech_webhook_events` — webhook deduplication

| Column         | Type                  | Purpose                                                                    |
|:---------------|:----------------------|:---------------------------------------------------------------------------|
| `event_hash`   | `CHAR(64)` (PK)       | `SHA256(event_id)` — keeps the row fixed-width and never stores the raw id |
| `order_id`     | `BIGINT UNSIGNED`     | Linked WC order (nullable for legacy payloads)                             |
| `event_type`   | `VARCHAR(64)`         | e.g. `payment.success`                                                     |
| `processed_at` | `DATETIME`            | UTC timestamp of first sighting                                            |

**Retention**: 30 days (pruned daily).

### `wp_haybtech_audit_log` — security audit trail

| Column        | Type                 | Purpose                                                            |
|:--------------|:---------------------|:-------------------------------------------------------------------|
| `id`          | `BIGINT` AI (PK)     |                                                                    |
| `event`       | `VARCHAR(64)`        | e.g. `webhook_signature_fail`, `settings_changed`, `refund_attempted` |
| `order_id`    | `BIGINT UNSIGNED`    |                                                                    |
| `user_id`     | `BIGINT UNSIGNED`    | Current WP user when applicable                                    |
| `ip`          | `VARCHAR(45)`        | IPv4 or IPv6                                                       |
| `user_agent`  | `VARCHAR(255)`       | Truncated                                                          |
| `context`     | `LONGTEXT`           | JSON, sensitive keys auto-redacted                                 |
| `created_at`  | `DATETIME`           | UTC                                                                |

**Retention**: 90 days (pruned daily).

Both tables are dropped on `uninstall.php` (when the user removes the plugin, not just deactivates).

---

## Filters

Theme/MU-plugin authors can extend behavior without forking:

| Filter                              | Default | Purpose                                                                                       |
|:------------------------------------|:--------|:----------------------------------------------------------------------------------------------|
| `haybtech_webhook_ip_allowlist`     | `[]`    | Array of IPs or CIDR ranges (v4/v6). Empty = no restriction.                                  |
| `woocommerce_haybtech_icon`         | `''`    | URL of the icon shown next to the gateway title at checkout.                                  |

Example — restrict the webhook endpoint to HayBTech's outbound IPs only:

```php
add_filter('haybtech_webhook_ip_allowlist', function ($list) {
    return array_merge($list, [
        '52.74.0.0/16',     // example
        '2001:db8::/32',    // IPv6 supported
    ]);
});
```

---

## Troubleshooting

| Issue                                          | Cause / Solution                                                                                                       |
|:-----------------------------------------------|:-----------------------------------------------------------------------------------------------------------------------|
| Gateway not appearing in Payments tab          | WooCommerce inactive **or** store currency not in `XOF/XAF/GNF/EUR/USD` **or** secret key empty.                       |
| Gateway not visible in the Checkout Block      | Confirm WC ≥ 8.3 and clear the page cache.                                                                             |
| Webhook returns 400 `invalid_signature`        | Re-copy the `whsec_...` from the dashboard; check server clock (NTP drift > 5 min triggers replay-window rejection).   |
| Webhook returns 400 `invalid_event_type`       | Payload tampering or non-HayBTech sender — check audit log for IP.                                                     |
| Webhook returns 413 `payload_too_large`        | Body > 1 MB — investigate; legitimate HayBTech payloads are < 10 KB.                                                   |
| Webhook returns 429 `rate_limited`             | One IP exceeded 60 hits/min — usually a misconfigured retry loop or forged-signature flood. Inspect the `ip` audit column. |
| Webhook returns 403 `ip_not_allowed`           | `haybtech_webhook_ip_allowlist` filter is active and the source IP isn't whitelisted.                                  |
| Webhook returns 503 `webhook_secret_not_configured` | The `webhook_secret` field is empty (or could not be decrypted — see next row).                                  |
| Secrets stop decrypting after WP salt rotation | Expected behavior: rotating `AUTH_KEY`/`SECURE_AUTH_KEY` invalidates the KEK. Re-paste the keys in the gateway settings. |
| Orders stuck on `pending`                      | Confirm the webhook URL is reachable from HayBTech's network; check the audit log for `webhook_order_not_found`.       |
| Refund fails `transaction_not_found`           | `_haybtech_transaction_id` order meta missing — order created before 1.1.0; refund manually via dashboard.             |
| `wp_haybtech_*` tables missing                 | Plugin was placed on the filesystem without going through activation. Deactivate + Activate again.                     |
| Daily cleanup not running                      | Confirm WP cron is alive (`wp cron event list`). Custom tables grow unbounded otherwise.                               |

Enable **Debug log** in settings, then check **WC > Status > Logs** (source: `haybtech-gateway`) for detail. For security investigations, query `wp_haybtech_audit_log` directly:

```sql
-- Recent webhook decisions
SELECT created_at, event, ip, context FROM wp_haybtech_audit_log
  WHERE event LIKE 'webhook%' ORDER BY id DESC LIMIT 50;

-- Forged-signature attempts in last 24h
SELECT ip, COUNT(*) FROM wp_haybtech_audit_log
  WHERE event = 'webhook_signature_fail' AND created_at > NOW() - INTERVAL 1 DAY
  GROUP BY ip ORDER BY 2 DESC;
```

---

## Migration from 1.0.x

No manual action required. Existing webhook URLs (`?wc-api=wc_haybtech_gateway`) keep working. New stores should use `/wp-json/haybtech/v1/webhook`.

Orders created before 1.1.0 won't have a `_haybtech_transaction_id` meta and therefore can't be refunded via the plugin — refund them directly from the HayBTech dashboard.

---

MIT License
