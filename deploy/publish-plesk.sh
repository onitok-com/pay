#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PLESK_HOST="${PLESK_HOST:-plesk}"
VHOST_ROOT="${VHOST_ROOT:-/var/www/vhosts/onitok.com}"
HTTPDOCS_DIR="${VHOST_ROOT}/pay.onitok.com"
APP_LIB_DIR="${VHOST_ROOT}/onitok-pay-app/lib"
PRIVATE_DIR="${VHOST_ROOT}/onitok-pay-private"
USER_OWNER="${USER_OWNER:-onitok.com_iph20yrpw5o:psacln}"
VHOST_OWNER="${VHOST_OWNER:-onitok.com_iph20yrpw5o:psaserv}"

RSYNC_OPTS=(-rlvz --no-owner --no-group --omit-dir-times --delete)

echo "=== 1. Ensuring Plesk pay.onitok.com directories exist ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "mkdir -p ${APP_LIB_DIR} ${HTTPDOCS_DIR} ${PRIVATE_DIR} && chown ${USER_OWNER} ${PRIVATE_DIR} && chmod 700 ${PRIVATE_DIR}"

echo "=== 2. Syncing payment portal libraries -> ${APP_LIB_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/app/lib/" "${PLESK_HOST}:${APP_LIB_DIR}/"

echo "=== 3. Syncing payment public controllers -> ${HTTPDOCS_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/public/" "${PLESK_HOST}:${HTTPDOCS_DIR}/"

echo "=== 4. Removing placeholder index.html & enforcing Plesk ownership ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "
  rm -f ${HTTPDOCS_DIR}/index.html
  chown ${VHOST_OWNER} ${HTTPDOCS_DIR}
  chmod 750 ${HTTPDOCS_DIR}
  chown -R ${USER_OWNER} ${VHOST_ROOT}/onitok-pay-app ${HTTPDOCS_DIR}/index.php ${HTTPDOCS_DIR}/api.php ${HTTPDOCS_DIR}/auth-callback.php
  find ${VHOST_ROOT}/onitok-pay-app ${HTTPDOCS_DIR} -type f ! -name '.php-*' -exec chmod 644 {} +
  find ${VHOST_ROOT}/onitok-pay-app ${HTTPDOCS_DIR} -mindepth 1 -type d -exec chmod 755 {} +
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayConfig.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayAuth.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayStore.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayCrypto.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayRouterClient.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayProviders.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayRenderer.php
  /opt/plesk/php/8.3/bin/php -l ${HTTPDOCS_DIR}/index.php
  /opt/plesk/php/8.3/bin/php -l ${HTTPDOCS_DIR}/auth-callback.php
  /opt/plesk/php/8.3/bin/php -l ${HTTPDOCS_DIR}/api.php
"

echo "=== 5. Verifying live HTTPS auth-only gate on https://pay.onitok.com/ ==="
UNAUTH_HOME="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' https://pay.onitok.com/)"
test "${UNAUTH_HOME}" = "401"
echo "unauth GET / -> HTTP ${UNAUTH_HOME}"

UNAUTH_PROV="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' https://pay.onitok.com/api.php?op=providers)"
test "${UNAUTH_PROV}" = "401"
echo "unauth GET /api.php?op=providers -> HTTP ${UNAUTH_PROV}"

curl -4 --max-time 10 -sf https://pay.onitok.com/api.php?op=healthz | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['ok'] and d['auth_required'] is True; print('healthz:', d)"

AUTH_LOC="$(curl -4 --max-time 10 -s -o /dev/null -D - 'https://pay.onitok.com/api.php?op=auth/login' | awk '/^[Ll]ocation:/{print $2}' | tr -d '\r')"
echo "auth redirect -> ${AUTH_LOC}"
AUTH_CODE="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' "${AUTH_LOC}")"
test "${AUTH_CODE}" = "200"
echo "personauth authorize -> HTTP ${AUTH_CODE}"

curl -4 --max-time 10 -sf https://pay.onitok.com/api.php?op=openapi | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['openapi']=='3.1.0'; print('openapi:', d['openapi'])"
echo "=== Published https://pay.onitok.com/ (auth-only + api.prototypowanie.pl geo-router) successfully ==="
