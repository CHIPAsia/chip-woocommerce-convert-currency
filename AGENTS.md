# AGENTS.md

This file provides guidance to AI coding agents working in this repository.

## Project Overview

This is a WordPress plugin that converts unsupported currencies to Malaysian Ringgit (MYR) for the CHIP for WooCommerce payment gateway. It integrates with Bank Negara Malaysia (BNM) API (default) and Open Exchange Rate (OER) to fetch live exchange rates, with an optional fixed-rate fallback.

## Architecture

### Plugin Lifecycle

The entry point is `chip-woo-convert-currency.php`, which instantiates the `ChipWooConvertCurrency` singleton. The class:

1. **Defines constants** (`CHIP_WCC_MODULE_VERSION`, `CHIP_WCC_FILE`, etc.)
2. **Includes admin settings** (`includes/admin/currency-settings.php`) only when `is_admin()`
3. **Registers a script** (`assets/js/admin/currency-settings.js`) for the settings UI
4. **Sets up exchange rate provider** based on the `chip_wcc_options` option (`bnm`, `oer`, or `fixedrate`)
5. **Attaches repetitive hooks** across six CHIP gateway instances (`wc_gateway_chip` through `wc_gateway_chip_6`)
6. **Adds a Settings link** on the plugins page via `plugin_action_links_`

### Exchange Rate Providers

The provider is selected at runtime via `get_option('chip_wcc_options')`:

- **`bnm`** (default): `ChipBNMAPI` in `includes/BankNegaraMalaysia.php`. Fetches from `https://api.bnm.gov.my/public/exchange-rate`. Requires a null `User-Agent` header and `Accept: application/vnd.BNM.API.v1+json`.
- **`oer`**: `ChipOpenExchangeRate` in `includes/OpenExchangeRate.php`. Fetches from `https://openexchangerates.org/api/latest.json`. Requires `get_option('wcc_oer_key')`.
- **`fixedrate`**: No provider instance; `get_current_conversion()` returns `get_option('wcc_fixed_rate')` directly.

All providers cache rates using WordPress transients (`wc_chip_amount_converter_bnm` / `wc_chip_amount_converter_oer`) with a default TTL of 30 minutes. The TTL is filterable via `wc_chip_currency_provider_refresh_minutes`.

### Currency Conversion Flow

Conversion happens in `purchase_parameter()`:

1. If `purchase.currency` is missing or already `MYR`, return unchanged.
2. Fetch the current conversion rate via `get_current_conversion( $purchase_currency )`.
3. Multiply every product price, `total_override` and `total` by the rate, then apply:
   - Percentage charge: `charge_percent` (e.g., 1.05 for 5%)
   - Fixed charge: `charge_fixed_cent` (added once, on the order-level total, and only when the amount is positive)
4. Round the result to integer cents and set currency to `MYR`.
5. Record the converted amount on the order (`_chip_convert_currency_amounts`) together with
   the order total (in the order's own currency) it was created for.

The plugin also declares supported currencies per provider via `apply_base_currency()` and forces the purchase currency to `MYR` via `apply_myr_currency()`.

### Payment amount check

A converted purchase carries MYR while the order carries the store currency, so the gateway's
own comparison would hold every paid order. `payment_matches_order_amount()` (hooked to
`chip_<gateway id>_payment_matches_order_amount`) accepts the purchase when its amount equals a
recorded attempt **and** the order still totals what that attempt was created for. If the order was
re-priced (the gateway's "edited total" case) the attempt no longer matches and the gateway's
verdict stands, so the order is held for review instead of completing at the old amount.

### Admin Settings UI

`CurrencySettings` (in `includes/admin/currency-settings.php`) injects fields into **WooCommerce → Settings → General** via the `woocommerce_general_settings` filter. Settings include:

- API provider dropdown (`chip_wcc_options`)
- Open Exchange Rate API key (`wcc_oer_key`)
- Fixed exchange rate (`wcc_fixed_rate`)
- Percentage charge (`wcc_percentage_rate`)
- Fixed charge in cents (`wcc_fixed_charge`)

The JavaScript in `assets/js/admin/currency-settings.js` shows/hides the OER key and fixed-rate fields based on the selected provider.

### HPOS Compatibility

The plugin declares compatibility with WooCommerce High-Performance Order Storage (HPOS) in the `before_woocommerce_init` action.

### No Refund Support

`can_refund_order()` returns `false` only for orders that went through conversion (order currency
is not `MYR`), because the converted amounts make automatic refunds unsafe. Those refunds must be
handled manually through the CHIP merchant dashboard; MYR orders keep the gateway's normal refund
support.

## Common Commands

### Run PHPUnit tests locally

```bash
composer install
vendor/bin/phpunit
```

Tests are in `tests/` with a bootstrap stubbing WordPress functions.

### Run PHPCS locally

```bash
composer install
vendor/bin/phpcs --standard=phpcs.xml .
```

The codebase follows WordPress Coding Standards (WPCS). There are a handful of file-naming convention warnings that are intentionally left as-is to preserve backward compatibility.

### Build a release zip locally

```bash
git archive --format=zip --output=chip-woo-convert-currency.zip HEAD
```

`.gitattributes` excludes development files (`.github/`, `README.md`, `composer.json`, `tests/`, `scripts/`, etc.) from the archive automatically.

### Test plugin activation (GitHub Actions)

CI runs on pushes and PRs to `main`:

- `.github/workflows/plugin-activation.yml` — Spins up WordPress + MariaDB, installs CHIP for WooCommerce via WP-CLI, and activates this plugin.
- `.github/workflows/build-zip.yml` — Builds a zip artifact via `git archive`.
- `.github/workflows/plugin-check.yml` — PHP 7.4–8.4 compatibility, PHPCS (WordPress Standards), PHPUnit tests, and WordPress Plugin Check.
- `.github/workflows/pr-summary.yml` — Auto-generates PR descriptions using AI.
- `.github/workflows/release-zip.yml` — Auto-creates GitHub release + uploads zip when a `v*.*.*` tag is pushed.

## Releasing (done by hand — there is no release workflow)

`prepare-release.yml` was removed: its AI changelog step pointed at a dead endpoint
(`api.ollama.com` → 410 Gone) and could write that error into the changelog. Cut releases manually:

```bash
# 1. bump (updates the header, readme Stable tag, changelog.txt and CHIP_WCC_MODULE_VERSION)
printf 'Fixed - ...\n' > /tmp/changelog-entry.txt
./scripts/bump-version.sh --yes --changelog-file /tmp/changelog-entry.txt X.Y.Z

# 2. the script drops the bullets in without a version header — add "= X.Y.Z YYYY-MM-DD ="
#    at the top of the entry in both changelog.txt and readme.txt
$EDITOR changelog.txt readme.txt

# 3. PR, wait for CI, merge
# 4. tag the merge commit — release-zip.yml then publishes a GitHub release with the zip
git tag -a vX.Y.Z -m "X.Y.Z — <one line summary>"
git push origin vX.Y.Z
```

This plugin is **not on WordPress.org** — there is no SVN deploy, the GitHub release zip is the
release. `scripts/generate_release_notes.py <diff-file> <tag> [commits-file]` can draft the
changelog entry; it uses the AI service when it is configured and falls back to the commit
subjects otherwise.

## Important Notes

- **`readme.txt` carries only the current release.** WordPress.org renders the changelog from `readme.txt`, so it must hold exactly one version entry; `changelog.txt` keeps the full history.
- **Version consistency**: The plugin version appears in four places — the file header in `chip-woo-convert-currency.php`, `readme.txt` (`Stable tag:`), `changelog.txt`, and the `CHIP_WCC_MODULE_VERSION` constant. Keep them in sync when bumping versions. Use `scripts/bump-version.sh` to automate this.
- **Error handling**: If rate fetching fails, `get_current_conversion()` throws an exception. This is intentional — it prevents buyers from paying an incorrect amount.
- **Line endings**: `.gitattributes` enforces LF for `.php`, `.js`, `.css`, `.txt`, and `.md` files.
- **Coding standards**: The codebase follows WordPress Coding Standards. When editing, use tabs for indentation, place opening braces on the same line, and use Yoda conditions.
