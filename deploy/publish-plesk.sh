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
  chown -R ${USER_OWNER} ${VHOST_ROOT}/onitok-pay-app ${HTTPDOCS_DIR}/index.php ${HTTPDOCS_DIR}/api.php
  find ${VHOST_ROOT}/onitok-pay-app ${HTTPDOCS_DIR} -type f ! -name '.php-*' -exec chmod 644 {} +
  find ${VHOST_ROOT}/onitok-pay-app ${HTTPDOCS_DIR} -mindepth 1 -type d -exec chmod 755 {} +
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayConfig.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayStore.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayCrypto.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayProviders.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayRenderer.php
  /opt/plesk/php/8.3/bin/php -l ${HTTPDOCS_DIR}/index.php
  /opt/plesk/php/8.3/bin/php -l ${HTTPDOCS_DIR}/api.php
"

echo "=== 5. Verifying live HTTPS https://pay.onitok.com/ ==="
curl -4 --max-time 10 -sfI https://pay.onitok.com/ | head -n 6
curl -4 --max-time 10 -sf https://pay.onitok.com/api.php?op=healthz
echo ""
curl -4 --max-time 10 -sf https://pay.onitok.com/api.php?op=providers | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['ok'] and len(d['providers'])>=5; print('providers:', [p['id']+':'+p['mode'] for p in d['providers']])"
curl -4 --max-time 10 -sf https://pay.onitok.com/api.php?op=openapi | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['openapi']=='3.1.0'; print('openapi:', d['openapi'])"
echo "=== Published https://pay.onitok.com/ successfully ==="
