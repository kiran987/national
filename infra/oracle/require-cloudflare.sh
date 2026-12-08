#!/bin/bash
# Make the NAA site answer only requests that arrive through Cloudflare (Authenticated Origin Pulls).
# Turn the setting on in Cloudflare first. Run with sudo on the server.
# Changes only the NAA site file. Tests afterwards and puts everything back if any check fails.
set -euo pipefail
CONF="${CONF:-/etc/nginx/sites-available/naa.conf}"
CA="${CA:-/etc/ssl/naa/cloudflare-origin-pull-ca.pem}"
BACKUP="${BACKUP:-/etc/nginx/naa.conf.before-origin-pulls}"
CA_URL=https://developers.cloudflare.com/ssl/static/authenticated_origin_pull_ca.pem

grep -q cloudflare-origin-pull "$CONF" && { echo "Already applied. Nothing changed."; exit 0; }
grep -q 'ssl_protocols TLSv1.2 TLSv1.3;' "$CONF" || { echo "Site file looks different than expected. Nothing changed." >&2; exit 1; }
grep -q 'if ($http_x_forwarded_proto = http)' "$CONF" || { echo "Site file looks different than expected. Nothing changed." >&2; exit 1; }

# Cloudflare's public certificate, checked before use.
TMP="$(mktemp)"
curl -sSf "$CA_URL" -o "$TMP"
openssl x509 -in "$TMP" -noout -subject | grep -qi cloudflare || openssl x509 -in "$TMP" -noout -subject | grep -qi origin-pull \
    || { echo "That is not Cloudflare's certificate. Nothing changed." >&2; exit 1; }
openssl x509 -in "$TMP" -noout -checkend 0 > /dev/null || { echo "The certificate has expired. Nothing changed." >&2; exit 1; }
install -m 644 "$TMP" "$CA"
rm -f "$TMP"

code() { curl -s -m 15 -o /dev/null -w '%{http_code}' "$@" || true; }
OTHER_BEFORE="$(code -k https://127.0.0.1/)"   # the server's default site (not NAA) must not change

cp -p "$CONF" "$BACKUP"
undo() {
    cp -p "$BACKUP" "$CONF"
    nginx -t > /dev/null 2>&1 && systemctl reload nginx
    echo "Put back as before. $1" >&2
    exit 1
}

sed -i "s|^\(    \)ssl_protocols TLSv1.2 TLSv1.3;|&\n    # Cloudflare proves who it is with this certificate (Authenticated Origin Pulls).\n    ssl_client_certificate $CA;\n    ssl_verify_client optional;|" "$CONF"
sed -i '/if ($http_x_forwarded_proto = http)/a\    # Anything not coming through Cloudflare is sent to HTTPS, then refused.\n    if ($https = "")                              { return 301 https://naacanada.org$request_uri; }\n    if ($ssl_client_verify != SUCCESS)            { return 403; }' "$CONF"

nginx -t > /dev/null 2>&1 || undo "The new settings did not pass the check."
systemctl reload nginx
sleep 3

for i in 1 2 3; do
    VIA="$(code "https://naacanada.org/smash-open-register.php?check=$i$RANDOM")"
    [ "$VIA" = 200 ] || undo "Through Cloudflare the site answered $VIA. Is Authenticated Origin Pulls on?"
done
DIRECT="$(code -k --resolve naacanada.org:443:127.0.0.1 https://naacanada.org/smash-open-register.php)"
[ "$DIRECT" = 403 ] || [ "$DIRECT" = 400 ] || undo "A direct visit was not refused (it answered $DIRECT)."
OTHER_AFTER="$(code -k https://127.0.0.1/)"
[ "$OTHER_AFTER" = "$OTHER_BEFORE" ] || undo "The other site on this server changed from $OTHER_BEFORE to $OTHER_AFTER."

echo "Done. Through Cloudflare: 200. Direct: $DIRECT. Other site unchanged ($OTHER_AFTER)."
