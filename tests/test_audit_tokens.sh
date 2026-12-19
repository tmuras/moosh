#!/usr/bin/env bash
#
# Integration test for moosh2 audit:tokens
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_audit_tokens.sh
#

source "$(dirname "$0")/common.sh"
bash "$(dirname "$0")/clear.sh" || exit 1

BRANCH=$(grep -oP "^\\\$branch\s*=\s*'\K\d+" "$MOODLE_PATH/version.php")

if [ "$BRANCH" -lt 503 ]; then
    echo "SKIP: this command requires Moodle 5.3, found $BRANCH"
    run_moosh audit:tokens -p "$MOODLE_PATH"; RC=$?
    assert_exit_code "Refused on an older Moodle" 1 "$RC"
    print_summary
    exit 0
fi

# Adds a web service token: name, username, age in days, validuntil, last access.
add_token() {
    run_moosh php:eval -p "$MOODLE_PATH" "\$DB->insert_record('external_tokens', (object) [
        'token' => md5('$1'), 'name' => '$1', 'tokentype' => 0,
        'userid' => \$DB->get_field('user', 'id', ['username' => '$2'], MUST_EXIST),
        'externalserviceid' => \$DB->get_field('external_services', 'id', ['shortname' => 'moodle_mobile_app'], MUST_EXIST),
        'contextid' => 1, 'creatorid' => 2, 'timecreated' => time() - $3 * 86400,
        'validuntil' => $4, 'lastaccess' => $5])"
}

add_token "admin-old" admin 400 0 null
add_token "student-fresh" student01 1 "time() + 86400" "time()"
add_token "student-expired" student01 30 "time() - 86400" null

echo "--- Test: warnings ---"
run_moosh audit:tokens -p "$MOODLE_PATH" --type=ws -o csv; RC=$?
assert_exit_code "Succeeds without --fail-on-issues" 0 "$RC"
ADMIN_ROW=$(grep "admin-old" <<< "$OUT")
assert_output_contains "All warnings of an old admin token" "ADMIN OLD NEVER_USED NO_EXPIRY NO_IP_LIMIT" "$ADMIN_ROW"
STUDENT_ROW=$(grep "student-fresh" <<< "$OUT")
assert_output_not_contains "Student is not an admin" "ADMIN" "$STUDENT_ROW"
assert_output_not_contains "Fresh token is not old" "OLD" "$STUDENT_ROW"
assert_output_not_contains "Expired token is hidden" "student-expired" "$OUT"
assert_output_not_contains "Token value is not printed" "$(printf 'admin-old' | md5sum | cut -d' ' -f1)" "$OUT"

echo "--- Test: options ---"
run_moosh audit:tokens -p "$MOODLE_PATH" --type=ws --all -o csv
assert_output_contains "Expired token with --all" "EXPIRED" "$OUT"
run_moosh audit:tokens -p "$MOODLE_PATH" --type=ws --issues-only -o csv
assert_output_contains "Token with warnings" "admin-old" "$OUT"
assert_output_not_contains "Token without warnings" "student-fresh" "$OUT"
run_moosh audit:tokens -p "$MOODLE_PATH" --type=ws --max-age=1000 -o csv
ADMIN_ROW=$(grep "admin-old" <<< "$OUT")
assert_output_not_contains "Higher age limit" "OLD " "$ADMIN_ROW"
run_moosh audit:tokens -p "$MOODLE_PATH" --type=ws -o json
assert_output_contains "JSON output" '"warnings"' "$OUT"
run_moosh audit:tokens -p "$MOODLE_PATH"
assert_output_contains "Table output" "admin-old" "$OUT"

echo "--- Test: --fail-on-issues ---"
run_moosh audit:tokens -p "$MOODLE_PATH" --type=ws --fail-on-issues; RC=$?
assert_exit_code "Fails when there are warnings" 1 "$RC"
run_moosh audit:tokens -p "$MOODLE_PATH" --type=rest --fail-on-issues; RC=$?
assert_exit_code "Succeeds without warnings" 0 "$RC"

echo "--- Test: REST tokens ---"
run_moosh apitoken:create -p "$MOODLE_PATH" "rest-student" --username=student01 --scope=core_user:user:read:self --expires="+30 days" --run
run_moosh audit:tokens -p "$MOODLE_PATH" --type=rest -o csv
assert_output_contains "Unused REST token" "NEVER_USED" "$(grep "rest-student" <<< "$OUT")"

echo "--- Test: private keys ---"
run_moosh php:eval -p "$MOODLE_PATH" "create_user_key('rss', 2); create_user_key('rss', \$DB->get_field('user', 'id', ['username' => 'student01']))"
run_moosh audit:tokens -p "$MOODLE_PATH" --type=key -o csv
assert_output_contains "Admin key is listed" "key," "$OUT"
assert_output_not_contains "Student key is only counted" "student01" "$OUT"
assert_output_contains "Count of unlisted keys" "Private keys of non-administrators not listed" "$OUT"
run_moosh audit:tokens -p "$MOODLE_PATH" --type=key --all -o csv
assert_output_contains "Student key with --all" "student01" "$OUT"

echo "--- Test: validation and help ---"
run_moosh audit:tokens -p "$MOODLE_PATH" --type=nope; RC=$?
assert_exit_code "Unknown type" 1 "$RC"
run_moosh audit:tokens -p "$MOODLE_PATH" --max-age=abc; RC=$?
assert_exit_code "Invalid age" 1 "$RC"
run_moosh audit:tokens -p "$MOODLE_PATH" --help
assert_output_contains "Help lists the option" "--fail-on-issues" "$OUT"

bash "$(dirname "$0")/clear.sh" || exit 1
print_summary
