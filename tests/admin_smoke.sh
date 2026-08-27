#!/usr/bin/env bash
# XR-ITMS administrative surface smoke suite.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${XRITMS_ADMIN_SMOKE_PORT:-18758}"
BASE="http://127.0.0.1:${PORT}"
COOKIE="$(mktemp)"
LOG="$(mktemp)"
DB="${ROOT}/storage/xritms/xr_itms.db"
PID=""

cleanup() {
    [[ -n "$PID" ]] && kill "$PID" 2>/dev/null || true
    [[ -n "$PID" ]] && wait "$PID" 2>/dev/null || true
    rm -f "$COOKIE" "$LOG" "$DB"
}
trap cleanup EXIT

php -S "127.0.0.1:${PORT}" -t "${ROOT}/public" "${ROOT}/public/index.php" >"$LOG" 2>&1 &
PID=$!
sleep 1

root_status="$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' --location "${BASE}/")"
login_status="$(curl --silent --show-error --output /tmp/xritms-admin-login.html --write-out '%{http_code}' "${BASE}/admin/login")"
asset_status="$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' "${BASE}/static/js/vue.global.prod.js")"
[[ "$root_status" == "200" && "$login_status" == "200" && "$asset_status" == "200" ]]
grep -q 'XR-ITMS' /tmp/xritms-admin-login.html
rm -f /tmp/xritms-admin-login.html

curl --silent --show-error --cookie-jar "$COOKIE" --location \
    --data 'login=1&username=admin&password=admin123' \
    "${BASE}/admin/login" >/dev/null

for action in stats devices templates tasks logs settings; do
    payload="$(curl --silent --show-error --cookie "$COOKIE" "${BASE}/admin/api?action=${action}")"
    [[ "$payload" == *'"code":0'* ]] || { echo "Admin API ${action} failed: ${payload}" >&2; exit 1; }
done

rpc_payload="$(curl --silent --show-error --cookie "$COOKIE" "${BASE}/admin/api?action=rpc_tree&device_id=0")"
[[ "$rpc_payload" == *'"code":0'* ]]
invalid_task="$(curl --silent --show-error --cookie "$COOKIE" --data-urlencode 'task_name=bad' --data-urlencode 'task_type=unknown' --data-urlencode 'device_ids=[]' --data-urlencode 'task_params={}' "${BASE}/admin/api?action=task_create")"
[[ "$invalid_task" == *'"code":400'* ]]

echo "Admin smoke suite passed: route, login, static assets, authenticated APIs, RPC tree endpoint, and task validation."
