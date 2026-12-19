#!/usr/bin/env bash
#
# Integration test for moosh2 audit:xss
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_audit_xss.sh
#

source "$(dirname "$0")/common.sh"
bash "$(dirname "$0")/clear.sh" || exit 1

add_comment() {
    run_moosh php:eval -p "$MOODLE_PATH" "\$DB->insert_record('comments', (object) [
        'contextid' => 1, 'component' => 'test', 'commentarea' => '$1', 'itemid' => 1,
        'content' => '$2', 'format' => 1, 'userid' => 2, 'timecreated' => time()])"
}

add_comment xss1 '<script>alert(1)</script>'
add_comment xss2 '<img src=x onerror=alert(2)>'
add_comment xss3 '<a href="JaVa&#115;cript:alert(3)">x</a>'
add_comment safe '<a href="https://example.com/?season=1">onclick= is just text</a>'

echo "--- Test: findings ---"
run_moosh audit:xss -p "$MOODLE_PATH" --tables=comments -o csv; RC=$?
assert_exit_code "Succeeds without --fail-on-issues" 0 "$RC"
assert_output_contains "Script tag" "script-tag" "$OUT"
assert_output_contains "Event handler" "event-handler" "$OUT"
assert_output_contains "Encoded javascript link" "script-url" "$OUT"
assert_output_not_contains "Harmless content" "example.com" "$OUT"
assert_output_contains "Number of matches" "Matches: 3" "$OUT"

echo "--- Test: whole database and formats ---"
run_moosh audit:xss -p "$MOODLE_PATH"
assert_output_contains "Table output" "script-tag" "$OUT"
assert_output_not_contains "All tables are searched" "Could not search" "$OUT"
run_moosh audit:xss -p "$MOODLE_PATH" --tables=comments -o json
assert_output_contains "JSON output" '"finding"' "$OUT"

echo "--- Test: options ---"
run_moosh audit:xss -p "$MOODLE_PATH" --tables=comments --limit=1
assert_output_contains "Limit" "only the first 1 matches" "$OUT"
run_moosh audit:xss -p "$MOODLE_PATH" --tables=comments --fail-on-issues; RC=$?
assert_exit_code "Fails when something is found" 1 "$RC"
run_moosh audit:xss -p "$MOODLE_PATH" --tables=user_preferences --fail-on-issues; RC=$?
assert_exit_code "Succeeds when nothing is found" 0 "$RC"
run_moosh audit:xss -p "$MOODLE_PATH" --tables=nope; RC=$?
assert_exit_code "Unknown table" 1 "$RC"
run_moosh audit:xss -p "$MOODLE_PATH" --help
assert_output_contains "Help lists the option" "--fail-on-issues" "$OUT"

bash "$(dirname "$0")/clear.sh" || exit 1
print_summary
