# Storefront BTCPay Security Review

Original review date: 2026-08-12  
Updated: 2026-11-18 (warden audit cross-check)  
Updated: 2026-12-13 (P1/P2 fix wave: R-06 … R-10)  
Scope: `Storefront_BTCPay` Magento 2 module

This document tracks only the findings that are still open. Fixed findings from
the 2.0.12 critical patch, the 2.0.13 hardening release, the post-2.0.13
webhook-secret encryption follow-up, and the webhook hardening series
(#30–#32: one-time pairing token, secret encryption, body-size limit,
delivery dedup, constant-time compare, XSS fixes) have been removed.

## Executive summary

The payment-integrity fixes shipped in 2.0.12 and the hardening shipped in 2.0.13
are no longer tracked here. That work covered arbitrary order cancellation,
cross-order invoice substitution, invoice amount/currency/store validation,
replayable API-key pairing, API-key and webhook-secret encryption at rest,
webhook body-size limits, admin XSS, and plain-HTTP warnings.

The items below are non-critical hardening and correctness follow-ups. They
should be addressed in separate, reviewable changes with their own compatibility
and integration testing. None is a known active exploit path in the current
configuration.

## Warden audit cross-check (2026-11-18)

The warden audit corpus (btcpay-integrations project) holds 34 findings for this
module. Every group was verified against `master` @ `8493456`. Results:

**Confirmed fixed in code (warden states should become `fixed`):**

- `urpfaq` — webhook secret now `bin2hex(random_bytes(32))`
  (`BTCPayService::createWebhookSecret()`), no `rand()` anywhere.
- `x9lgpv` / `1alim2g` — the old `hashApiKeyPairingSecret` scheme was removed
  entirely and replaced by `createPairingToken()`: 256-bit random, stored only
  as a SHA-256 hash, single-use via an atomic conditional DELETE, TTL-checked,
  bound to the exact normalized base URL. The apiKey is validated against the
  paired server before it is persisted.
- `1ke3prv` — API key is encrypted at rest (`encryptor->encrypt()`) and masked
  in the admin UI (`Helper\Data::maskApiKey()`).
- `7lwuia` — `Plugin/WebhookBodySizeLimit.php` caps the public webhook body at
  64 KiB before Magento parses it.
- `ywnk6q` — admin config-output XSS fixed (commit `691d566`, with tests).
- `h5jl4s` — webhook signature compare is `hash_equals()` (`Api/Webhook.php:66`);
  warden still lists this as `refuted`, but it is genuinely **fixed** — the
  state should be relabeled.
- `1k7evmo` — webhook replay/idempotency handled by `Model/Webhook/DeliveryTracker.php`
  (atomic claim per delivery ID, released on failure) plus the
  `$rowsChanged === 1` gate in `updateInvoice()`.

**False positives confirmed as such (states stand):**

- `1v3bkj6` (SSRF via private-IP base URLs) — the pairing token is admin-minted,
  256-bit, single-use, TTL-bound and bound to the exact base URL; the key sent
  to a callback URL is the request's own key, so the stored key is never leaked.
  Blocking private/loopback hosts would also break the supported
  local-testing case.
- `1kdu4k4` (Save without admin auth/CSRF) — token-gated now; admin-session
  auth is impractical because the cross-domain redirect from BTCPay drops the
  Magento admin session (documented in the warden thread).

**Still open, verified in code (added below as R-06 … R-11):**

`1l3zoth` (XSS in status comments), `g2mjbv` (non-atomic settlement),
`1jrpan1` (webhook secret is global across stores — note `9xm7u6` is marked
fixed in warden, but that fix was encryption-at-rest; per-store scoping is
still missing), `wdzv75` (multi-currency throw), `r1nmkm` + `c3j9dd`
(cart-restore race and partial-failure cancel), `1724e7i` (legacy order token)
and `6kizgj` (pairing token not bound to the API key).

**Refutations that hold:** the remaining `refuted` findings
(`12u0dge, 1adp9nl, 1clt4fi, 1do8uvl, 1gi4zwi, 1nc7gaq, 92u9ls, c557sr,
g6l3j0, lmo6ak, o6xmqz, oiwwhj, pkueld, uxa79h, za7xus`) were spot-checked
against the code (signature handling, body-field guards, bccomp at scale 8,
delivery dedup) and the recorded refutation reasoning is sound.

## Remaining findings

| ID | Finding | Status |
| --- | --- | --- |
| R-01 | Late-payment and overpayment reconciliation | Open |
| R-02 | Guest order-lookup cookies contain email and last name | Open |
| R-03 | HTTPS enforcement and checkout-origin validation | Open |
| R-04 | ACL granularity and remaining admin-output escaping audit | Open |
| R-05 | CLI invoice association and exit codes | Open |
| R-06 | Stored XSS in order status-history comments (`1l3zoth`) | **Fixed 2026-12-13** |
| R-07 | Non-atomic settlement: status row committed before invoice/order save (`g2mjbv`) | **Fixed 2026-12-13** |
| R-08 | Webhook secret is global (default scope) across Magento stores (`1jrpan1`, `9xm7u6`) | **Fixed 2026-12-13** |
| R-09 | `getPaymentInfo` throws on multi-currency invoices (`wdzv75`) | **Fixed 2026-12-13** |
| R-10 | Cart restore: no per-order lock, cancel-vs-settle race (`r1nmkm`) / cancel after partial add failures (`c3j9dd`) | **Race fixed 2026-12-13; `c3j9dd` open — P3** |
| R-11 | Hardening: legacy order-return token accepted; pairing token not bound to the API key (`1724e7i`, `6kizgj`) | Open — P3 |

### R-01 — Late-payment and overpayment reconciliation

`BTCPayService::updateInvoice()` handles processing, settled, invalid, and
expired states. A settled invoice that was overpaid only receives an order
comment; it does not enter a dedicated overpaid state or trigger a configurable
merchant action. Late payments after expiry and partial payments also depend on
manual review.

Suggested change: define explicit merchant-facing states or notifications for
overpaid, partially paid, and late-settled invoices, and document the expected
reconciliation workflow.

### R-02 — Guest order-lookup cookies contain email and last name

For guest checkouts, `Controller/Redirect/ForwardToPayment.php` still sets these
30-day public cookies:

- `oar_order_id` (increment ID)
- `oar_billing_lastname`
- `oar_email`

They exist to support the legacy order-lookup flow, but they expose customer
data to any script on the storefront origin and persist after checkout.

Suggested change: remove them where no longer required, or replace them with a
short-lived, order-scoped token that does not contain customer data.

### R-03 — HTTPS enforcement and checkout-origin validation

Plain-HTTP BTCPay URLs now produce a warning in the admin configuration and on
the pairing success page, but HTTP remains allowed for local testing. There is no
`Origin`/`Referer` enforcement on the browser-return flow and no hard HTTPS
requirement for production.

Suggested change: add a production-mode check that rejects or strongly warns on
non-HTTPS BTCPay URLs, and consider origin validation on return endpoints where
it does not break legitimate cross-site returns.

### R-04 — ACL granularity and remaining admin-output escaping audit

- `Controller/Adminhtml/Apikey/Generate.php` uses the broad
  `Magento_Payment::payment` ACL resource.
- `Controller/Adminhtml/Invoice.php` uses `Storefront_BTCPay::top_level`, which
  is not defined in `etc/acl.xml`. Only `Storefront_BTCPay::invoice` and the
  commented-out `Storefront_BTCPay::invoice_update` exist, so the invoice admin
  controllers should be aligned with a defined resource.
- The reported permission/store-name XSS in the admin configuration is fixed,
  but a full audit of admin output sinks is still advisable.

Suggested change: define and use a dedicated ACL resource for the invoice
listing and a narrower resource for API-key generation, then audit remaining
admin templates and blocks for unescaped output.

### R-05 — CLI invoice association and exit codes

- `Console/Command/PayOrder.php` creates a BTCPay invoice but does not call
  `saveInvoiceInDb()`, so the local invoice association is missing for
  CLI-created orders.
- It calls `exit(1)` on failure instead of returning a non-zero status through
  the console framework.
- `Console/Command/InvoicesUpdate.php` always returns `0`, even when updates
  fail.

Suggested change: persist the invoice association, return proper exit codes, and
surface per-invoice failures in the command output.

### R-06 — Stored XSS in order status-history comments (`1l3zoth`) — P1

`BTCPayService::updateInvoice()` (lines 399–411 and 501) builds order
status-history comments by raw string concatenation of values taken from the
BTCPay API response (`$paymentInfo['currency']`, `['rate']`,
`['store_currency']`, `$invoiceStatus`) and passes them to
`addCommentToStatusHistory($comment, $status, true)`. Magento renders these
comments as HTML (the code itself relies on that with literal `<br>` tags), and
the third argument makes them visible on the storefront as well. A malicious or
compromised BTCPay server controls those fields end-to-end, so script executed
there escalates into the Magento admin session when an admin opens the order.

Verified: no escaper is used anywhere in `BTCPayService`; the admin config XSS
(`691d566`) fixed a different sink.

Suggested change: escape every BTCPay-sourced value with the injected
`Escaper::escapeHtml()` before concatenation (keep the `<br>` markup), and add
a unit test with a hostile payment-method string.

### R-07 — Non-atomic settlement: status row committed before invoice/order save (`g2mjbv`) — P1

`updateInvoice()` runs `UPDATE btcpay_invoices SET status = ?` (line 414,
autocommit) and gates the entire completion on `$rowsChanged === 1` (line 416).
Only afterwards does it create the Magento invoice (`prepareInvoice()`,
`register()`, transaction save at 447–452) and persist the order. There is no
`beginTransaction()` anywhere in the class. If anything between the UPDATE and
the order save throws, the row is already `Settled`; BTCPay's redelivery then
changes 0 rows, fails the `=== 1` gate, and skips invoice creation — the order
stays `pending_payment` with no invoice and no recovery path
(`updateIncompleteInvoices()` only selects rows that are not settled).

Suggested change: wrap the status UPDATE, invoice creation and order save in one
DB transaction; make the guard a true compare-and-swap
(`… AND status <> 'Settled'`); and when the row is already `Settled` but the
order still `canInvoice()` and has no invoice, re-run the invoice-creation
branch instead of returning early, so a redelivery can complete a partially
applied settlement.

### R-08 — Webhook secret is global (default scope) across Magento stores (`1jrpan1`) — P1

`getWebhookSecret()` / `getStoredWebhookSecret()` (lines 994–1025) read
`CONFIG_WEBHOOK_SECRET` hard-coded at scope `default`, id 0; the
`int $magentoStoreId` parameter of `getWebhookSecret()` is ignored, and
`Helper\Data::getWebhookSecret()` takes no store argument at all. Every store's
BTCPay webhook is registered with the same secret, and `Api/Webhook.php` verifies
every incoming webhook with it. On a multi-store install, a principal who knows
one store's secret (every BTCPay store owner on the same server can read it) can
drive `updateInvoice()` for any other store's invoices — forced/duplicated
order-state transitions and comment injection, not false payments (the invoice
is re-fetched through the authenticated API and bound to the order).

Note: warden finding `9xm7u6` is marked `fixed`, but that fix was the
encryption-at-rest work; per-store secret scoping is still missing.

Suggested change: read the secret at `SCOPE_STORE` for the store resolved from
the signed body's `storeId` (or the invoice row), register each store's webhook
with its own secret, and assert that the body's `storeId` matches the
`btcpay_store_id` configured for the matched invoice row before processing.

### R-09 — `getPaymentInfo` throws on multi-currency invoices (`wdzv75`) — P2

`getPaymentInfo()` (throw at line 1115) aborts as soon as an invoice reports a
second distinct currency. It is called at line 397 before the status UPDATE
whenever the webhook type is `InvoiceReceivedPayment`, so on stores with more
than one currency enabled every such delivery throws, is released for retry,
and retries into the same throw forever. The order still completes via the
separate `InvoiceSettled` delivery (no `logPayment`), so no funds are lost —
but the payment audit trail is never written and the delivery is effectively
dead.

Suggested change: do not throw — either record the paid amount per currency or
pick the invoice currency's rate and continue; alternatively move the
`getPaymentInfo()` call after the status UPDATE so a failure there cannot block
the state transition.

### R-10 — Cart restore: no per-order lock, cancel-vs-settle race, cancel after partial add failures (`r1nmkm`, `c3j9dd`) — P2

`Controller/Cart/Restore.php` guards on
`!$invoice->isExpired() || !canRestoreExpiredOrder($order)` (lines 121–126) and
then mutates (cart re-add at 128–145, `$order->cancel()` at 150) with no lock or
idempotency key: two concurrent requests both pass the guard and both add every
line item (doubled quantities; the second `cancel()` throws inside the outer
catch). Because the invoice status is a snapshot, an invoice that settles
microseconds after the fetch is still canceled here — if the webhook path does
not re-open a canceled order the merchant is left with a canceled-but-paid
order. `canRestoreExpiredOrder()` does re-check `canCancel()`/`hasInvoices()`,
which narrows but does not close the window. Per-item add failures are logged
and skipped, yet the order is canceled unconditionally afterwards.

Suggested change: acquire a per-order lock (Magento `LockManager`) around the
restore; re-read the order state immediately before `cancel()` and short-circuit
if it is no longer cancelable or the freshly fetched invoice is settled or
processing; track per-item failures and only cancel when all items were
restored (or surface a warning); have the webhook path explicitly re-open a
canceled order when a settlement arrives.

### R-11 — Hardening: legacy order-return token accepted; pairing token not bound to the API key (`1724e7i`, `6kizgj`) — P3

Two low-severity hardening items, safe to bundle:

- `ReturnAfterPayment` (lines 108–114) still falls back to
  `isValidLegacyOrderToken()` — a keyless `sha1(orderId-secret-createdAt)` that
  collapses to `sha1("<id>--<createdAt>")` when the order has no `secret`
  field. The checkout-session ownership check bounds the impact, but the
  strong HMAC token can always be downgraded to the weak one. Drop the legacy
  branch (or HMAC it with `protect_code` and bind it to the invoice id), keep
  it only for orders that predate the current scheme.
- `consumePairingToken()` binds the token to the base URL, TTL and single use,
  but not to the API key being installed (`Controller/Apikey/Save.php`). A
  leaked in-flight redirect URL lets the holder install any key valid on that
  BTCPay server (single-store overwrite applies). Include a hash of the
  submitted API key in the token binding (mint → store hash alongside, verify
  at consume time) so the token authenticates the full parameter set.

## Fix wave 2026-12-13 (P1/P2)

All five confirmed, user-impacting findings from the 2026-11-18 triage were fixed
on one branch. R-01 … R-05 and the P3 hardening items (R-10's `c3j9dd` aspect,
R-11) intentionally remain open — they are hardening/product items, not defects
that impact users today.

### R-08 — per-store webhook secrets (`1jrpan1`, `9xm7u6`)

- `BTCPayService::getWebhookSecret($storeId)` now reads
  `payment/btcpay/webhook_secret` at `stores` scope for the given store and only
  falls back to the legacy `default`-scope secret when no store-scoped value
  exists (upgrade compatibility). New secrets are generated **per store** and
  saved at store scope, so `createWebhook()` registers every store's webhook
  with its own secret.
- New `BTCPayService::getWebhookSecretsForBtcPayStore($btcPayStoreId)` resolves
  every Magento store configured with that BTCPay store ID (handles two Magento
  stores sharing one BTCPay store, where BTCPay fires both webhooks) and returns
  all candidate secrets, decrypting them without side effects.
- `Api\Webhook` now resolves the secrets **from the body's `storeId` before
  verification**: an event for BTCPay store A can only be signed with a secret
  of a Magento store that owns A. A secret from one store can no longer
  authorize events for another, and events for unconfigured stores are rejected
  with `Access Denied` instead of being processed as no-ops.

### R-07 — atomic settlement (`g2mjbv`)

`updateInvoice()` now runs the status UPDATE and all order side effects in one
DB transaction on the default connection:

- The guard is a true compare-and-swap: `UPDATE … WHERE order_id = ? AND
  invoice_id = ? AND status <> ?`. Under MySQL's default semantics a failed
  CAS still takes the row lock until commit, so concurrent settled deliveries
  serialize instead of both passing `rowsChanged === 1`.
- If anything between the UPDATE and the order save throws, the transaction
  rolls back and the delivery is released for BTCPay redelivery — a paid order
  can no longer be left uninvoiced by a mid-window crash.
- Recovery branch: when the row is already at the target status but the target
  is `Settled` and the freshly loaded order `canInvoice()` and has no invoice
  (damage from the pre-transaction code), the settlement is completed instead
  of skipped, with an explicit status-history comment.
- Invoice creation moved to `createOrderInvoice()`, which builds a **fresh**
  `Magento\Framework\DB\Transaction` per settlement. The old code used the DI
  singleton, which accumulates objects across calls and re-saves stale ones in
  long cron runs.
- The order object is only saved when something actually changed, so a
  no-op redelivery can no longer overwrite state a concurrent delivery just
  committed.
- `updateIncompleteInvoices()` catches per-row failures so one broken invoice
  no longer aborts the whole cron run.

### R-06 — escaped status-history comments (`1l3zoth`)

Every BTCPay-sourced value in the "Incoming payment" comment (per-currency
received amount, currency code, rate, store currency, timestamp) and the
unknown-status fallback comment is now escaped with the injected
`Escaper::escapeHtml()` before concatenation. The literal `<br>` markup and the
Magento-formatted store-currency amounts (numeric, produced by the price
helper) are left as markup. The comment builder is extracted into
`addPaymentComment()`.

### R-09 — multi-currency payment info (`wdzv75`)

`getPaymentInfo()` no longer throws when an invoice was paid in more than one
currency. It returns one `payments[]` entry per payment method (currency,
received amount, rate, amount converted to store currency), skipping methods
with zero/null paid amounts, and `addPaymentComment()` renders one
"Received / Rate" pair per currency. `InvoiceReceivedPayment` webhooks for
multi-coin stores are recorded and no longer retry forever.

### R-10 — restore vs settlement race (`r1nmkm`)

- Both `Cart/Restore` and webhook settlement processing now take the same
  per-order lock (`LockManager`, name `btcpay_order_<id>`, 10 s wait). Restore
  can no longer interleave with a settlement of the same order; concurrent
  restores serialize too, closing the double-add and double-cancel window.
- Restore re-checks its guard under the lock and, immediately before
  cancelling, loads the order **fresh from the DB** (`OrderFactory` +
  resource load — `OrderRepository::get()` returns cached instances, which
  would have defeated a re-read). A paid order is never canceled; when it is
  no longer cancelable the cart restore still completes and the cancel is
  skipped with a log entry.
- A settlement arriving for an already-canceled order (late
  `afterExpiration` payment) does not silently re-open it — Magento cannot
  un-cancel safely — but now writes a visible
  "Payment confirmed, but the order was already canceled." status-history
  comment instead of doing nothing.

## Verification status

- Module PHPUnit suite: **72 tests, 234 assertions, 0 failures** on the
  2026-12-13 fix branch (was 48 tests / 135 assertions). New coverage:
  per-store secret resolution and precedence with strict eq-filter collection
  mocks, store-bound webhook signature verification (unknown store,
  wrong-store secret, missing store id all rejected), restore lock failure /
  paid-order skip / invoice skip / unlock-on-exception paths, the delivery
  tracker's acquired/processing/completed lifecycle including orphan-claim
  stealing, shared-webhook-url sibling resolution, and the atomicity of the
  webhook secret + webhook ID registration. The remaining PHPUnit "notices"
  are PHP 8.5 deprecation notices raised inside Magento core and are
  pre-existing.
- `bin/magento setup:di:compile` passes with the new constructor signatures.
- `setup:upgrade` applies the encryption data patches idempotently, creates
  `btcpay_webhook_deliveries` and upgrades it to 2.0.4 (claim `status`
  column); encrypted values decrypt to the expected format.
- **Live verification 2026-12-14** on the migrated dev install, published at
  `https://magento2.dev.nogw.xyz` (frp tunnel, base URLs cut over from the
  retired ngrok domain): web smoke test proved the store-bound verification —
  a payload for the store's BTCPay store ID signed with the new per-store
  secret returns `200 true`, the same payload signed with the retired legacy
  default-scope secret is rejected with Access Denied, unsigned requests fail
  at the application level (no redirect), and redelivery dedup keeps a single
  `btcpay_webhook_deliveries` row.
- **Legacy-secret migration**: BTCPay only reveals the webhook secret at
  creation, so `installWebhookIfNeeded()` now re-registers a webhook that is
  still signed with the legacy global secret (checked via
  `hasStoreWebhookSecret()`), and `createWebhook()` always mints/uses a fresh
  per-store secret via `getOrCreateStoreWebhookSecret()` instead of falling
  back to the legacy value. Migration happens automatically the first time
  the plugin checks the installation per store; it was exercised live on the
  dev install (webhook recreated, per-store secret stored, legacy secret
  rejected afterwards).
- A full live checkout (order → invoice → settlement → webhook → return) and a
  Magento database-backed integration test are still required before production
  deployment.

## Magento platform status and upgrade notes

The installed application is Magento Open Source 2.4.6-p7 according to both
`bin/magento --version` and `composer.lock`. The root `composer.json`
`"version": "2.4.6-p1"` value is stale metadata; Adobe documents that this
metadata is superficial rather than functional.

`composer audit --locked` currently reports 53 advisories affecting 20 locked
packages (18 high, 23 medium, 8 low, and 4 without a severity) plus 3 abandoned
packages. This is a platform-level reason to prioritize the Magento upgrade; it
is separate from the module findings above.

As of 2026-08-12, Adobe lists these latest releases:

- 2.4.6-p15
- 2.4.7-p10
- 2.4.8-p5
- 2.4.9 (there is no 2.4.9-p1 yet)

Adobe lists the end of regular support for the 2.4.6 line as 2026-08-11.

Sources:

- [Adobe released versions](https://experienceleague.adobe.com/en/docs/commerce-operations/release/versions)
- [Adobe system requirements](https://experienceleague.adobe.com/en/docs/commerce-operations/installation-guide/system-requirements)
- [Adobe Composer upgrade procedure](https://experienceleague.adobe.com/en/docs/commerce-operations/upgrade-guide/implementation/perform-upgrade)

The current local DDEV configuration uses PHP 8.3, Composer 2.10, MariaDB 10.4,
and Elasticsearch 7.17.6. PHP and Composer are already suitable for 2.4.8-p5,
but the database and search services must be upgraded before moving to a newer
Magento minor line. In particular:

- 2.4.7-p10: PHP 8.2/8.3, MariaDB 10.11 or 11.8, OpenSearch 2.19 or 3,
  Composer 2.10.
- 2.4.8-p5: PHP 8.3/8.4, MariaDB 11.4 or 11.8 (or MySQL 8.4),
  OpenSearch 3, Composer 2.10.
- 2.4.9: Adobe's supported on-premises stack lists PHP 8.5, MariaDB 12.3
  (or MySQL 8.4), OpenSearch 3, and Composer 2.10.

Do not use `--ignore-platform-reqs` to force the upgrade.

### Composer command template

Run these from the Magento root in a staging clone, after backups and after the
target PHP/extensions and services are available:

```bash
# Restore the constraint changed by the failed standalone plugin update.
# ^2.0.4 is the constraint in Magento 2.4.8-p5's root template and still
# permits Composer to select root-update-plugin 2.0.6 during the full update.
ddev composer require magento/composer-root-update-plugin:"^2.0.4" --no-update

ddev exec bin/magento maintenance:enable
ddev composer require-commerce magento/product-community-edition 2.4.8-p5 \
  --no-update --interactive-root-conflicts
ddev composer update
```

Do not update `magento/composer-root-update-plugin` by itself while the project
still has the Magento 2.4.6 root constraints. That leaves the old
`symfony/process <=5.4.23` pin in place, which conflicts with both current
Composer and Composer's security-advisory blocking. The installed plugin 2.0.4
is already able to run `require-commerce`; the `require-commerce --no-update`
step first replaces the obsolete Magento-managed root constraints, and the full
`composer update` then updates the plugin and all other dependencies together.

Keep Composer's advisory blocking enabled. Do not add the reported PKSA IDs to
an ignore list and do not use `--no-blocking` or `policy.advisories.block=false`
for this upgrade.

The sequence above was reproduced against a throwaway copy of this project's
Composer files. A full `composer update --dry-run` resolved successfully to
Magento 2.4.8-p5, root-update-plugin 2.0.6, `symfony/process` 6.4.41,
PHPUnit 10.5.64, and MFTF 5.3.0. A partial package-only update did not resolve;
the final command must be the full `ddev composer update` shown above.

Choose one target rather than running every version sequentially. Replace
`2.4.8-p5` in the `require-commerce` command with one of:

- `2.4.6-p15` for the smallest immediate security-patch jump;
- `2.4.7-p10` for that release line;
- `2.4.9` only after the 2.4.9 infrastructure and extension compatibility work
  is complete.

For this installation, 2.4.8-p5 is the more practical medium-term target.
2.4.7-p10 has a shorter remaining support window, while 2.4.9 requires a much
larger platform jump and should first pass a full staging checkout and extension
compatibility test.

After Composer succeeds, follow the normal deployment sequence:

```bash
ddev exec bin/magento setup:upgrade
ddev exec bin/magento setup:di:compile
ddev exec bin/magento setup:static-content:deploy -f
ddev exec bin/magento indexer:reindex
ddev exec bin/magento cache:flush
ddev exec bin/magento maintenance:disable
```

Also restore cron/consumers according to the deployment process and verify a full
BTCPay payment, webhook delivery, success return, expired invoice, and cart
restore in staging.
