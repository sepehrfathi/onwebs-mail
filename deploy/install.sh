#!/bin/bash
# OnWebs Mail installer/updater — run as root on the server from the unpacked release dir.
set -euo pipefail
SRC=$(cd "$(dirname "$0")/.." && pwd)
ENVF=/etc/onwebs-mail/install.env
[ -f $ENVF ] || { echo "missing $ENVF — copy deploy/install.env.example there and edit it"; exit 1; }
. $ENVF
: "${WEBMAIL_HOST:?}" "${MAIL_HOST:?}" "${TLS_CERT:?}" "${TLS_KEY:?}"; SERVER_IP=${SERVER_IP:-}; SECRETS_DIR=${SECRETS_DIR:-/root/.secrets/webmail}
for v in WEBMAIL_HOST MAIL_HOST; do [[ ${!v} =~ ^[a-z0-9.-]+$ ]] || { echo "bad $v"; exit 1; }; done
render() { sed -e "s#__WEBMAIL_HOST__#$WEBMAIL_HOST#g" -e "s#__MAIL_HOST__#$MAIL_HOST#g" -e "s#__SERVER_IP__#$SERVER_IP#g" -e "s#__TLS_CERT__#$TLS_CERT#g" -e "s#__TLS_KEY__#$TLS_KEY#g" "$1"; }
TS=$(date +%Y%m%d-%H%M%S); BK=/root/rollback/webmail-app-$TS; mkdir -p "$BK"
. "$SECRETS_DIR/db.env"
id webmail >/dev/null 2>&1 || useradd --system --home-dir /srv/webmail --shell /usr/sbin/nologin --user-group webmail
install -d -m 755 -o root -g root /srv/webmail
[ -d /srv/webmail/app ] && cp -a /srv/webmail/app "$BK/app"
# code: root-owned, readable by webmail only (no write access for the app)
rsync -a --delete --exclude config/config.php "$SRC/app/" /srv/webmail/app/
chown -R root:webmail /srv/webmail/app; find /srv/webmail/app -type d -exec chmod 750 {} +; find /srv/webmail/app -type f -exec chmod 640 {} +
install -d -m 750 -o root -g webmail /srv/webmail/app/config /srv/webmail/app/public/assets/fonts
if [ ! -f /srv/webmail/app/config/config.php ]; then
  render "$SRC/deploy/config.php.tmpl" | sed "s/__MAILAPP_PASS__/$MAILAPP_PASS/" > /srv/webmail/app/config/config.php
fi
chown root:webmail /srv/webmail/app/config/config.php; chmod 640 /srv/webmail/app/config/config.php
for w in Regular Medium Bold; do install -m 644 /usr/share/fonts/truetype/vazirmatn/Vazirmatn-$w.ttf /srv/webmail/app/public/assets/fonts/; done
# nginx (www-data) must read public assets
chmod 755 /srv/webmail/app /srv/webmail/app/public; find /srv/webmail/app/public/assets -type d -exec chmod 755 {} +; find /srv/webmail/app/public/assets -type f -exec chmod 644 {} +
# data: sessions/uploads — only webmail
install -d -m 700 -o webmail -g webmail /srv/webmail/data /srv/webmail/data/sessions /srv/webmail/data/tmp
install -d -m 750 -o webmail -g adm /var/log/onwebs-webmail
for f in auth.log php.log; do [ -f /var/log/onwebs-webmail/$f ] || install -m 640 -o webmail -g adm /dev/null /var/log/onwebs-webmail/$f; done
# php-fpm pool
[ -f /etc/php/8.3/fpm/pool.d/webmail.conf ] && cp -a /etc/php/8.3/fpm/pool.d/webmail.conf "$BK/"
install -m 644 "$SRC/deploy/pool.conf" /etc/php/8.3/fpm/pool.d/webmail.conf
php-fpm8.3 -t 2>&1 | tail -1
systemctl reload php8.3-fpm
# API tables (idempotent)
mysql onwebs_mail < "$SRC/server/schema-api.sql"
install -m 750 "$SRC/deploy/api-token.sh" /usr/local/sbin/onwebs-mail-api-token
# nginx
[ -f /etc/nginx/sites-available/onwebs-mail-api ] && cp -a /etc/nginx/sites-available/onwebs-mail-api "$BK/"
install -m 644 "$SRC/deploy/nginx-mail-api" /etc/nginx/sites-available/onwebs-mail-api
ln -sf /etc/nginx/sites-available/onwebs-mail-api /etc/nginx/sites-enabled/onwebs-mail-api
for f in /etc/nginx/sites-available/$WEBMAIL_HOST /etc/nginx/conf.d/onwebs-webmail-limits.conf; do [ -f $f ] && cp -a $f "$BK/"; done
install -m 644 "$SRC/deploy/nginx-webmail-limits.conf" /etc/nginx/conf.d/onwebs-webmail-limits.conf
render "$SRC/deploy/nginx-webmail" > /etc/nginx/sites-available/$WEBMAIL_HOST; chmod 644 /etc/nginx/sites-available/$WEBMAIL_HOST
ln -sf /etc/nginx/sites-available/$WEBMAIL_HOST /etc/nginx/sites-enabled/$WEBMAIL_HOST
if nginx -t 2>/dev/null; then systemctl reload nginx; else echo "nginx -t FAILED — reverting vhost"; rm -f /etc/nginx/sites-enabled/$WEBMAIL_HOST /etc/nginx/sites-enabled/onwebs-mail-api; nginx -t; exit 1; fi
# fail2ban
install -m 644 "$SRC/deploy/f2b-filter.conf" /etc/fail2ban/filter.d/onwebs-webmail.conf
install -m 644 "$SRC/deploy/f2b-jail.local" /etc/fail2ban/jail.d/onwebs-webmail.local
fail2ban-client reload >/dev/null && sleep 1 && fail2ban-client status onwebs-webmail | head -3
install -m 644 "$SRC/deploy/logrotate" /etc/logrotate.d/onwebs-webmail
[ -f /root/setup-log.md ] && echo "- [webmail] $(date '+%F %T') app installed/updated -> /srv/webmail/app (pool webmail, nginx $WEBMAIL_HOST, jail onwebs-webmail); previous copy $BK" >> /root/setup-log.md
echo INSTALL_OK
