# Server setup (fresh Ubuntu 24.04)

These are the steps the reference installation was built with. Run them as root and back up every config before you change it.

**Tested with:** Ubuntu 24.04, Postfix 3.8, Dovecot 2.3.21 (with Pigeonhole), MariaDB 10.11, nginx, PHP 8.3-FPM and OpenDKIM.

## 1. Packages
```bash
apt install postfix postfix-mysql dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-mysql dovecot-sieve \
  dovecot-managesieved mariadb-server nginx php8.3-fpm php8.3-mysql php8.3-mbstring php8.3-intl php8.3-xml \
  opendkim opendkim-tools fail2ban fonts-vazirmatn rsync
groupadd -g 5000 vmail && useradd -u 5000 -g vmail -d /var/vmail -s /usr/sbin/nologin vmail
install -d -o vmail -g vmail -m 770 /var/vmail
install -d -o vmail -g vmail -m 750 /var/lib/onwebs-mail/sieve
```

## 2. Database
```bash
mysql -e "CREATE DATABASE onwebs_mail CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql onwebs_mail < server/schema.sql
install -d -m 700 /root/.secrets/webmail
A=$(openssl rand -hex 24); S=$(openssl rand -hex 24)
printf 'MAILAPP_PASS=%s\nMAILSRV_PASS=%s\n' "$A" "$S" > /root/.secrets/webmail/db.env; chmod 600 /root/.secrets/webmail/db.env
sed -e "s/__MAILAPP_PASS__/$A/g" -e "s/__MAILSRV_PASS__/$S/g" server/db-users.sql.tmpl | mysql
mysql onwebs_mail < server/schema-api.sql
```

## 3. Dovecot
- Copy `server/dovecot/99-onwebs.conf` and `98-onwebs-quota.conf` into `/etc/dovecot/conf.d/`. Replace `__TLS_CERT__`, `__TLS_KEY__` and `__MAIL_HOST__` in them.
- Comment out `!include auth-system.conf.ext` in `10-auth.conf`.
- Copy `dovecot-sql.conf.ext` and `dovecot-dict-sql.conf.ext` into `/etc/dovecot/`, set `__MAILSRV_PASS__`, and set the owner to `root:dovecot` with mode 640.
- Run `doveconf -n`, then `systemctl restart dovecot`.

## 4. Postfix
- Copy `server/postfix/sql/*.cf` into `/etc/postfix/sql/`, set `__MAILSRV_PASS__`, and set the owner to `root:postfix` with mode 640.
- Apply `server/postfix/main.cf.snippet`, including the master.cf notes in it.
- Run `postfix check`, then `systemctl restart postfix`.

## 5. Root helper and timers
```bash
install -m 750 server/sbin/onwebs-mailctl server/sbin/mail-user /usr/local/sbin/
install -d -m 751 /etc/onwebs-mail
printf 'user = mailsrv\npassword = %s\ndbname = onwebs_mail\n' "$S" > /etc/onwebs-mail/mailctl.ini; chmod 600 /etc/onwebs-mail/mailctl.ini
useradd --system --home-dir /srv/webmail --shell /usr/sbin/nologin --user-group webmail
cp server/systemd/* /etc/systemd/system/ && systemctl daemon-reload
systemctl enable --now onwebs-mailctl.socket onwebs-mail-usage.timer
```
- OpenDKIM must use `KeyTable` and `SigningTable` in `/etc/opendkim/` (`refile:`). The helper adds a key there for every new domain.

## 6. Web app
```bash
cp deploy/install.env.example /etc/onwebs-mail/install.env && chmod 600 /etc/onwebs-mail/install.env   # then edit it
bash deploy/install.sh
```
Create the first super admin. Pick the password yourself; it is stored only as an argon2id hash:
```bash
H=$(php -r 'echo password_hash(trim(fgets(STDIN)), PASSWORD_ARGON2ID);')   # type the password, then Enter
mysql onwebs_mail -e "INSERT INTO admins(username,password_hash,role) VALUES('admin','$H','super')"
```
Then get a real certificate for `WEBMAIL_HOST`, `autoconfig.<domain>` and `autodiscover.<domain>` (for example with certbot), put its paths in `install.env`, and run `install.sh` again.

## 7. Check
```bash
onwebs-mail-api-token e2e-test root super
python3 tests/e2e.py
python3 tests/api_test.py
```
Both test scripts use throwaway `*.example.test` domains and delete them afterwards.
