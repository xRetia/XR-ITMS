#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${XRITMS_SMOKE_PORT:-18754}"
BASE_URL="http://127.0.0.1:${PORT}/ACS"
TMP_DIR="$(mktemp -d)"
PID=""

cleanup() {
  [[ -n "${PID}" ]] && kill "${PID}" 2>/dev/null || true
  rm -rf "${TMP_DIR}"
  rm -f "${ROOT}/storage/xritms/xr_itms.db" "${ROOT}/storage/xritms/"*.log
}
trap cleanup EXIT

mkdir -p "${ROOT}/storage/tmp" "${ROOT}/storage/xritms"
cd "${ROOT}"
php -S "127.0.0.1:${PORT}" public/index.php >"${TMP_DIR}/server.log" 2>&1 &
PID=$!
sleep 1

curl --fail --silent --show-error --user xritms:xritms -A XR-ITMS-BASIC-SMOKE \
  -D "${TMP_DIR}/inform.headers" \
  --data-binary @"${ROOT}/tests/fixtures/huawei_tr181_inform.xml" \
  -H 'Content-Type: text/xml; charset=utf-8' -H 'SOAPAction: ""' \
  "${BASE_URL}" -o "${TMP_DIR}/inform.xml"
grep -q 'HTTP/.* 200' "${TMP_DIR}/inform.headers"
grep -q '<cwmp:InformResponse>' "${TMP_DIR}/inform.xml"
! grep -q 'NoMoreRequests' "${TMP_DIR}/inform.xml"

curl --fail --silent --show-error --user xritms:xritms -A XR-ITMS-BASIC-SMOKE \
  -D "${TMP_DIR}/command.headers" -X POST \
  -H 'Content-Type: text/xml; charset=utf-8' -H 'SOAPAction: ""' \
  "${BASE_URL}" -o "${TMP_DIR}/command.xml"
grep -q 'HTTP/.* 200' "${TMP_DIR}/command.headers"
grep -q '<cwmp:SetParameterValues>' "${TMP_DIR}/command.xml"
grep -q 'xsd:boolean' "${TMP_DIR}/command.xml"
grep -q 'xsd:unsignedInt' "${TMP_DIR}/command.xml"

curl --fail --silent --show-error --digest --user xritms:xritms -A XR-ITMS-DIGEST-SMOKE \
  -D "${TMP_DIR}/digest.headers" \
  --data-binary @"${ROOT}/tests/fixtures/huawei_tr181_inform.xml" \
  -H 'Content-Type: text/xml; charset=utf-8' -H 'SOAPAction: ""' \
  "${BASE_URL}" -o "${TMP_DIR}/digest.xml"
grep -q 'HTTP/.* 401' "${TMP_DIR}/digest.headers"
grep -q 'WWW-Authenticate: Digest' "${TMP_DIR}/digest.headers"
grep -q 'HTTP/.* 200' "${TMP_DIR}/digest.headers"
grep -q '<cwmp:InformResponse>' "${TMP_DIR}/digest.xml"

echo 'HTTP smoke suite passed: routing, Basic/Digest authentication, Inform acknowledgement, and queued SetParameterValues dispatch.'
