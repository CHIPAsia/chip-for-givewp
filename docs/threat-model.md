# Threat model: CHIP for GiveWP
<!-- threat-model-format: 1 -->

## System
A WordPress plugin (GPLv3, PHP ≥ 7.4, WordPress ≥ 6.3) that adds the CHIP Malaysian payment gateway to GiveWP as a donation method, via the legacy gateway (`chip`) and the GiveWP 3.0 block gateway (`chip_block`).
It ships as a zip to WordPress.org and GitHub releases, and is installed into `wp-content/plugins/chip-for-givewp` on each merchant's own site, running in the site's PHP process with the site's database and outbound HTTPS access.
Public reachability comes from two `init` hooks that answer query arguments on any URL of the site, plus the donation-form checkout path; everything else is WordPress admin or outbound calls to `https://gate.chip-in.asia/api/v1`.
One install serves one merchant's CHIP account; settings are global with an optional per-form override (assumed: sites are not shared between merchants).
`vendor/`, `.git*`, `.github/`, `.vscode/`, `ci-build/`, `dist/`, `node_modules/` and `.wordpress-org/` are excluded from the published tree. Every other tracked path is published to WordPress.org trunk/tags and to the GitHub release zip, including `tests/`, `scripts/`, `docs/`, `composer.json`, `composer.lock`, `.wp-env.json`, `phpcs.xml`, `phpunit.xml` and `AGENTS.md` (verified: `deploy.yml` builds `dist/` with `git archive HEAD` and excludes only the list above).

## Principals
- P1 Unauthenticated internet client (donor or scanner): chooses any query argument on the site (`donation_id`, `status`, the callback/redirect passphrase), the `X-Signature` header, the raw request body, and the fields of a donation-form submission. Trusted for: nothing.
- P2 CHIP gateway (remote payment provider): chooses the signed webhook payload (`company_id`, `id`, `status`, `purchase.total`) and the API responses (`checkout_url`, payment status, public key, company UID). Trusted for: statements about a payment, but only after the signature verifies or the plugin re-reads the payment with the merchant's secret key.
- P3 WordPress administrator / GiveWP manager: chooses all CHIP settings (secret key, test secret key, brand id, success/cancel URL, payment-method whitelist, due timing) globally and per form; holds `edit_give_payments`, which gates refunds. Trusted for: configuration of its own site; refund authority is bounded by that capability.
- P4 Repository maintainer with tag push / workflow dispatch: chooses what the release pipelines build and deploy, and acts with the `wordpress-org` environment secrets. Trusted for: release content.

## Assets
- A1 CHIP secret key (live and test) and brand id: full API authority over the merchant's CHIP account, including charging and refunding.
- A2 Donation record integrity: amount, currency, status, transaction id and gateway of a GiveWP donation.
- A3 Money movement: refunds issued through CHIP are irreversible reversals of settled funds.
- A4 Webhook authenticity: the company-UID-keyed cached public key (`gwp_chip_public_key_{company_uid}`) and the callback passphrase option `chip-for-givewp-webhook`.
- A5 Donor personal data: email, name and billing address forwarded to CHIP and stored by GiveWP.
- A6 Site integrity and admin session: stored settings values rendered in admin pages and logs.

## Wanted
- W1 A donation moved to `publish`, `failed`, `cancelled` or `refunded` by a request that presented neither a valid `X-Signature`, the callback passphrase, nor a server-side payment lookup that agrees on id, total and status. Where: S1, S4. Why: A2 and A3 are decided here. (assumed)
- W2 A donor-controlled value that changes what GiveWP records as the donation amount/currency/gateway versus what CHIP is asked to charge, including a mismatch that the total check does not catch. Where: S2, S3. Why: underpayment and free completion. (assumed)
- W3 Disclosure of the CHIP secret key or brand id to a principal without `manage_options`, through settings output, logs, error messages, or an API response echoed back. Where: S5, S6, S1. Why: A1. (assumed)
- W4 A redirect to a host the merchant did not configure, from the success, cancel or checkout redirect, reached by a crafted `donation_id`/`status` or a manipulated API response. Where: S1, S2. Why: phishing of donors on a trusted domain. (assumed)
- W5 Injection through listener input or settings values into the raw `wpdb` calls, admin output, or the CHIP request body (`donation_id`, `status`, signature header, per-form settings). Where: S1, S5, S6. Why: A6. (assumed)
- W6 A refund of a donation the caller may not refund, of a non-CHIP donation, or a second refund of the same transaction. Where: S4, S3. Why: A3. (assumed)
- W7 A release artifact or workflow input that publishes code the maintainers did not review, or exposes the SVN credentials. Where: S7. Why: every install would receive it. (assumed)

## Not wanted
None stated in the repository; no `SECURITY.md` or security policy section exists.

## Validation
- V1 A finding names the request, the principal that sends it, and the handler path down to the operation that changes status, money or stored credentials.
- V2 A webhook finding shows the exact control that was bypassed (passphrase comparison, `openssl_verify`, or the API fallback in `handle_processing`) and the response CHIP would have to return for the change to happen.
- V3 An amount or status finding shows the donation record before and after, the CHIP response used, and why the `give_get_payment_total()` comparison did not stop it.
- V4 A secret-disclosure finding shows the response body, log entry or admin page as rendered to a principal that lacks `manage_options`, with the option/meta read that supplied the value.
- V5 An open-redirect finding shows the value is not from merchant settings or a filter, i.e. that P1 or P2 supplies it.
- V6 A refund finding shows the capability check result, the donation's gateway and state, and whether a prior refund was recorded.
- V7 Reproduce locally with `./vendor/bin/phpunit` and `phpcs --standard=phpcs.xml .`; a runtime finding must name the `wp-env` site (`.wp-env.json`) and the option/meta values it needs, since the unit tests mock WordPress and GiveWP.

## Surfaces
### S1 CHIP webhook callback and customer redirect
- paths: `includes/class-chip-givewp-listener.php`
- reached by: P1, P2
- input: `donation_id`, `status`, `chip-for-givewp-callback` (shared passphrase) and `chip-for-givewp-redirect` (fixed constant) query arguments; `X-Signature` header (base64); raw JSON body carrying `company_id`, `id`, `status`, `purchase.total`.
- invariants:
  - I1 A callback is processed only when its passphrase equals the stored `chip-for-givewp-webhook` option, and a redirect only when it carries the fixed redirect passphrase. A cancel redirect must also carry the per-donation signature (`hash_hmac` of the donation id and the requested status with the site salt), so one donation's redirect URL cannot change another donation; `is_redirect_signature_valid()` compares it in constant time and the handler answers 403 through `wp_die()` before touching the donation otherwise (`give_die()` cannot be used here: GiveWP's die handler prints nothing on the front end, which leaves a blank 200). The paid and failed redirects stay usable without a signature because they re-read the payment from the API and match the total. Enforced: `includes/class-chip-givewp-listener.php` `handle_callback`, `handle_redirect`, `get_redirect_signature`, `is_redirect_signature_valid`, `reject_redirect`.
  - I2 When `X-Signature` is present, the raw body is verified with `openssl_verify(..., OPENSSL_ALGO_SHA256)` against the public key for the payload's `company_id` (cached option, else fetched with the merchant secret key) before the payload is trusted; an unverified payload is replaced by `get_payment()` and the request is rejected 403 if that lookup fails. A cache-miss public-key fetch is rate-limited to one attempt per five minutes by a transient, so an unauthenticated request cannot make every hit fetch the key and company UID from the CHIP API. Enforced: `includes/class-chip-givewp-listener.php` `handle_processing`.
  - I3 The CHIP purchase total converted to major units must equal `give_get_payment_total()` for the donation before any status is written. Enforced: `includes/class-chip-givewp-listener.php` `handle_processing`.
  - I4 Completion, cancellation and failure are serialised per donation by a MySQL named lock `gwp_chip_payment_{donation_id}`; a request that cannot take it dies with 409 instead of processing, and `handle_cancel()` reads the payment again inside the lock before writing. Enforced: `includes/class-chip-givewp-listener.php` `handle_processing`, `handle_cancel`, `acquire_donation_lock`.
  - I5 Only donations whose gateway is `chip` or `chip_block` are processed, and the gateway is resolved before any status write, so a cancel or failure redirect cannot change a donation this plugin does not own. `donation_id` enters the handler through `absint()`, including into the lock statements. Enforced: `includes/class-chip-givewp-listener.php` `handle_processing`.
  - I6 A cancel redirect marks a donation `cancelled` only when the donation is not yet paid or refunded, a `_chip_purchase_id` is stored, and a CHIP `get_payment()` lookup succeeds and does not report `paid`; otherwise the status is left unchanged; `should_cancel()` is the single predicate re-evaluated inside the lock immediately before the write. Enforced: `includes/class-chip-givewp-listener.php` `handle_cancel`, `should_cancel`.
  - I7 A failure redirect marks a donation `failed` only when the request is signed — a redirect carrying the per-donation signature, or a callback whose `X-Signature` verified — and the donation is still `pending` or `processing`: `should_fail()` runs inside the lock, and the purchase is read from CHIP again inside the lock before the write, so a payment that completed between the first read and the write is published instead of being recorded failed after the money was taken. An unsigned request still reads and redirects, but writes nothing (`failure_not_signed`, throttled). A settled, refunded or cancelled record is never replaced either. Enforced: `includes/class-chip-givewp-listener.php` `handle_processing`, `should_fail`, `release_payment_lock_and_redirect`.
  - I8 A callback whose `X-Signature` verifies is still only accepted when the purchase id in the body equals the `_chip_purchase_id` stored on the donation (`payload_matches_purchase()`, constant-time compare, 403 otherwise): a signature proves CHIP signed those bytes, not that they describe this donation, so a recorded body cannot settle another donation of the same total or stamp a foreign transaction id on it. Enforced: `includes/class-chip-givewp-listener.php` `handle_processing`, `payload_matches_purchase`.
  - I9 A donation is marked paid only through `publish_donation()` and `should_publish()`, which allow `pending`, `processing`, `failed` and `cancelled` and refuse `refunded` and `publish`: a replayed paid callback cannot put back to paid a record that matches money the merchant has already returned, while a donor who used the cancel link and then completed the payment still gets `publish`, because the money was taken. Enforced: `includes/class-chip-givewp-listener.php` `publish_donation`, `should_publish`.
- sinks: `give_update_payment_status()` (cancelled/failed/refunded), `Give_Payment::save()` setting `status = publish` and `transaction_id`, raw `$wpdb` lock queries (prepared, with an `absint()` id), `update_option( 'gwp_chip_public_key_*' )`, `wp_redirect()` to the merchant-configured success/cancel URL, outbound `get_payment()` with the secret key.

### S2 Legacy gateway checkout
- paths: `chip-for-givewp.php`, `includes/class-chip-givewp-purchase.php`
- reached by: P1
- input: the GiveWP checkout submission that fires `give_gateway_chip` (`give-gateway`, `give-form-id`, `give-price-id`, billing fields) and the resolved donation amount/currency; billing fields are rendered only when the form enables them.
- invariants:
  - I1 `create()` returns unless the submitted gateway is `chip`, and refuses to continue when the merchant disabled CHIP for the form (`_give_customize_chip_donations` = `disabled`), when the donation amount is below 1, or when the currency is not MYR, sending the donor back to checkout instead of creating a payment. The gateway list is a filter and is not relied on for this. Enforced: `includes/class-chip-givewp-purchase.php` `create`, `Chip_Givewp_Helper::is_chip_disabled_for_form`.
  - I2 The donation is created through `give_insert_payment()` with `status = pending` and `gateway = chip` before any CHIP call; the CHIP purchase id is stored in `_chip_purchase_id`. Enforced: `includes/class-chip-givewp-purchase.php` `create`.
  - I3 The donor is redirected only to `checkout_url` from the CHIP response, passed through `esc_url_raw()` and the `gwp_chip_checkout_url` filter; a response without an `id` sends the donor back to checkout. Enforced: `includes/class-chip-givewp-purchase.php` `create`.
  - I4 The instruction block is built from the form's `chip-content` setting and printed through `wp_kses_post()`, with the legacy `give_before_chip_info_fields` hook detached after its first run. Enforced: `includes/class-chip-givewp-purchase.php` `cc_form`, `billing_fields` in `chip-for-givewp.php`.
- sinks: `give_insert_payment()`, `give_update_meta()`, `give_insert_payment_note()` (logs the checkout URL), outbound `create_payment()` with the secret key and brand id, `wp_redirect()`/`give_die()`.

### S3 GiveWP 3.0 block gateway
- paths: `includes/block/**`
- reached by: P1, P2, P3
- input: the block-form donation that GiveWP passes as a `Donation` model (`formId`, `id`, `email`, `firstName`/`lastName`, `formTitle`, `amount`); gateway script content from the form's `chip-content` setting; a refund request GiveWP routes to the gateway.
- invariants:
  - I1 `createPayment()` takes the amount, currency, form and donor fields from the `Donation` model and the form settings, never from request data, refuses a form the merchant disabled for CHIP, and refuses to redirect unless the CHIP response contains an `id`. Enforced: `includes/block/class-chipgateway.php` `createPayment`.
  - I2 A failed CHIP call is converted to `PaymentGatewayException` with the response detail only under `WP_DEBUG`; otherwise the donor sees a generic message. Enforced: `includes/block/class-chipgateway.php` `createPayment`.
  - I3 `refundDonation()` marks the donation `refunded` only after CHIP returns a refund `id`. Both refund paths record `chip_is_refunded` through `give_update_payment_meta()` before the status changes and refuse when `is_donation_refunded()` reports the flag or a `refunded` status, under a per-donation lock `gwp_chip_refund_{donation_id}` that is re-checked inside. Enforced: `includes/block/class-chipgateway.php` `refundDonation`, `includes/class-chip-givewp-helper.php` `is_donation_refunded`, `mark_donation_refunded`, `acquire_donation_lock`.
  - I4 The gateway is registered through GiveWP's `PaymentGatewayRegister` on `givewp_register_payment_gateway`, so GiveWP core owns the route, nonce and capability checks for creation and refund. Enforced: `includes/block/class-chip-givewp-block.php` `add_actions`.
- sinks: outbound `create_payment()`/`refund_payment()`, `RedirectOffsite` to the CHIP `checkout_url`, `give_update_meta()`, `give_update_payment_status()`, donation note insertion and the `give_donor-note_email_notification` action.

### S4 Admin refund button (AJAX)
- paths: `includes/admin/class-chip-givewp-refund-button.php`, `includes/js/refund.js`
- reached by: P3
- input: `action=gwp_chip_refund`, the `gwp_chip_refund_payment` nonce, and `donation_id` from the donation-details page; the button is rendered only for completed `chip`/`chip_block` donations that have a transaction id, and the feature is skipped when `GWP_CHIP_DISABLE_REFUND_PAYMENT` is defined.
- invariants:
  - I1 The handler verifies the `gwp_chip_refund_payment` nonce with `check_admin_referer()` and requires `current_user_can( 'edit_give_payments', $donation_id )` before reading the donation or calling CHIP. Enforced: `includes/admin/class-chip-givewp-refund-button.php` `refund`.
  - I2 The handler proceeds only for a non-empty `absint()` donation id, a completed donation, a gateway of `chip`/`chip_block`, a stored CHIP transaction id and an unrefunded donation, takes the same per-donation refund lock as the block path, and marks the donation `refunded` only after CHIP returns a refund `id`. Enforced: `includes/admin/class-chip-givewp-refund-button.php` `refund`.
- sinks: outbound `refund_payment()`, `give_update_payment_status( ..., 'refunded' )`, donation note insertion and the donor-note email action, `die()` of rendered note HTML.

### S5 Admin settings (global and per form) and credential lifecycle
- paths: `includes/admin/class-chip-givewp-admin-settings.php`, `includes/admin/class-chip-givewp-admin-global-settings.php`, `includes/admin/class-chip-givewp-admin-metabox-settings.php`, `includes/js/metabox.js`, `uninstall.php`
- reached by: P3
- input: secret key, test secret key, brand id, `chip-content` (wysiwyg), billing toggle, due-strict toggle and timing, success/cancel URLs, payment-method whitelist, and the per-form `_give_customize_chip_donations` selector.
- invariants:
  - I1 The plugin registers no settings-save handler of its own: fields are declared through `give_get_settings_gateways` / `give_metabox_form_data_settings`, so GiveWP core performs the capability check, nonce and persistence for every write. Enforced: `includes/admin/class-chip-givewp-admin-global-settings.php` `register_setting_fields`, `includes/admin/class-chip-givewp-admin-metabox-settings.php` `metabox_fields`.
  - I2 Field ids are `chip-*` globally and `_give_chip-*` per form, and every read goes through one resolver that picks option or meta from the `_give_customize_chip_donations` value. Enforced: `includes/class-chip-givewp-helper.php` `get_fields`.
  - I3 The per-form tab is added only when the CHIP gateway is active for the site, and its icon URL is escaped with `esc_url()`. Enforced: `includes/admin/class-chip-givewp-admin-metabox-settings.php` `add_tab`.
  - I4 Uninstall deletes the webhook passphrase option, both global CHIP secret keys inside the `give_settings` option array (live and test), every per-form `_give_chip-secret-key` / `_give_chip-test-secret-key` row in `postmeta` **and** in GiveWP's `{prefix}give_formmeta` (each table only when it exists), the cached `gwp_chip_public_key_*` options and the `chip_givewp_secrets_encrypted` flag, without requiring GiveWP to be loaded. On a multisite network the cleanup runs once per site through `get_sites()` and `switch_to_blog()`, because WordPress includes `uninstall.php` once, for the site that happens to handle the request. Enforced: `uninstall.php`.
  - I5 The two secret keys are stored through `Give\Framework\Support\Encryption` when it is available (GiveWP 4.21.0.1+, `GIVE_DISABLE_ENCRYPTION` unset), decrypted for every reader — `give_get_option_*`, the settings screen through `give_admin_field_get_value`, and per-form meta through `get_fields()` — and a value that cannot be decrypted reads as an empty string, hides the CHIP gateways and warns an administrator, without ever overwriting the stored ciphertext with an empty value. Enforced: `includes/class-chip-givewp-secrets.php`.
- sinks: option and post-meta writes performed by GiveWP core, admin page output, direct `postmeta` / `give_formmeta` / `options` deletions in `uninstall.php`.

### S6 CHIP API client and shared helper
- paths: `includes/class-chip-givewp-api.php`, `includes/class-chip-givewp-helper.php`
- reached by: P2 (response data), P3 (configured credentials and whitelist)
- input: request params assembled by S2/S3/S4 from settings and donation data; CHIP JSON responses (`purchases`, `payment_methods`, `public_key`, `company_statements`).
- invariants:
  - I1 Every call goes through `call()` → `request()`, carries `Authorization: Bearer <secret_key>`, and returns `null` unless the transport succeeded, the HTTP status is 2xx, the body decodes to JSON and no `errors` key is present. Enforced: `includes/class-chip-givewp-api.php` `call`, `request`.
  - I2 TLS verification is on unless the `gwp_chip_sslverify` filter explicitly disables it. Enforced: `includes/class-chip-givewp-api.php` `request`.
  - I3 Instances are cached per `md5(secret_key|brand_id)` so one request cannot reuse another credential set's client. Enforced: `includes/class-chip-givewp-api.php` `get_instance`.
  - I4 Callers guard the nullable response with `is_array()`/`array_key_exists()` before reading fields. Enforced: `includes/class-chip-givewp-helper.php` `get_payment_field`, and the guards in `Chip_Givewp_Purchase::create`, `ChipGateway::createPayment`, `Chip_Givewp_Listener::handle_processing`.
  - I5 The payment-method resolver caches `available_payment_methods` in a transient keyed by brand, currency and an amount bucket, and falls back to the expanded whitelist when the API fails. Enforced: `includes/class-chip-givewp-helper.php` `resolve_duitnow_methods`.
  - I6 A log entry never puts the donation or form id in GiveWP's `id` field: `LogModel::save()` treats a non-empty id as an existing row and UPDATEs it, so a call that passed one wrote nothing when that id was free and overwrote an unrelated row when it was not. The id travels in the context. Enforced: `includes/class-chip-givewp-helper.php` `log`.
  - I7 Every listener log entry a public redirect request can reach — `Redirect received`, the empty-id and gateway halts, the rejection and bad-passphrase entries, the signature-verification and fallback entries, the purchase lookup and completion entries, and the cancel entries — goes through `log_throttled()`, one row per five minutes per key, so an anonymous client cannot grow the log table one request at a time or bury the entry an operator needs. The key is fixed per call site and never built from a request value: a key carrying the donation id let a client mint a transient and a row per request by varying the id. The only unthrottled listener entries are `Callback received` (guarded by the secret passphrase) and the once-per-state-transition `Status updated to publish`/`failed` entries. Enforced: `includes/class-chip-givewp-helper.php` `log_throttled`, and the call sites in `includes/class-chip-givewp-listener.php`.
- sinks: outbound HTTPS with the secret key in a header, transient and option writes, GiveWP log entries that include response bodies and settings values.

### S7 Release and deploy pipeline
- paths: `.github/workflows/*.yml`, `scripts/**`
- reached by: P4
- input: pushed `v*.*.*` / `*.*.*` tags, `workflow_dispatch` inputs (`version`, `stage`), repository contents, and the `wordpress-org` environment secrets `SVN_USERNAME`/`SVN_PASSWORD`.
- invariants:
  - I1 SVN deploys run only on a version tag or manual dispatch inside the `wordpress-org` environment, and the plugin tree is produced by `git archive HEAD`, so untracked or generated files are not published. Enforced: `.github/workflows/deploy.yml` `on`, `Prepare plugin folder`.
  - I2 The deployed tree excludes `.git*`, `.github`, `.vscode`, `ci-build`, `dist`, `node_modules` and `.wordpress-org`; every other tracked path is published, including `tests/`, `scripts/`, `docs/`, `composer.json`, `composer.lock` and `.wp-env.json`. Enforced: `.github/workflows/deploy.yml` `Update trunk`.
  - I3 A `trunk` deploy rewrites `Stable tag` to the version currently live on WordPress.org so testing builds do not auto-update merchants. Enforced: `.github/workflows/deploy.yml` `Revert stable tag for trunk deploy`.
  - I4 Release version strings are validated and applied by one script rather than hand-edited across files. Enforced: `.github/workflows/prepare-release.yml`, `scripts/bump-version.sh`.
  - I5 Every workflow action is pinned to a full commit SHA, and each workflow declares explicit least-privilege `permissions:` (`contents: read` for CI; `contents: write` only where a GitHub release or release asset is written, or where `prepare-release.yml` pushes the `release/vX.Y.Z` branch, which additionally requests `pull-requests: write` to open the release PR). Enforced: `.github/workflows/*.yml`, `.github/workflows/prepare-release.yml` `permissions`.
- sinks: the WordPress.org SVN trunk/tags and assets, the GitHub release asset zip, the version files in the repository.

## Global invariants
- G1 CHIP credentials are read only from GiveWP options or form meta via `Chip_Givewp_Helper::get_fields()`; no handler reads a secret from request input. Enforced: `includes/class-chip-givewp-helper.php` `get_fields`.
- G2 Every status or money change is preceded by a CHIP-side fact: a verified signature or an API `get_payment()`, plus a total match. Enforced: `includes/class-chip-givewp-listener.php` `handle_processing`, `includes/admin/class-chip-givewp-refund-button.php` `refund`, `includes/block/class-chipgateway.php` `refundDonation`.
- G3 The plugin requires `defined( 'ABSPATH' ) || exit;` at the top of every PHP file it ships. Enforced: all files under `includes/`, `chip-for-givewp.php`, `uninstall.php`.

## Revision

This document describes the plugin after the security work of December 2026, which closed the findings of two audit runs.

### 1.4.4

- the cancel redirect requires the per-donation signature and answers 403 before reading the donation, and the bare `exit` on a foreign gateway was replaced by the same 403;
- the cancel write takes the per-donation lock and re-reads the payment inside it;
- the refund flag is written by both refund paths, both paths serialise on a per-donation refund lock, and the AJAX handler applies the eligibility its button does;
- the per-form CHIP setting is enforced in both create paths, and the form-builder exemption reads the admin screen instead of the request URI;
- uninstall cleans `give_formmeta` as well as `postmeta`, plus the cached public keys and the migration flag;
- the secret keys are encrypted at rest when GiveWP can do it, and an unreadable key hides the gateway instead of failing at checkout;
- log entries no longer pass the donation id as the log row id, so entries written with an id appear in Tools → Logs.

Assumptions at 1.4.4: the refund lock is MySQL-advisory, so it holds for one database and not across a multi-primary cluster; per-form credential overrides are not encrypted (GiveWP owns that save path and fires no filter this plugin can hook); and the redirect signature is bound to `wp_salt( 'nonce' )`, so rotating salts invalidates cancel links already in flight.

### 1.4.5

The second audit run found four things the first pass did not, all on paths the 1.4.4 work had already touched:

- the failure branch wrote `failed` with no signature requirement, no state check and no lock, so a refunded record could be replaced and a payment completing in that window was recorded failed after the money was taken — it now takes the lock, re-reads inside it and only replaces a `pending`/`processing` donation (I7);
- a verified callback body was not bound to the donation in the request, so a recorded body settled another donation of the same total (I8);
- the unauthenticated redirect and callback paths wrote a log row per request, which let an anonymous client grow the table (S6 I7);
- uninstall cleaned only the site that handled the request, so every other site of a network kept its keys (S5 I4).

Assumptions at 1.4.5: the refund and payment locks are MySQL advisory, so they hold inside one database and not across a multi-primary cluster; per-form credential overrides are stored in plain text because GiveWP owns that save path; the redirect signature is bound to `wp_salt( 'nonce' )`, so rotating salts invalidates cancel links in flight; and very large networks do the per-site uninstall in one request.

### 1.4.6

Three guards in the same handler, found by reviewing 1.4.5 after it shipped:

- a replayed paid callback published a donation whose record was `refunded`, because the paid branch only asked whether the donation was complete — the write now goes through `should_publish()`, which refuses a refunded or cancelled record (I9);
- the failure write was decided from the copy of the payment read before the lock was taken, so a payment completing in that window was recorded failed — the purchase is now read again inside the lock and the donation is published instead (I7). That also bounds what the unsigned failure path can do: the write follows the gateway's answer, not the caller's request;
- the throttle keys carried the donation id from the query, so varying it minted a transient and a log row per request — the keys are fixed per call site (S6 I7).

Assumptions at 1.4.6: unchanged from 1.4.5 — advisory locks inside one database, plain-text per-form overrides, salt-bound redirect signatures, one-request per-site uninstall on very large networks.

### 1.4.7

Three items from the review of 1.4.6:

- an unsigned redirect could still write `failed` for a pending donation while CHIP reported the purchase as not paid, firing the failed hooks and emails and skewing the statistics — the failure write now needs a signed redirect or a verified callback (I7);
- `cancelled` was treated as terminal, so a donor who used the cancel link and then completed the payment left the donation cancelled with the money taken — `should_publish()` allows `cancelled` again (I9);
- the callback passphrase was `md5( site_url() . time() )` and compared with `!==` — it is now generated with `random_bytes()` and compared with `hash_equals()`, with stored passphrases left alone so callbacks already handed to CHIP keep working.

### Unreleased

- every listener log entry reachable from a public redirect request now uses `log_throttled()` with a fixed per-call-site key, closing the remaining unauthenticated log-table growth on the verification, lookup, completion and cancel paths (S6 I7);
- the listener's public-key fetch fallback is limited by a five-minute transient, so an unauthenticated request cannot force outbound CHIP API lookups on every hit (S1 I2);
- workflow actions are pinned to full commit SHAs and workflows declare explicit least-privilege permissions (S7 I5).
