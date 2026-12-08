#!/bin/bash
# Set who can open the Smash Open dashboard. Run with sudo on the server.
# PINs are typed hidden, stored only as one-way hashes, and never printed or passed on a command line.
set -euo pipefail
CONFIG="${CONFIG:-/var/www/naa/private/naa_config.php}"
[ -f "$CONFIG" ] || { echo "Config not found: $CONFIG" >&2; exit 1; }

# Numbers saved in the private folder (one "Name|number" per line) are used as they are, so only PINs are typed.
NUMBERS="${NUMBERS:-$(dirname "$CONFIG")/dashboard-numbers}"
PEOPLE=("You|" "Technical director|")
[ -f "$NUMBERS" ] && mapfile -t PEOPLE < <(tr -d '\015' < "$NUMBERS" | grep '|')

USERS=""
NAMES=""
for PERSON in "${PEOPLE[@]}"; do
    WHO="${PERSON%%|*}"
    PHONE="${PERSON#*|}"
    if [ -n "$PHONE" ]; then
        echo "$WHO: $PHONE"
    else
        read -rp "$WHO - 10-digit mobile number (Enter to skip): " PHONE
    fi
    PHONE="$(printf '%s' "$PHONE" | tr -cd '0-9')"
    [ -z "$PHONE" ] && continue
    [ "${#PHONE}" = 11 ] && PHONE="${PHONE#1}"
    [ "${#PHONE}" = 10 ] || { echo "That is not a 10-digit number. Nothing changed." >&2; exit 1; }
    read -rsp "$WHO - choose a 6-digit PIN: " PIN; echo
    [[ "$PIN" =~ ^[0-9]{6}$ ]] || { echo "The PIN must be 6 digits. Nothing changed." >&2; exit 1; }
    case "$PIN" in 000000|111111|222222|333333|444444|555555|666666|777777|888888|999999|123456|654321|123123|121212)
        echo "That PIN is too easy to guess. Nothing changed." >&2; exit 1 ;;
    esac
    read -rsp "$WHO - type the PIN again: " AGAIN; echo
    [ "$PIN" = "$AGAIN" ] || { echo "The PINs did not match. Nothing changed." >&2; exit 1; }
    HASH="$(printf '%s' "$PIN" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);')"
    USERS="$USERS'$PHONE' => '$HASH', "
    NAMES="$NAMES${NAMES:+,}\"$PHONE\":\"$(printf '%s' "$WHO" | tr -cd 'A-Za-z0-9 .()-')\""
done
[ -n "$USERS" ] || { echo "No one entered. Nothing changed." >&2; exit 1; }
SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"

# Build the new file next to the old one, check it, then write it back (keeps owner and permissions).
NEW="$(mktemp "$CONFIG.XXXXXX")"
trap 'rm -f "$NEW"' EXIT
grep -v -e "SMASH_DASHBOARD_" -e '^[[:space:]]*?>[[:space:]]*$' "$CONFIG" > "$NEW"
printf "\ndefine('SMASH_DASHBOARD_USERS', [%s]);\ndefine('SMASH_DASHBOARD_SECRET', '%s');\n" "$USERS" "$SECRET" >> "$NEW"
php -l "$NEW" > /dev/null || { echo "The new config did not pass a syntax check. Nothing changed." >&2; exit 1; }
cat "$NEW" > "$CONFIG"
# Names for the greeting, readable by the website like the config beside it.
printf '{%s}\n' "$NAMES" > "$(dirname "$CONFIG")/dashboard-names.json"
chown --reference="$CONFIG" "$(dirname "$CONFIG")/dashboard-names.json"
chmod --reference="$CONFIG" "$(dirname "$CONFIG")/dashboard-names.json"
echo "Saved. Sign in at https://naacanada.org/smash-open-dashboard.php"
