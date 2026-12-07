#!/bin/bash
# Save the Smash Open Stripe keys into the NAA private config. Run with sudo on the server.
# Keys are typed hidden and are never printed or passed on a command line.
set -euo pipefail
CONFIG="${CONFIG:-/var/www/naa/private/naa_config.php}"
[ -f "$CONFIG" ] || { echo "Config not found: $CONFIG" >&2; exit 1; }

read -rsp "Stripe secret key (sk_live_... or sk_test_...), then Enter: " KEY; echo
[[ "$KEY" =~ ^(sk|rk)_(live|test)_[A-Za-z0-9]+$ ]] || { echo "That is not a Stripe secret key. Nothing changed." >&2; exit 1; }
read -rsp "Webhook signing secret (whsec_...), then Enter: " HOOK; echo
[[ "$HOOK" =~ ^whsec_[A-Za-z0-9]+$ ]] || { echo "That is not a webhook signing secret. Nothing changed." >&2; exit 1; }

# Build the new file next to the old one, check it, then write it back (keeps owner and permissions).
NEW="$(mktemp "$CONFIG.XXXXXX")"
trap 'rm -f "$NEW"' EXIT
grep -v -e "SMASH_STRIPE_" -e '^[[:space:]]*?>[[:space:]]*$' "$CONFIG" > "$NEW"
printf "\ndefine('SMASH_STRIPE_SECRET_KEY', '%s');\ndefine('SMASH_STRIPE_WEBHOOK_SECRET', '%s');\n" "$KEY" "$HOOK" >> "$NEW"
php -l "$NEW" > /dev/null || { echo "The new config did not pass a syntax check. Nothing changed." >&2; exit 1; }
cat "$NEW" > "$CONFIG"

MODE=live; [[ "$KEY" == *_test_* ]] && MODE=TEST
echo "Saved. Card payments will use $MODE mode."
