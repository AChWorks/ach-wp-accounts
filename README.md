# ACh WP Accounts

Mobile-first authentication and verified mobile identity for WordPress and WooCommerce. Uses native WordPress accounts, roles and sessions, and leaves WooCommerce in control of customers, carts, orders and payments.

## Features

- Unified mobile OTP sign-in and signup, native password/email alternatives and account recovery.
- Verified mobile linking and profile management; mobile identity and search in native user/customer lists.
- Optional inline mobile verification at payment, including Classic Checkout, Checkout Blocks and order-pay.
- Kavenegar and Melipayamak SMS, configurable spend protection, optional manual verification by a trusted administrator, and delivery diagnostics.
- Responsive English/Persian (RTL) forms, inherited site appearance and optional local customization.
- Site-local Digits migration, native WP-CLI commands and protected WordPress Abilities where supported.

## Install and configure

Requires **WordPress 6.3+**, **PHP 8.1+**, HTTPS for the account flow and a supported single-site WordPress installation. WooCommerce is optional; its own requirements apply.

1. Download `ach-wp-accounts.zip` from the [latest stable release](https://github.com/AChWorks/ach-wp-accounts/releases/latest). Do not use the generated source archive.
2. Install via **Plugins → Add New → Upload Plugin**, then activate.
3. Open **ACh WP Accounts → SMS** and configure a provider. Set account policies and security, and validate actual delivery and native access before enabling customer authentication or checkout requirements.
4. See the [operator guide](docs/OPERATIONS.md) for settings, troubleshooting, manual verification and safe rollout.

The active plugin supports native WordPress updates without a GitHub token. New installations leave mobile authentication, mobile signup, mandatory checkout verification and manual verification disabled until configured.

### Embed the account form

Use `[ach_wp_accounts]` for an inline form or `[ach_wp_accounts display="popup"]` for a sign-in popup. Registration and available methods follow the same site policies.

### Replacing Digits

Keep mobile signup disabled until existing mappings are reconciled. Use the [reviewed migration and cutover procedure](docs/OPERATIONS.md#reviewed-digits-mapping-migration); import preserves existing accounts and does not establish possession of a phone number.

## Documentation

| Reference | Contents |
| --- | --- |
| [Operator guide](docs/OPERATIONS.md) | Configuration, security, diagnostics, migration, privacy and recovery |
| [Project specification](docs/PROJECT-SPEC.md) | Product scope, architecture and approved behavior |
| [Development and verification](docs/DEVELOPMENT.md) | Implementation contracts, tests, integrations and release preparation |
| [Issues](https://github.com/AChWorks/ach-wp-accounts/issues) · [Releases](https://github.com/AChWorks/ach-wp-accounts/releases) | Work tracking, review/delivery evidence and version history |

[License](LICENSE).

<!-- Temporary CI scope verification; not for integration. -->
