#!/bin/bash
# Create/rotate an API token for a trusted local caller.
#   api-token.sh <name> <linux-group> super|domains [comma-domains]
# Writes the token to /etc/onwebs-mail/api/<name>.token (root:<group> 0640); DB keeps only sha256.
set -euo pipefail
NAME=$1; GROUP=$2; SCOPE=$3; DOMS=${4:-}
[[ $NAME =~ ^[a-z0-9-]{3,64}$ ]] || { echo "bad name"; exit 1; }
getent group "$GROUP" >/dev/null || { echo "no group $GROUP"; exit 1; }
[[ $SCOPE == super || $SCOPE == domains ]] || { echo "scope super|domains"; exit 1; }
install -d -m 751 -o root -g root /etc/onwebs-mail
install -d -m 750 -o root -g "$GROUP" /etc/onwebs-mail/api 2>/dev/null || chgrp "$GROUP" /etc/onwebs-mail/api
TOK=$(head -c 32 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n')
H=$(printf %s "$TOK" | sha256sum | cut -d' ' -f1)
umask 027
printf '%s\n' "$TOK" > /etc/onwebs-mail/api/$NAME.token.new
chown root:"$GROUP" /etc/onwebs-mail/api/$NAME.token.new; chmod 640 /etc/onwebs-mail/api/$NAME.token.new
mysql onwebs_mail -e "INSERT INTO api_tokens(name,token_hash,max_scope,domains) VALUES('$NAME','$H','$SCOPE',NULLIF('$DOMS',''))
  ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash), max_scope=VALUES(max_scope), domains=VALUES(domains), active=1"
mv -f /etc/onwebs-mail/api/$NAME.token.new /etc/onwebs-mail/api/$NAME.token
echo "token $NAME ready: /etc/onwebs-mail/api/$NAME.token (group $GROUP, scope $SCOPE)"
