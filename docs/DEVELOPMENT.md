# Development and verification

Read [PROJECT-SPEC.md](PROJECT-SPEC.md) for accepted behavior and [OPERATIONS.md](OPERATIONS.md) for site procedures. The runtime source and tests define exact implementation details. Do not copy release or live-site status into this guide.

## Repository layout

| Location | Ownership |
| --- | --- |
| `ach-wp-accounts.php`, `includes/Lifecycle.php`, `includes/Schema.php` | Bootstrap, compatibility, explicit lifecycle/schema transitions |
| `includes/AccountFlow.php`, `Accounts.php`, `Capabilities.php`, `NativeAccess.php`, `Identity.php` | Application operations, native account policy and canonical binding |
| `includes/Verification.php`, `SessionProof.php`, `Recovery.php`, `RegistrationRecovery.php`, `Security.php` | OTP/continuation, recovery, accounting and abuse protection |
| `includes/Messaging.php`, `Providers.php` | Delivery contract and provider adapters |
| `includes/BrowserApi.php`, `AuthPage.php`, `Frontend.php`, `FormField.php`, `Appearance.php`, `assets/` | Shared account presentation and browser transport |
| `includes/CheckoutGate.php`, `CheckoutUi.php`, `CustomerDirectory.php` | Native WooCommerce payment qualification and customer/user projection |
| `includes/Settings.php`, `Operations.php`, `Diagnostics.php`, `Admin*.php`, `Abilities.php`, `CLI.php` | Shared operator services and adapters |
| `includes/DigitsSource.php`, `Migration.php`, `Privacy.php`, `Updater.php` | Explicit migration, privacy and native package updates |
| `tests/`, `scripts/`, `.github/workflows/ci.yml` | Isolated verification, development utilities, build and required CI |

## Local test fixture

From a Linux checkout with PHP CLI (8.1+; mysqli, mbstring, curl, xml, intl, zip), MariaDB server/client, Python 3, curl, tar and unzip:

    scripts/test-integration.sh

Run as an ordinary development user. The runner creates a private WordPress tree and socket-only MariaDB instance, intercepts provider/mail/payment effects and removes its resources on exit. No existing database, production credential or real SMS is needed.

| Option | Use |
| --- | --- |
| `PHP_BIN`, `WP_VERSION`, `WC_VERSION` | Explicit runtime/version matrix; default WP/WC versions are pinned in the runner |
| `WP_ARCHIVE`, `WC_ARCHIVE` | Reuse exact local archives; installed versions are checked |
| `ACH_TEST_ARCHIVE_DIR` | Optional private download directory, shared by steps in one CI job; never reuse an installed database or site |
| `ACH_TEST_CASES` | Space-separated case names (without `.php`); canonical order, deduplication and native fixture activation are automatic |
| `WP_CLI_PHAR` | Reviewed local WP-CLI PHAR for actual native command tests |
| `OBJECT_CACHE_ARCHIVE` | Optional reviewed Redis Object Cache ZIP for real persistence/eviction |
| `BRIDGE_ARCHIVE`, `ADAPTER_ARCHIVE` | Optional reviewed WP AI Bridge/MCP Adapter ZIPs |

### Change-scoped CI

`python3 scripts/ci-plan.py` selects verification from the effective PR merge tree against its first parent, including additions, removals and renames. `scripts/ci-plan.py --schedule` (via Python) is also the local runner's canonical case inventory and order.

| Change | Automatic verification |
| --- | --- |
| README, Markdown documentation, discovery metadata, source-only PO catalog | Lightweight scope selection only |
| Proven comment or ordinary display-copy/translation change | Content comparison only; no functional tests, fixture setup or staging ZIP |
| Runtime CSS, JS, images or other browser-facing changes | Relevant syntax checks, affected browser suites on current PHP and staging ZIP; native cases only when affected |
| Individual PHP test or bounded runtime module | Relevant native cases on PHP 8.1 and 8.5; browser cases when affected; staging ZIP only for runtime/package changes |
| Version header only | Native updater/package regression |
| Shared runtime or unknown behavior | Conservative native regression, compatibility and browser coverage; bounded adapters retain targeted checks |
| Workflow/selector contract | Native regression, compatibility, browser suites and hosted staging-package path |
| Shared fixture changes | Native regression and compatibility, plus affected browser fixture qualification |

The scope decision uses native PHP tokens, Python AST, conservative JS/CSS comment recognition and parsed MO messages. Only known display arguments and unchanged translation placeholders qualify; exact, partial and literal-regex test wording dependencies, localization script changes, invalid or ambiguous format tokens, markup, directives, file type changes and mixed functional edits retain the appropriate checks. The text-overlap check is intentionally conservative, not a general assertion parser. Plain-copy skips are not a release artifact: build the exact reviewed source explicitly when needed.

Required check names stay unchanged, and a failed or missing selector fails closed. No duplicate main-push run. The large direct-source scale test runs once on current PHP; ordinary migration behavior and compatibility remain checked on minimum PHP. Manual dispatch requests the full native suite; run browser or external qualification separately when needed. Use the effective merge-tree evidence, not just the last commit. A new documentation commit on a functional PR does not erase its earlier functional changes. The selector lists affected optional native CLI/Bridge/baseline qualification; these use explicit reviewed artifacts, not arbitrary live integrations.

For focused local feedback:

    ACH_TEST_CASES=directory scripts/test-integration.sh
    ACH_TEST_CASES=providers scripts/test-integration.sh
    python3 tests/ci-plan.py

The provider-only case does not download or activate WooCommerce. Use the targeted browser suites below for local feedback; CI runs affected suites without requiring unrelated native tests. External integration acceptance remains explicit. Pure documentation changes never require those fixtures.

WordPress-only compatibility (bootstrap/shared changes or explicit full validation):

    COMPATIBILITY_ONLY=1 WP_VERSION=6.3 scripts/test-integration.sh
    COMPATIBILITY_ONLY=1 WP_VERSION=6.2.2 scripts/test-integration.sh

The first covers native activation, disabled defaults, OTP/account/recovery; the second covers installer rejection and inert unsupported runtime. No modern WooCommerce compatibility claim for core 6.3 follows from these checks.

### Persistent cache

    OBJECT_CACHE_ARCHIVE=/private/redis-cache.2.6.5.zip scripts/test-integration.sh

Requires local redis-server/redis-cli and PHP redis. The runner owns a private Unix socket, isolated drop-in, no TCP or persistent disk storage; it verifies a connected external cache and a warmed value across processes before running the suite. Reviewed WordPress.org Redis Object Cache 2.6.5 ZIP SHA-256: `b214fd4f9746b96c14d7c071685d49c85d5fc2a2ba6c7dd5a4a180fc9f260ddc`. Tests actually flush the isolated cache, verify eviction in another process, and check saved settings/schema, exact challenged replay, competing reservations, exhausted allowances and schema transition accounting. No runtime Redis dependency or target cache certification.

### Browser integration

Install Caddy, OpenSSL, Node.js and Playwright with a full Chromium-based browser (not only headless shell; the contact-autofill test uses Chromium CDP). CI reuses installed Chrome when available and otherwise installs Chromium. Locally select an installed supported channel with `ACH_BROWSER_CHANNEL` or use the default Playwright browser. Run:

    ACH_BROWSER_ONLY=1 scripts/test-integration.sh

`ACH_BROWSER_SUITE`: `all` (default), or a space-separated selection of `checkout`, `directory`, `admin`, `ux`, `fields`, `security`, `manual`. The directory and admin cases seed their own inputs without replaying checkout. `NODE_BIN`, `NODE_PATH` and `PLAYWRIGHT_BROWSERS_PATH` select an installed runtime. Use `ACH_TEST_THEME` and `THEME_ARCHIVE` for a representative official theme such as Astra; supply matching official `WP_FA_ARCHIVE` for Persian RTL/digit tests. `ACH_UI_EVIDENCE_DIR` optionally retains synthetic screenshots.

The runner creates a fresh loopback HTTPS site, native WP/WC, virtual product, native bank-transfer and synthetic payment gateway, intercepts fixture-only SMS/mail, and cleans resources. Tests cover real login/session and email confirmation, guest linking, checkout/express/order-pay, native saved instrument/consent reconciliation, error/uncertainty/retry, admin revision/credentials, appearance/focus, field states/autofill, local and synthetic external challenges, and native manual issuance/redemption in separate actor sessions. Preserve native credentials/password-manager semantics; other browser engines, real password managers, custom payment providers, target cache and real delivery need independent target qualification.

### Exact stable upgrade

The normal suite exercises the native Plugin_Upgrader with synthetic stable metadata, tamper rejection and a newer same-schema deterministic package. It does not certify every schema transition.

For release acceptance, select the actual previous published stable tag and its official ZIP and release manifest. Fetch the exact tag and assets from the trusted repository; record their commit and digests. Run against a checkout with the newer stable candidate header:

    ACH_BASELINE_UPGRADE=1 ACH_BASELINE_TAG="$baseline_tag" \
      ACH_BASELINE_ARCHIVE=/private/ach-wp-accounts.zip \
      ACH_BASELINE_MANIFEST=/private/ach-wp-accounts-release.json \
      scripts/test-integration.sh

The fixture verifies baseline version, manifest digest/size and tagged runtime contents using the baseline tag’s own release builder; it installs that published ZIP and upgrades through the native WordPress updater to the exact deterministic candidate ZIP. Fresh-process checks cover native user/password, order, identity, prior settings and new defaults, active lifecycle/schema/epoch, and an existing unconsumed OTP proof. This is a release/transition qualification, not routine CI. Record exact package digests, environment, commands and outcome in the owning PR/Issue; extend evidence for changed accounting or migration behavior as applicable. Never edit release runtime to make a fixture pass.

## Runtime boundaries

### Authentication and browser transport

`BrowserApi` exposes the enabled account flow via same-origin HTTPS WordPress AJAX POST (action `ach_wp_accounts`; operations `status`, `start`, `issue`, `complete`, `checkout_context`, `recovery_email`, `recovery_password`). Require configured origin, `X-ACh-Accounts` header and signed browser ticket with Secure/HttpOnly/SameSite=Strict host-only cookie. Tickets bind purpose, session/account and identity/credential snapshots; proof remains server-side and responses non-cacheable. Native login/logout discard the browser-flow cookie.

`Identity` owns the unique user/mobile binding and revision. The normalizer accepts Iranian mobile families 90, 91, 92, 93 and 99 (except public-trunk 9950), not fixed/service numbers; no allocation or activity assertion. Maintain according to the [ITU-published numbering plan](https://www.itu.int/dms_pub/itu-t/oth/02/02/T02020000660032PDFE.pdf). Fixed-line Kavenegar verification may become a voice call, so classification matters.

`AccountFlow` and `Accounts` use native user/session APIs, durable unique registration reservation and effective ordinary-role checks around native hooks. `SessionProof` binds consumed OTP to exact identity revision and native session; sensitive replacement requires separate recent qualifying proof or native credential reauthentication. The first-link session path rechecks eligibility and absence of binding. `NativeAccess` resolves a mobile password alias only for the nonce-bound ordinary public form and checks native username ambiguity; it never grants possession or applies to machine/privileged auth. Preserve core/WC credential and registration hooks. Effective role checks use native `WP_User::has_cap`; object-only extension permissions require target context, not arbitrary probing.

Recovery email uses a token digest, pending/previous email, current native account, identity revision, epoch and expiry; consume before the guarded native email update. Confirmation requires the same authenticated account, no bypassable core pending email. The login page protects confirmation redirects with no-store/no-referrer. Imported phone-only recovery policy is distinct from native creation reconciliation; preserve it across exact import replay and identity changes. Test native profile controller/cookie and fixture email link. No automatic account reassignment.

### Checkout and shared presentation

`CheckoutGate` guards native Classic validation/order-processed hooks, Store API checkout POST and late payment boundaries, and order-pay after native nonce/order ownership checks. `CheckoutUi` retains native markup and mounts plugin-owned code interaction via the Classic billing-phone filter or public Blocks registry sibling nearest billing-address, with contextual fallback. Never move native React inputs or persist OTP in checkout metadata.

JS adapters intercept Classic submit/checkout_place_order and Blocks validation observer; after proof observe the new native cookie, refresh checkout/order-pay/coupon/Store API/REST nonces and reconcile native customer/cart/totals. Compare the native snapshot (including selected gateway, token/consent and cart) across verification; use native payment-store selectors/actions for Blocks. Opaque/changed state requires explicit reconfirmation, not another OTP. Abort only still-started pre-payment express state through the native payment-store action; don't control provider wallet/modal or replay provider data. No automatic retry of uncertain payment.

`AuthPage` runs after native WC endpoint handlers; the owned ordinary login shell preserves return destinations and native special paths. `ach_wp_accounts_async_native_forms` filter (context/method arguments) lets incompatible native integrations opt out of async enhancement without replacing authorization. Shared `FormField` uses associated label in a native legend and blank placeholder for native empty-state detection, actual outline notch, no JS value mirror; fallback remains readable. Keep owned scope, not host-wide geometry or focus reset. Browser tests assert inner outline/focus and keyboard/reveal contrast, intrinsic wrapping, native contact autofill, dynamic/reset/prefilled/disabled states and LTR/RTL. Appearance uses validated same-origin image/font attachments and optional colors/radius; test actual persisted overrides and reset-to-inherit.

### Native directory

`CustomerDirectory` projects authoritative identity into native Users and WooCommerce Customers lists, batches page reads and preserves native filters/pagination/totals. WP scopes a unique user-ID join; Woo Analytics extends native report search and table search hooks without conflating historical guest contact. Normalized full/partial mobile search bypasses stale native query cache; projection uses current identity, no mirrored metadata.

## Messaging and operator services

Official provider references: [Kavenegar REST](https://kavenegar.com/rest.html), [Melipayamak pattern](https://www.melipayamak.com/api/sendbybasenumber2/) and [ordinary SMS](https://www.melipayamak.com/api/sendsimplesms2/). Kavenegar uses API key and named template/token set or ordinary SMS; Melipayamak uses its username/API-key fields and approved body ID with ordered values or ordinary text. Reuse shared request construction in validation and real dispatch; native HTTPS with certificate validation, no redirect, bounded response/timeout. Keep safe status/reference; do not expose credentials, OTP, provider payload or credential-bearing URL. No automatic fallback, retry or network during activation/discovery. Connection checks do not send SMS.

`Settings` owns the non-autoloaded `ach_wp_accounts_settings` snapshot. Canonical defaults/validated ranges are in `Settings::defaults()`, `Security::defaults()`, `VerificationPolicy` and validators (do not duplicate a second numeric policy table). The saved expected-revision CAS guards SQL update of that option, invalidates native cache and rejects `settings_conflict`; an in-flight request may retain its loaded configuration. Save is pure configuration validation; checkout requirement needs authentication and valid provider. Credentials are write-only through native HTTPS administration, excluded from REST and machine projections; no encryption-at-rest claim. Protect database, backups, SQL/debug and HTTP hook access.

### Rolling budgets, abuse and manual verification

- `Verification` uses indexed per-second rolling send reservations and a transactional site lock before provider dispatch (recipient/network 1h; site 1h/24h/optional 30d). Failed and uncertain dispatches conservatively count. Verification attempts have a separate fixed UTC-hour mobile budget shared across challenges; per-challenge attempts and expiry remain authoritative. Salt rotation invalidates outstanding proofs and salt-derived scopes, but not anonymous site spend. Coordinate rotation with recovery. The OTP lifetime and independent attempt limit are informed by [NIST SP 800-63B-4](https://pages.nist.gov/800-63-4/sp800-63b.html), not a claim of NIST conformity. See schema transitions below.
- Adaptive risk combines optional honeypot, browser activity, hourly site pressure with network concentration or a five-minute burst, or configured spend-window pressure and mature low-verification outcomes. Compare dispatch-level and distinct-recipient ratios for the 10–60-minute customer cohort; each denominator independently meets configured minimum sample. Long-window pressure alone (including IP concentration) does not escalate healthy shared-NAT traffic. Exclude disabled monthly window. Emergency challenges customer issuance, not operator test sends; all retain hard quotas and exact replay.
- Local proof-of-work uses server-derived SHA-256 seed bound to signed ticket and current policy; browser works only when required, server verifies one hash and optional numeric question. Work difficulty is configurable; test slower devices before increasing. Turnstile loads lazily; Siteverify validates success/hostname/action/ticket cdata, no silent fallback. Neither abuse challenge grants account proof.
- Use `REMOTE_ADDR` unless an explicitly trusted verified proxy supplies X-Forwarded-For. Walk from right to nearest untrusted address; malformed/all-trusted chain falls back to peer. Reject universal trust. See [operator proxy guidance](OPERATIONS.md#security-and-spend).
- Credit reading is configuration-bound and timestamped; reject stale/failed values as current. Optional cron polling and warning scheduling use existing provider connection, site admin email and durable daily per-condition dedup; no OTP latency or new delivery service.
- Manual rotation is native HTTPS POST with separate revocable capability, request nonce, exact normalized number and attestation. Opaque manual revision and row CAS prevent stale/concurrent rotations; do not reset expiry or attempts. Preserve late provider result without clearing a manual hash on subsequent definite failure. Code appears only in immediate no-store native response, never fragments/Abilities/history. Successful manual OTP uses ordinary proof/identity authority. Strict audit INSERT and challenge UPDATE both require the same random SQL session marker established before START; WordPress reconnect/replay cannot commit either independently. Check marker before/after COMMIT; uncertain confirmation returns neither credential nor proof. `tests/manual-reconnect.php` kills the real fixture connection at START, mutation, audit, COMMIT and after COMMIT for both issuance and redemption, checks durable atomic state and recovery. Transaction-routing drop-ins/proxies must preserve session affinity.

### Native Abilities and diagnostics

WordPress Abilities are registered only when the API exists. Operation IDs use prefix `ach-wp-accounts/`. General operations require manage_options; identity migration/reconciliation additionally require edit_users and applicable edit_user checks. The native schemas in `Abilities.php` own input/output details.

| Operation | Contract |
| --- | --- |
| `status`, `settings-read` | Schema/configuration/credential presence, provider capabilities, flags, usage and readiness; not live health or connectivity |
| `settings-update` | Non-secret patch with exact revision; no credential write/delete |
| `provider-connection` | Saved connection test; records diagnostic evidence, not read-only |
| `provider-test-send` | Explicit confirmation, saved configuration/purpose, recipient and unique request ID; uses shared budget and exact replay context; test challenge cannot grant proof |
| `diagnostics-query` | Bounded keyset pagination (1–100), scoped filters, masked tail, timestamp/result/reference/attempt/retry context; manual related request/actor metadata |
| `registration-pending`, `registration-reconcile`, `registration-release` | Exact reservation classification; explicit matching-account reconciliation or confirmed release of an unstarted reservation without account evidence |
| `migration-preview`, `migration-execute` | Reviewed site-bound mapping/digest; explicit confirmation, bounded pages and replay-safe apply |

Native admin uses one settings snapshot, action-bound nonces, exact originating revision, native forms and scoped fragments; successful configuration saves use local POST/redirect/GET. Credentials are blank/write-only and disabled on HTTP; blank keeps previous, explicit removal is separate. Test operations use saved configuration/revision, no hidden autosave/send. Do not add general secret-return or manual issuance abilities.

Diagnostics projects authoritative challenge rows plus bounded non-secret snapshots after dispatch. Live row wins; interrupted dispatch remains visible while challenge exists. History retention defaults 24h (1–168h), separate from 24h challenge retention for replay/proof. Longer history cannot recreate cleaned verification counters. Rate-limit evidence deduplicates per operation/reason/minute, not total rejected requests. Correlation filter also includes exact related manual audit events; no readable OTP, full phone or credential material. No external telemetry.

### Optional real Bridge / MCP Adapter integration

    BRIDGE_ARCHIVE=/private/wp-ai-bridge.zip ADAPTER_ARCHIVE=/private/mcp-adapter.zip scripts/test-integration.sh

Reviewed reproducible pair: WP AI Bridge 0.7.4 (official ZIP SHA-256 `f83cbf3d3f45f334db10eb39cebed9351d748e04ebd161d46f9f6f5d91377f2c`) and MCP Adapter 0.7.2 (official ZIP SHA-256 `0c1fe70c25006a75cb91c1f23cb3abc8cbdced1dfa8b2c665c1919b98e2ac4e4`). This is a fixture pair, not a required production version. Native catalog, OAuth MCP dispatch, delegation denial/allow, settings CAS, diagnostics and subscriber permission are exercised. `required_inputs` and `configured_inputs` expose symbolic names/presence only; never credentials. Do not weaken Bridge secret protection. No production transport/permissions implied.

## Lifecycle and storage

Plugin tables: identities, challenges, limits, session proofs, events and recovery emails. Actual names/schema in `Schema.php`. Explicit transitions under site-scoped database advisory lock validate actual transactional tables, columns/indexes, settings, epoch and cleanup before marking ready; resume on admin (not AJAX), cron or WP-CLI. Customer traffic does not execute DDL. Reject unsupported newer schema; do not reconstruct missing identity tables during reactivation.

| Schema | Meaning |
| --- | --- |
| 1 | Original released identity, challenge, proof and limits storage |
| 2 | Add rolling reservation ledger; retain previous fixed-window counters for first 24h of v1 transition. Pre-upgrade rolling history is unavailable. |
| 3 | Add manual actor/revision and event actor/related-request columns/index. Preserve old live hashes, usage, native identity and lifecycle epoch. Grant independent manual capability once on installation/transition, not on routine activation. |

Explicit activation/deactivation changes proof authority epoch; ordinary native updater preserves it. Future schema increments need explicit transitions, exact upgrade and recovery validation, not just incrementing VERSION. Durable site spend is independent of diagnostic cleanup/erasure and salt rotation.

Native registration records durable started reservation before native creation. Inspect exact reserved login, registration marker, matching native account/authority before confirmed reconciliation. Only release unstarted reservation with no matching account; do not retry ambiguous creation. Privacy joins exact binding revision and related request, never masked tails; unattributable archives/aggregate rates expire normally. Retain identity when erasing it could prevent native recovery. See [operator privacy/purge procedures](OPERATIONS.md#privacy-deactivation-and-purge).

## Localization

Use English source and the `ach-wp-accounts` text domain; maintain Persian catalog and compiled MO, plural forms and mixed-direction rendering. After catalog edits:

    msgfmt --check -o languages/ach-wp-accounts-fa_IR.mo languages/ach-wp-accounts-fa_IR.po

Native fixture loads Persian catalog; browser fixture validates locale, digits, direction and geometry. Only compiled runtime translations ship.

## Release packaging and native updates

For pre-release acceptance, use the exact PR CI staging ZIP (PHP 8.5 job uploads the raw file for functional runtime/package changes; verify workflow/tree and digest) or build from the reviewed checkout:

    python3 scripts/build-release.py --candidate --output /private/staging-package

Candidate mode accepts unreleased/stable headers, explicit directory, no release manifest. Install via native WordPress installer in authorized staging; do not edit plugin files or publish a stable release only for testing. Keep authenticated download/signed URLs private.

For stable version `X.Y.Z`, update version header only as needed and verify exact candidate/required checks and applicable approvals. Build from clean reviewed source:

    python3 scripts/build-release.py --tested-wp <verified-version>

Omit tested-wp if not established. Default output `dist/ach-wp-accounts.zip` and `dist/ach-wp-accounts-release.json`. ZIP has one `ach-wp-accounts/` root with entry file, PHP includes, runtime assets, compiled translations and license; excludes docs, PO, scripts/tests, repository config and temporary files. Extend package contract/test when actual runtime layout changes. Build twice and compare bytes; validate header version, minimum PHP/WP and manifest SHA-256/size. Exercise actual stable transition (above).

Create draft GitHub Release tagged `vX.Y.Z` with both exact assets, verify downloaded bytes, then publish only when authorized. Never replace published tag/asset; ship a new version for corrections. Native updater uses active plugin Update URI, stable/latest release/tag/manifest consistency, minimum compatibility, asset digest when available and downloaded SHA-256 before extraction; no GitHub token. Refresh exact tag before download; reject changed digest. Integrity is against trusted public release, not independent publisher signature. WordPress owns scheduling, permissions, filesystem installation and preferences. Deactivated copy can be manually updated with official ZIP. Verify public stable discovery/download/native upgrade on isolated or authorized staging; record delivery evidence in PR/Release and owning Issue, not in this guide.

## Operator procedures

The migration and cutover procedures live in the [operator guide](OPERATIONS.md#reviewed-digits-mapping-migration).

<a name="direct-site-local-migration-recommended"></a>
[Direct site-local Digits migration](OPERATIONS.md#direct-site-local-migration-recommended).

<a name="site-specific-acceptance-and-cutover"></a>
[Site-specific acceptance and cutover](OPERATIONS.md#site-specific-acceptance-and-cutover).

<a name="reviewed-digits-mapping-migration"></a>
[Reviewed Digits mapping migration](OPERATIONS.md#reviewed-digits-mapping-migration).
