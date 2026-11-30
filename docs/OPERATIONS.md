# Operator guide

For site administrators. See [project specification](PROJECT-SPEC.md) for product policy and [development guide](DEVELOPMENT.md) for implementation and verification.

## Install, configure and qualify

Install the official stable runtime ZIP or update through WordPress Plugins. The active updater requires access to the public GitHub API and release assets, not a GitHub token. Use HTTPS and a supported single-site environment; keep a native administrator access path. Take and verify a recovery backup before a consequential upgrade, migration or cutover. Inspect the readiness summary at the top of the admin page after update. Do not downgrade across an incompatible schema.

New installations leave mobile authentication, mobile signup, mandatory checkout verification and manual verification off. Configure the saved SMS provider and qualify delivery before enabling the affected customer policies. On an existing site, preserve intentional settings; do not assume upgrade resets flags. For a legacy migration, follow the cutover procedure below.

| Admin tab | Purpose |
| --- | --- |
| Sign-in and recovery | Mobile and native methods, independent signup/linking/reset/recovery policies |
| Form fields | Optional/required native name fields for new phone-only accounts |
| Account and checkout | Native account policy, mandatory checkout proof, repeat verification |
| Appearance | Inherited site styling and optional local logo/font/color/radius overrides; previews |
| SMS | Saved provider credentials, pattern/text defaults and purpose overrides, active provider, connection and explicit test send |
| Security | OTP lifetime, cooldown, spend/attempt limits, adaptive protection, manual verification, trusted proxies and alerts |
| Diagnostics | Reserved dispatch counts, provider-credit reading, filtered history, retention and troubleshooting |

Save each intended configuration before testing. Empty credential inputs keep stored values; credentials are write-only. Use an HTTPS admin session to enter or rotate credentials. Resolve stale-settings errors by reloading and reconciling changes rather than overwriting another operator's edits.

For account methods, review effective native registration eligibility as well as saved flags. Mobile-only accounts do not receive fabricated email addresses. Confirm that customers can use a permitted recovery path. The default mandatory checkout policy accepts an already verified identity with a valid native login; enable repeat verification only if current-session proof is needed. A missing/unverified identity requires initial verification. The plugin does not own billing contact, native payment data or historical order ownership.

## SMS and diagnostics

Configure Kavenegar or Melipayamak using the saved provider's supported credential and pattern/text fields. Check the actual provider's approved templates, token order/names, ordinary sender settings and account options (including automatic resend/voice fallback). Test connection first (no SMS), then explicitly authorize a test send to a controlled number. A test send consumes the normal budget and is never an authentication code. Verify actual delivery independently; provider acceptance is not handset delivery. Do not enable provider HTTP tracing that exposes secrets or OTPs.

| Observation | Meaning / action |
| --- | --- |
| Accepted | Provider accepted dispatch, not proof the customer received it. Check provider receipt/status and number. |
| Failed | Definite rejection/failure; inspect safe error code, configuration and provider. |
| Pending / uncertain | Outcome not confirmed. Inspect the existing request and provider evidence; never retry automatically. |
| Awaiting code / expired / attempts exhausted | Verify customer request state; expiry or exhausted attempts requires a fresh eligible request. |
| Rate limited | Check Security policy and Diagnostics allowance/limit scope before changing thresholds. |
| Credit stale / unavailable | Not a current account balance; check connection and polling. |

Filter Diagnostics by category, provider, result, purpose, date or correlation ID. Expand a row for reference, masked recipient, time and verification status. Manual records are linked to the exact original request. History is bounded and does not contain readable OTPs or full phone numbers. Use correlation ID, safe error code, timestamp and relevant setting when requesting support; never share credentials or OTPs in reports.

## Security and spend

Default local adaptive protection adds friction only when risk signals warrant it. Standard retains hard budgets without adaptive challenges; Emergency challenges every customer issuance. Local work, optional question and hidden-field signal are not human attestation. Turnstile is optional: configure both keys, hostname and necessary CSP access, then test actual user/vendor reachability. A required Turnstile challenge does not silently fall back during an outage.

Set limits according to actual traffic and provider spend. Site dispatch counts are conservative potentially billable attempts (including failed/uncertain dispatch), not delivered SMS, segments, monetary balance or a shared provider-account cap. Longer-period allowance is optional. Historical usage before the rolling-ledger schema cannot be reconstructed; see [schema transitions](DEVELOPMENT.md#lifecycle-and-storage). Lowering diagnostic retention does not reset allowance. Use provider-side account controls when multiple installations share one SMS account.

Prefer real client-IP attribution at the web server. Leave trusted proxies empty unless the deployment has known trusted peers and a validated forwarding chain. Add only exact verified proxy IP/CIDR ranges; ensure direct requests cannot impersonate the proxy. Recheck proxy, CDN/cache and same-origin HTTPS after infrastructure changes.

Credit monitoring uses provider connection endpoints, not SMS, and reports provider-native units with reading time/staleness. Email alerts are optional and deduplicated; configure the site administrator email and reliable WP-Cron/system cron if timely warnings matter. Confirm actual provider credit units and shared-account billing boundaries. No built-in Telegram alert integration.

### Manual verification

Enable **Security → Manual verification** only if a trusted administrator can independently establish control of the exact phone. The native operator needs both `manage_options` and `ach_wp_accounts_issue_manual_code` (initially granted to the administrator role; independently revocable).

1. Ask the customer to keep their active OTP form open. In Diagnostics, expand the corresponding eligible SMS request.
2. Independently establish that the customer controls the complete number, enter that number and attest to ownership.
3. Issue a replacement. It is shown only in that immediate HTTPS response. Share it privately only with the verified controller; never copy it to logs or tickets.
4. The customer enters it in the existing form. The ordinary verification/account rules apply. Issuance and successful redemption appear as separate audit events with administrator and related request identity; the original provider status is unchanged.

This is administrator attestation, not proof of actual SMS delivery. Issuance sends no new SMS and does not extend expiry or restore attempts. Test, expired, exhausted and already-verified requests are ineligible. Reload to deliberately reissue if necessary; a stale form cannot rotate a new code. If a database/response interruption leaves the result uncertain, review history; explicitly reissue from a fresh eligible form or ask the customer to start a new challenge. No previous code can be recovered. Disabling the policy prevents further issuance and redemption while disabled.

## Reviewed Digits mapping migration

### Direct site-local migration (recommended)

The installed plugin includes an on-demand Digits source reader for the observed metadata layout: one canonical primary number and one matching country-code/local pair for each account (including matching nonstandard split boundaries). Digits does not have to be active. The reader scans the exact legacy keys only, does not read OTP/session/log payloads, does not write any source data, and does not expose raw customer phone lists. The existing migration engine classifies every page against the full normalized source. No automatic import occurs on installation or activation.

Use the same native Abilities with an authorized account operator via Gateway/MCP:

    migration-preview: {"source":"digits","offset":0,"limit":100}
    migration-execute: {"source":"digits","offset":0,"limit":100,"digest":"<reviewed-digest>","confirm":true}

Read every preview page with the same digest and collect the counts by state. Source reports contain aggregate counts; result items include only the native user ID and masked tail. If source_report.draft_available is false, there is no executable digest (empty source or incomplete/ambiguous metadata). Inspect the counts and resolve the source or prepare a complete reviewed private manifest instead. Never select just the first ambiguous match. A coherent change to the normalized mapping invalidates the previous digest; stop and preview again. Apply the exact approved digest and follow next_offset until null. Verify read-back before enabling new mobile registration or checkout policy.

With local WP-CLI and an authorized administrator, no separate source repository, JSON file or active Digits plugin is needed for the normal path:

    wp --user=<administrator> ach-accounts migration-preview --source=digits --all
    wp --user=<administrator> ach-accounts migration-execute --source=digits --all --digest=<reviewed-digest> --confirm=import-reviewed-identities

--all aggregates classifications across bounded pages in one local command, prints no per-user mapping, and rechecks the digest. Omit --all for individual masked detail pages, and use --offset and --limit (up to 100) when resuming. An uncertain write leaves the page offset for reconciliation; after any interrupted execution, re-preview and reconcile the actual state, preserving imported bindings and native users. Import never revokes existing sessions automatically. Session cutover and provider/checkout enablement are separate site operations (below).

### Reviewed private manifest (exception and manual control)

Do not infer verification from Digits phone metadata, billing phone, a matching email or a unique-looking phone. Inspect the actual legacy version/data and mapping provenance first. Historical verification is not a prerequisite under the owner-approved revised policy; importing establishes an account mapping only. Prepare a complete reviewed mapping for the migration scope, including all conflicting/excluded candidate rows needed for duplicate detection. Keep the manifest and its underlying evidence private; do not put real phones in the public repository, general logs or unnecessary remote requests. The operator explicitly approves the exact user-ID mapping; possession is established by fresh OTP, not by the manifest. An example with fictional values (not migration evidence):

    {
      "evidence": "synthetic example only; replace with actual reviewed provenance",
      "rows": [
        {"user_id": 123, "mobile": "09120000001", "selected": true},
        {"user_id": 456, "mobile": "09120000002", "selected": false}
      ]
    }

selected controls which rows are proposed for import, not verification or approval. The import stores verified_at=0 and the legacy source/digest; it creates no qualifying session. The first successful fresh OTP for the exact binding records the actual local verification timestamp without changing its identity revision or provenance. Do not submit historical verification flags or timestamps. The full mapping is normalized and checked for duplicate user IDs and phones on every page, including conflicts across pages and with excluded rows. Preview is read-only; it reports row index, native user ID, masked mobile tail, classification, digest, total and next_offset. Digest binds the exact normalized mapping and provenance to the site/database identity. Only confirmed ready rows can be imported; the write checks actual current native eligibility and unique bindings and never overwrites or creates users. Replay on the same mapping reports an existing exact binding. Keep the full manifest unchanged; restart preview after modifying evidence or rows, and reconcile write_unconfirmed or conflicting rows rather than retrying an altered plan.

For a local private manifest file:

    wp --user=<administrator> ach-accounts migration-preview /private/reviewed-mapping.json --offset=0 --limit=50
    wp --user=<administrator> ach-accounts migration-execute /private/reviewed-mapping.json --offset=0 --limit=50 --digest=<reviewed-digest> --confirm=import-reviewed-identities

The native Abilities expose the same service, without local path access. Do not combine source=digits with evidence/rows. The direct source and manual manifest digests are intentionally distinct. The isolated tests use a synthetic reviewed manifest; they do not approve a target migration.

### Local read-only Digits inventory

For an isolated, access-controlled restored copy of the source site, install the candidate with authentication/signup/checkout policy disabled, select an authorized native administrator, and use the repository's optional development-only audit/export wrapper, which reuses the same installed source reader:

    wp --user=<administrator> eval-file /private/repo/scripts/audit-digits.php

The report contains counts only: all three source fields and skip markers, duplicate/invalid/incomplete fields, shared numbers among resolved candidates, native account existence and effective eligibility, email presence, and matching nonstandard split boundaries. It does not read historical OTP/session/log payloads or infer verification. The source is expected to be quiescent; the multiple reads are not a transactionally consistent snapshot. WordPress bootstrap may execute installed extensions, so do not run this directly on a live site without the applicable separate authorization.

When every source identity has exactly one primary mobile and one matching country-code/local pair, optionally create a private, new candidate manifest:

    wp --user=<administrator> eval-file /private/repo/scripts/audit-digits.php /private/digits-candidates.json

Choose an access-controlled directory outside the WordPress tree and repository. The script creates a new owner-only file, refuses overwrite and does not print the mapping. Every matching candidate has selected=true for convenient bulk preview, including shared numbers and ineligible accounts; classification blocks those rows. Set selected=false for an intentionally excluded candidate, but retain it for conflict detection. Selection is not approval; apply still needs the reviewed full-manifest digest and explicit confirmation. Incomplete or ambiguous source groups withhold automatic draft creation rather than silently omit candidates or invent pairings. Resolve these against the intact source. A draft asserts no possession and is not an approved import manifest. Remove temporary private extracts after the approved work. The optional file-export wrapper is excluded from the runtime ZIP. The shared site-local source reader is included and runs only for explicitly requested migration operations. Neither requires a Digits runtime dependency or modifies native accounts or source records.

### Site-specific acceptance and cutover

1. **Inventory and reconcile.** Refresh the actual source, active plugin/flags, native account/role state and target extensions. Confirm normalized unique eligible mappings, including excluded/conflicting rows and existing bindings. A live paginated read is not a transactional snapshot; use authorized quiescence or a consistent restored copy. Do not infer proof from old login/send logs or billing metadata. Resolve stale/recycled/disputed numbers independently. Keep raw mapping evidence private.
2. **Prepare recovery.** Verify a restorable backup in authorized staging and record a private baseline of user IDs, roles, orders, balances and account access. Stage with mobile login/signup and mandatory checkout off; qualify provider delivery, native fallback, recovery (including phone-only accounts), theme/RTL, installed gateway/express/asynchronous paths and proxy/CDN/cache. Review actual target interactions rather than assuming isolated fixtures cover custom extensions.
3. **Apply only the approved mapping.** Obtain explicit authority for production install/update, import and real sends/payments. Keep signup disabled while legacy identities are unresolved to avoid duplicate accounts. Reconcile source drift immediately before import, prevent conflicting legacy identity changes, use the same approved digest and follow each offset to completion. On interruption, stop and inspect actual state; do not retry an altered plan or overwrite existing identities. Verify exact matching bindings/provenance and native ownership against the baseline. Do not rerun an already completed import or try to import from a retired/deleted source.
4. **Cutover.** Obtain separate authorization to revoke the exact migrated ordinary customers' old native sessions (e.g. `wp user session destroy <id> --all` for each reviewed ID), enable affected policies and retire legacy plugins/data. Do not revoke privileged/unrelated users or application credentials; preserve in-flight payment callbacks. Verify old cookies no longer authenticate; imported unverified identities need fresh proof, and verified identities follow the repeat-OTP policy. Test existing customers with and without email, no duplicate account, preserved order/balance ownership, native recovery and actual authorized checkout.
5. **Recover deliberately.** Stop on unexpected conflicts or operational failures; preserve evidence and reconcile in-flight work. Prefer a verified reversible configuration fallback with alternative access and agreed checkout continuity. Deactivation invalidates plugin proof and removes its mandatory checkout enforcement, so is not an automatic safe rollback. Preserve legitimate new orders, balances and identity revisions; whole-site restoration requires controlled quiescence or a separately reconciled recovery plan. Selective reversal requires matching provenance/revision and explicit authorization. Retain legacy data/backups until verified and authorized cleanup; do not recreate or delete unrelated records.

Site-specific evidence and decisions belong in the owning deployment Issue, not in this reusable runbook.

## Privacy, deactivation and purge

Native **Tools → Export/Erase Personal Data** integrates with WordPress accounts resolved by email. For phone-only accounts, use a protected local native user-ID operation:

    wp --user=<administrator> ach-accounts privacy-export --user-id=<native-user-id> --page=1
    wp --user=<administrator> ach-accounts privacy-erase --user-id=<native-user-id> --confirm=erase-account-data

Keep exports private; follow pagination until complete. Verify current identity provenance. Erasure removes attributable temporary proof/recovery/challenge data, not native accounts/orders, and reports a retained identity if removing it would lock out a surviving user. Unattributable archives and aggregate buckets expire normally.

Ordinary deactivate/remove preserves plugin-owned records. Establish alternative access and coordinate checkout first. A deliberate purge is destructive and separate: confirm backup restoration, alternative access, disabled auth/checkout policy, quiescence and explicit authority. Required native capabilities include manage_options, edit_users and delete_plugins.

    wp --user=<administrator> ach-accounts purge --confirm=purge-accounts-data

This deactivates the plugin and removes its own tables, settings, specific recovery/registration metadata, update cache and cleanup/alert events. It does not delete native users, orders or billing data. Phone-only identity mappings will be lost; without backup the operation cannot be undone. If interrupted, leave inactive and reconcile before controlled resume or restore.
