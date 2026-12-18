#!/usr/bin/env bash
#
# Integration tests for apitoken:* and webservice:call --rest
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_apitoken.sh
#

source "$(dirname "$0")/common.sh"
bash "$(dirname "$0")/clear.sh" || exit 1

BRANCH=$(grep -oP "^\\\$branch\s*=\s*'\K\d+" "$MOODLE_PATH/version.php")

if [ "$BRANCH" -lt 503 ]; then
    echo "SKIP: these commands require Moodle 5.3, found $BRANCH"
    run_moosh apitoken:list -p "$MOODLE_PATH"; RC=$?
    assert_exit_code "Refused on an older Moodle" 1 "$RC"
    print_summary
    exit 0
fi

SCOPE="core_user:user:read:self"

echo "--- Test: scopes ---"
run_moosh apitoken:scope-list -p "$MOODLE_PATH" -o csv
assert_output_contains "Scope is listed" "$SCOPE" "$OUT"

echo "--- Test: create ---"
run_moosh apitoken:create -p "$MOODLE_PATH" "Dry" --scope=$SCOPE
assert_output_contains "Dry run notice" "Dry run" "$OUT"
run_moosh apitoken:list -p "$MOODLE_PATH" --all -i
assert_exit_code "Dry run creates nothing" 0 "$(grep -c '[0-9]' <<< "$OUT")"

run_moosh apitoken:create -p "$MOODLE_PATH" "Student token" --username=student01 --scope=$SCOPE --expires="+30 days" --run -o csv
TOKEN=$(echo "$OUT" | tail -1 | cut -d, -f1)
ID=$(echo "$OUT" | tail -1 | cut -d, -f2)
assert_output_contains "Token has the right prefix" "pat_" "$TOKEN"
assert_output_not_contains "No PHP notices" "Debugging" "$OUT"
run_moosh apitoken:list -p "$MOODLE_PATH" --username=student01 -o csv
assert_output_contains "Reported ID is the ID of the token" "$ID,\"Student token\",student01,active,$SCOPE" "$OUT"

echo "--- Test: validation ---"
run_moosh apitoken:create -p "$MOODLE_PATH" "Bad" --scope=no:such:scope --run; RC=$?
assert_exit_code "Unknown scope is refused" 1 "$RC"
run_moosh apitoken:create -p "$MOODLE_PATH" "Bad" --run; RC=$?
assert_exit_code "Scope is required" 1 "$RC"
run_moosh apitoken:create -p "$MOODLE_PATH" "Bad" --scope=$SCOPE --expires="+2 years" --run; RC=$?
assert_exit_code "More than a year is refused" 1 "$RC"
run_moosh apitoken:create -p "$MOODLE_PATH" "Bad" --scope=$SCOPE --expires="yesterday" --run; RC=$?
assert_exit_code "Past expiry is refused" 1 "$RC"
run_moosh apitoken:create -p "$MOODLE_PATH" "Bad" --scope=$SCOPE --username=nobody --run; RC=$?
assert_exit_code "Unknown user is refused" 1 "$RC"

echo "--- Test: webservice:call --rest ---"
WWWROOT=$(grep -oP "\\\$CFG->wwwroot\s*=\s*['\"]\K[^'\"]+" "$MOODLE_DIR/config.php")
if curl -s -o /dev/null --max-time 10 "$WWWROOT/login/index.php"; then
    run_moosh webservice:call -p "$MOODLE_PATH" --rest user/current/preferences --token="$TOKEN"; RC=$?
    assert_exit_code "Valid token is accepted" 0 "$RC"
    assert_output_contains "Returns preferences" '"_lastloaded"' "$OUT"
    run_moosh webservice:call -p "$MOODLE_PATH" --rest user/current/preferences --token="pat_wrong"; RC=$?
    assert_exit_code "Wrong token is refused" 1 "$RC"
else
    echo "SKIP: $WWWROOT is not reachable"
fi
run_moosh webservice:call -p "$MOODLE_PATH" --rest user/current/preferences --method=BREW; RC=$?
assert_exit_code "Invalid method" 1 "$RC"
run_moosh webservice:call -p "$MOODLE_PATH" --rest user/current/preferences --data='{bad'; RC=$?
assert_exit_code "Invalid JSON" 1 "$RC"

echo "--- Test: revoke ---"
run_moosh apitoken:revoke -p "$MOODLE_PATH" "$ID"
assert_output_contains "Dry run notice" "Dry run" "$OUT"
run_moosh apitoken:revoke -p "$MOODLE_PATH" "$ID" --run
assert_output_contains "Revoked" "Revoked API token" "$OUT"
run_moosh apitoken:list -p "$MOODLE_PATH" -o csv
assert_output_not_contains "Revoked token is hidden" "Student token" "$OUT"
run_moosh apitoken:list -p "$MOODLE_PATH" --all -o csv
assert_output_contains "Revoked token is shown with --all" "revoked" "$OUT"
run_moosh apitoken:revoke -p "$MOODLE_PATH" "$ID" --delete --run
run_moosh apitoken:list -p "$MOODLE_PATH" --all -o csv
assert_output_not_contains "Deleted token is gone" "Student token" "$OUT"
run_moosh apitoken:revoke -p "$MOODLE_PATH" 9999 --run; RC=$?
assert_exit_code "Unknown token" 1 "$RC"

print_summary
