#!/bin/bash
# Add an authenticator app to the dashboard administrator's sign-in. Run with sudo on the server.
# The key is shown only in your terminal. Nothing is saved until a code from the app checks out.
set -euo pipefail
PRIVATE="${PRIVATE:-/var/www/naa/private}"
LIB="${LIB:-/var/www/naa/site/smash-open-dash-lib.php}"
[ -f "$PRIVATE/dashboard-admins.json" ] || { echo "No administrator is set up. Nothing changed." >&2; exit 1; }
grep -q smash_totp_step "$LIB" || { echo "The website does not support this yet. Nothing changed." >&2; exit 1; }

PHONE="$(tr -cd '0-9,' < "$PRIVATE/dashboard-admins.json" | cut -d, -f1)"
[ "${#PHONE}" = 10 ] || { echo "Could not read the administrator's number. Nothing changed." >&2; exit 1; }
KEY="$(php -r '$a = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567"; for ($i = 0; $i < 32; $i++) echo $a[random_int(0, 31)];')"

echo
echo "Administrator: number ending ${PHONE: -4}"
echo "In your authenticator app choose + then 'Enter a setup key':"
echo "    Account name : Smash Open dashboard"
echo "    Key          : $(printf '%s' "$KEY" | sed 's/..../& /g')"
echo "    Type of key  : Time based"
echo "Do not screenshot or share the key."
echo
read -rp "Now type the 6-digit code the app shows: " CODE
CODE="$(printf '%s' "$CODE" | tr -cd '0-9')"
printf '%s %s' "$KEY" "$CODE" | php -r 'require $argv[1]; [$k, $c] = explode(" ", stream_get_contents(STDIN)) + [1 => ""]; exit(smash_totp_step($k, $c, time()) === null ? 1 : 0);' -- "$LIB" \
    || { echo "That code did not match. Nothing changed. Run this again for a new key." >&2; exit 1; }

NEW="$(mktemp "$PRIVATE/dashboard-totp.XXXXXX")"
trap 'rm -f "$NEW"' EXIT
printf '{"%s":"%s"}\n' "$PHONE" "$KEY" > "$NEW"
chown --reference="$PRIVATE/dashboard-admins.json" "$NEW"
chmod --reference="$PRIVATE/dashboard-admins.json" "$NEW"
mv "$NEW" "$PRIVATE/dashboard-totp.json"
echo "Saved. From now on sign in with your number, PIN and the code from the app."
