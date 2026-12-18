#!/usr/bin/env bash
#
# Integration tests for oauthclient:*
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_oauthclient.sh
#

source "$(dirname "$0")/common.sh"
bash "$(dirname "$0")/clear.sh" || exit 1

BRANCH=$(grep -oP "^\\\$branch\s*=\s*'\K\d+" "$MOODLE_PATH/version.php")

if [ "$BRANCH" -lt 503 ]; then
    echo "SKIP: these commands require Moodle 5.3, found $BRANCH"
    run_moosh oauthclient:list -p "$MOODLE_PATH"; RC=$?
    assert_exit_code "Refused on an older Moodle" 1 "$RC"
    print_summary
    exit 0
fi

SCOPE="core_user:user:read:self"

echo "--- Test: create ---"
run_moosh oauthclient:create -p "$MOODLE_PATH" "App" --redirect-uri=https://app.example.com/cb --scope=$SCOPE
assert_output_contains "Dry run notice" "Dry run" "$OUT"
run_moosh oauthclient:create -p "$MOODLE_PATH" "App" --redirect-uri=https://app.example.com/cb --scope=$SCOPE --run -o csv; RC=$?
assert_exit_code "Created" 0 "$RC"
ID=$(echo "$OUT" | tail -1 | cut -d, -f1)
CLIENT=$(echo "$OUT" | tail -1 | cut -d, -f3)
SECRET=$(echo "$OUT" | tail -1 | cut -d, -f4)
assert_output_not_empty "Secret is returned" "$SECRET"
run_moosh oauthclient:create -p "$MOODLE_PATH" "Mobile" --public --redirect-uri=https://app.example.com/m --run -o csv
PUBLIC=$(echo "$OUT" | tail -1 | cut -d, -f1)
run_moosh oauthclient:list -p "$MOODLE_PATH" -o csv
assert_output_contains "Confidential client" "$ID,App,$CLIENT,active,confidential,yes" "$OUT"
assert_output_contains "Public client" "$PUBLIC,Mobile," "$OUT"
assert_output_contains "Redirect URI" "https://app.example.com/cb" "$OUT"

echo "--- Test: validation ---"
for ARGS in "--redirect-uri=http://app.example.com/cb" "--redirect-uri=https://a.example.com --scope=no:such" "--grant=nonsense" "" "--public --grant=client_credentials" "--public --no-pkce --redirect-uri=https://a.example.com"; do
    run_moosh oauthclient:create -p "$MOODLE_PATH" "Bad" $ARGS --run; RC=$?
    assert_exit_code "Refused: $ARGS" 1 "$RC"
done

echo "--- Test: secrets ---"
run_moosh oauthclient:secret-rotate -p "$MOODLE_PATH" "$CLIENT" --run -o oneline; RC=$?
assert_exit_code "Second secret, client given by identifier" 0 "$RC"
run_moosh oauthclient:secret-rotate -p "$MOODLE_PATH" "$ID" --run; RC=$?
assert_exit_code "Third secret is refused" 1 "$RC"
run_moosh oauthclient:secret-rotate -p "$MOODLE_PATH" "$ID" --revoke-old --run; RC=$?
assert_exit_code "Third secret with --revoke-old" 0 "$RC"
run_moosh oauthclient:secret-list -p "$MOODLE_PATH" "$ID" -o csv
assert_exit_code "One secret is active" 1 "$(grep -c active <<< "$OUT")"
SECRETID=$(echo "$OUT" | tail -1 | cut -d, -f1)
run_moosh oauthclient:secret-list -p "$MOODLE_PATH" "$ID" --all -o csv
assert_exit_code "Two secrets are revoked" 2 "$(grep -c revoked <<< "$OUT")"
run_moosh oauthclient:secret-revoke -p "$MOODLE_PATH" "$SECRETID" --run
assert_output_contains "Revoked" "Revoked secret ID=$SECRETID" "$OUT"
run_moosh oauthclient:secret-rotate -p "$MOODLE_PATH" "$PUBLIC" --run; RC=$?
assert_exit_code "Public client has no secrets" 1 "$RC"

echo "--- Test: mod ---"
run_moosh oauthclient:mod -p "$MOODLE_PATH" "$ID" --name=Renamed --pkce=0 --add-redirect-uri=https://new.example.com/cb --remove-redirect-uri=https://app.example.com/cb
assert_output_contains "Dry run notice" "Dry run" "$OUT"
run_moosh oauthclient:mod -p "$MOODLE_PATH" "$ID" --name=Renamed --pkce=0 --add-redirect-uri=https://new.example.com/cb --remove-redirect-uri=https://app.example.com/cb --run
run_moosh oauthclient:list -p "$MOODLE_PATH" -o csv
assert_output_contains "Name and PKCE are changed" "$ID,Renamed,$CLIENT,active,confidential,no" "$OUT"
assert_output_contains "URI added" "https://new.example.com/cb" "$OUT"
assert_output_not_contains "URI removed" "https://app.example.com/cb" "$OUT"
assert_output_contains "Scopes are kept" "$SCOPE" "$OUT"
run_moosh oauthclient:mod -p "$MOODLE_PATH" "$ID" --run; RC=$?
assert_exit_code "Nothing to change" 1 "$RC"
run_moosh oauthclient:mod -p "$MOODLE_PATH" "$ID" --disable --run
run_moosh oauthclient:list -p "$MOODLE_PATH" -o csv
assert_output_contains "Disabled" "$CLIENT,disabled" "$OUT"
run_moosh oauthclient:mod -p "$MOODLE_PATH" "$ID" --enable --run
run_moosh oauthclient:list -p "$MOODLE_PATH" -o csv
assert_output_contains "Enabled" "$CLIENT,active" "$OUT"

echo "--- Test: delete ---"
run_moosh oauthclient:delete -p "$MOODLE_PATH" "$ID" --run; RC=$?
assert_exit_code "Active client is not deleted" 1 "$RC"
run_moosh oauthclient:delete -p "$MOODLE_PATH" "$ID" "$PUBLIC" --force --run; RC=$?
assert_exit_code "Deleted with --force" 0 "$RC"
run_moosh oauthclient:list -p "$MOODLE_PATH" -i
assert_exit_code "No clients are left" 0 "$(grep -c '[0-9]' <<< "$OUT")"

print_summary
