# wp-plugin-qa

Reusable WordPress plugin quality gate for the danielk-am plugin portfolio.

Every plugin repository wires one thin caller workflow (`.github/workflows/quality.yml`)
into this reusable workflow. After merge, every push, pull request and manual
dispatch runs the full gate with no further setup.

## What runs

**Static job** (fast, no WordPress):
1. `php -l` on every PHP file in the checkout (skips `.git`, `vendor`, `node_modules`, `build`).
2. Compatibility gate (`bin/wpqa-static-check.php`):
   - Required headers: `Plugin Name`, `Version`, `Requires at least`, `Requires PHP` (error if missing).
   - WooCommerce plugins (input `woo: true`): HPOS readiness — the plugin **must** declare
     `FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true )` (error);
     `WC requires at least` / `WC tested up to` headers and the `cart_checkout_blocks`
     declaration are warnings until adopted.
   - `readme.txt` presence and text-domain match are warnings.
3. PHPCS with WordPress/WooCommerce coding standards — runs only when the repo
   has a `phpcs.xml(.dist)`.
4. PHPStan — runs only when the repo has a `phpstan.neon(.dist)`.

**Runtime job** (one leg per caller matrix entry, defaults PHP 8.3 / WP latest):
- Disposable WordPress (latest) + MySQL 8.
- WooCommerce plugins: WooCommerce latest with a dedicated **HPOS on / HPOS off** matrix leg.
- Plugin packaged with `wp dist-archive` (respects `.distignore`, zip root pinned to the slug via `--dest-dir`), installed and activated.
- **Plugin Check (PCP)** runs against the installed package via
  `wp plugin check <slug> --format=json`; every official finding blocks
  (`bin/ci-plugin-check.php`, printing each blocking file/line/code in the log).
  Waive specific warning codes with the `pcp-waived` input (e.g.
  `plugin_header_requires_plugins_not_in_directory` for private dependencies the
  .org directory cannot see), or exclude a .org-only check slug explicitly via
  `pcp-exclude-checks` (e.g. `plugin_updater` for self-hosted `Update URI`
  plugins).
- `setup-php` authenticates with `GITHUB_TOKEN` and is backed by an automatic
  official `wp-cli.phar` retry fallback so transient GitHub API rate limits
  cannot cause `wp: command not found`.
- **PHPUnit** when the repo has `phpunit.xml(.dist)`:
  - `standalone` mode: plain `phpunit --configuration phpunit.xml.dist`.
  - `woocommerce-dev` mode (bootstrap references `WP_TESTS_DIR`/`WC_PLUGIN_DIR`):
    installs the WordPress test library, clones WooCommerce, `composer install`,
    then runs PHPUnit against that leg's WooCommerce version and HPOS state.

GitHub Actions cannot generate a `strategy.matrix` from `needs.*.outputs` inside
a reusable workflow, so the matrix lives in the caller: two reusable workflows
(`static.yml`, `runtime.yml`) and a caller-owned matrix that fans the runtime
out per PHP/Woo/HPOS leg.

## Caller template

```yaml
name: Plugin QA
on:
  pull_request:
  push:
    branches: [main]
  workflow_dispatch:
permissions:
  contents: read
jobs:
  static:
    uses: danielk-am/wp-plugin-qa/.github/workflows/static.yml@main
    with:
      slug: <plugin-slug>
      main-file: <main-plugin-file.php>
      woo: true        # or false
  runtime:
    needs: static
    strategy:
      fail-fast: false
      matrix:
        include:
          - hpos: 'yes'   # WooCommerce plugins: one leg per tested HPOS state
          - hpos: 'no'
    uses: danielk-am/wp-plugin-qa/.github/workflows/runtime.yml@main
    with:
      slug: <plugin-slug>
      woo: true
      hpos: ${{ matrix.hpos }}
      # php: '8.3'        # optional per-leg overrides
      # wp: 'latest'
      # woo-version: 'latest'
      # pcp-waived: 'some_warning_code'
      # pcp-exclude-checks: 'plugin_updater'  # only for self-hosted Update URI plugins
```

Non-WooCommerce plugins drop the matrix and pass `woo: false`. Plugins whose
source lives in a subdirectory pass `source-dir`.

## Local run

On any host with PHP on PATH, from the plugin repo root:

```bash
bash <kit>/bin/wpqa-local.sh --main-file <main-plugin-file.php> --slug <slug> --woo <true|false>
```

`WPQA_KIT` may point at a local checkout of this repository.

## Meta-test

The gate script's own contract is enforced by `bin/plugin-check-gate-test.php`
(clean pass, warnings block, errors block, malformed report fails, waived
warnings pass only when explicitly waived):

```bash
php bin/plugin-check-gate-test.php
```

## Discipline (skills entry point)

The shared skill `shipping-wordpress-plugins` makes this gate part of the
definition of done: no plugin change is "done" until the static gate passes
locally and CI is green (PCP clean, HPOS matrix green, PHPUnit green where
tests exist).
