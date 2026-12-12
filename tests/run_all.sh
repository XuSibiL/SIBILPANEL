#!/usr/bin/env bash
# Complete local regression matrix for a SIBIL source checkout.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

php build/assemble.php
php -l sibil.php
bash -n bin/sibil

tests=(
  "php tests/test_db_tx_pdo_compat.php"
  "php tests/test_payment_iran_controls.php"
  "php tests/test_stars_precheckout_and_customer_path.php"
  "php tests/test_wallet_lifecycle.php"
  "php tests/test_mirza_payment_aliases.php"
  "php tests/test_payment_tetrapay.php"
  "php tests/test_payment_sibilpay.php"
  "php tests/test_sibilpay_webhook.php"
  "php tests/test_tetrapay_preflight_fast.php"
  "php tests/test_mirza_payment_selector.php"
  "php tests/test_crypto_gateway_lifecycle.php"
  "php tests/test_metered_product_callbacks.php"
  "php tests/test_hourly_unlimited.php"
  "php tests/test_hourly_active_users.php"
  "php tests/test_v318_unlimited.php"
  "php tests/test_trial_quota_and_unlimited_min_balance.php"
  "php tests/test_rbac_force_join.php"
  "php tests/test_gateway_usage_and_nav.php"
  "php tests/test_nav_back_sections.php"
  "php tests/test_ui_menu_and_rich.php"
  "php tests/test_text_html_balance.php"
  "bash tests/test_cli_safety.sh"
)

for command in "${tests[@]}"; do
  printf '\n%s\n' "══════════ $command ══════════"
  bash -c "$command"
done

git diff --check
printf '\n%s\n' 'All SIBIL local regressions passed.'
