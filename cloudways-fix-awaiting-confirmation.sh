#!/usr/bin/env bash
# Cloudways SSH: paste into the terminal (or: bash cloudways-fix-awaiting-confirmation.sh)
# Fixes HTTP 500 on GET /api/v1/technician/orders/awaiting-confirmation when Phase 01
# order confirmation columns were not migrated after deploy.

set -euo pipefail

APP_DIR="/home/master/applications/jnqpzfezfw/public_html"
BASE_URL="${APP_URL_OVERRIDE:-https://phplaravel-909502-6765961.cloudwaysapps.com}"

cd "$APP_DIR"
echo "==> $(pwd)"

git pull origin main || true

# Applies Phase 01 columns (including repair migration if the first one was
# marked ran without creating columns).
php artisan migrate --force
php artisan optimize:clear

echo "==> Schema check"
php artisan tinker --execute="foreach (['confirmation_state','escalation_status','confirmed_by_user_id','platform_escalated_at'] as \$c) { echo \$c.'='.(Illuminate\Support\Facades\Schema::hasColumn('orders',\$c)?'yes':'NO').PHP_EOL; }"

echo "==> Verify awaiting-confirmation"
TOKEN=$(curl -sS -X POST -H "Accept: application/json" -H "Content-Type: application/json" \
  "$BASE_URL/api/v1/technician/demo-login" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["token"] ?? "";')

if [ -z "$TOKEN" ]; then
  echo "ERROR: demo-login failed (no token)"
  exit 1
fi

curl -sS -o /tmp/cw_awaiting.json -w "awaiting-confirmation HTTP %{http_code}\n" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer $TOKEN" \
  "$BASE_URL/api/v1/technician/orders/awaiting-confirmation"

head -c 400 /tmp/cw_awaiting.json; echo
echo "==> Done (expect HTTP 200 with count/orders envelope)"
