#!/bin/bash
# Set who can open the Smash Open dashboard. Run with sudo on the server.
# PINs are typed hidden, stored only as one-way hashes, and never printed or passed on a command line.
set -euo pipefail
CONFIG="${CONFIG:-/var/www/naa/private/naa_config.php}"
[ -f "$CONFIG" ] || { echo "Config not found: $CONFIG" >&2; exit 1; }

# Reads digits only, showing one * for each, so you can see the keys are being received.
ask_pin() {
    local ch
    PIN=""
    printf '%s' "$1"
    while IFS= read -rsn1 ch; do
        case "$ch" in
            '' | $'\r') break ;;
            $'\x7f' | $'\b') [ -n "$PIN" ] && { PIN="${PIN%?}"; printf '\b \b'; } ;;
            [0-9]) PIN="$PIN$ch"; printf '*' ;;
        esac
    done
    echo
}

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
    CURRENT="$(php -r 'require $argv[1]; echo defined("SMASH_DASHBOARD_PIN_LENGTH") && SMASH_DASHBOARD_PIN_LENGTH === 6 ? (SMASH_DASHBOARD_USERS[$argv[2]] ?? "") : "";' -- "$CONFIG" "$PHONE")"
    HINT=""; [ -n "$CURRENT" ] && HINT=" (or just Enter to keep the current one)"
    TRIES=0
    while :; do
        TRIES=$((TRIES + 1))
        [ "$TRIES" -le 5 ] || { echo "Too many tries. Nothing changed." >&2; exit 1; }
        ask_pin "$WHO - type a new 6-digit PIN$HINT: "
        [ -z "$PIN" ] && [ -n "$CURRENT" ] && break
        if [ "${#PIN}" != 6 ]; then echo "  That was ${#PIN} digits. It needs exactly 6. Try again."; continue; fi
        case "$PIN" in 000000|111111|222222|333333|444444|555555|666666|777777|888888|999999|123456|654321|123123|121212)
            echo "  That PIN is too easy to guess. Try another."; continue ;;
        esac
        FIRST="$PIN"
        ask_pin "$WHO - type the same PIN again: "
        [ "$PIN" = "$FIRST" ] && break
        echo "  The two did not match. Try again."
    done
    if [ -z "$PIN" ]; then
        USERS="$USERS'$PHONE' => '$CURRENT', "
        NAMES="$NAMES${NAMES:+,}\"$PHONE\":\"$(printf '%s' "$WHO" | tr -cd 'A-Za-z0-9 .()-')\""
        continue
    fi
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
printf "\ndefine('SMASH_DASHBOARD_USERS', [%s]);\ndefine('SMASH_DASHBOARD_SECRET', '%s');\ndefine('SMASH_DASHBOARD_PIN_LENGTH', 6);\n" "$USERS" "$SECRET" >> "$NEW"
php -l "$NEW" > /dev/null || { echo "The new config did not pass a syntax check. Nothing changed." >&2; exit 1; }
cat "$NEW" > "$CONFIG"
# Names for the greeting, readable by the website like the config beside it.
printf '{%s}\n' "$NAMES" > "$(dirname "$CONFIG")/dashboard-names.json"
chown --reference="$CONFIG" "$(dirname "$CONFIG")/dashboard-names.json"
chmod --reference="$CONFIG" "$(dirname "$CONFIG")/dashboard-names.json"
echo "Saved. Sign in at https://naacanada.org/smash-open-dashboard.php"
