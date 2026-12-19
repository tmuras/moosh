#!/usr/bin/env bash
#
# Integration test for moosh2 audit:data
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_audit_data.sh
#

source "$(dirname "$0")/common.sh"
bash "$(dirname "$0")/clear.sh" || exit 1

# Stores a file: component, filearea, file name, content.
add_file() {
    run_moosh php:eval -p "$MOODLE_PATH" "get_file_storage()->create_file_from_string([
        'contextid' => 1, 'component' => '$1', 'filearea' => '$2', 'itemid' => 0,
        'filepath' => '/', 'filename' => '$3', 'userid' => 2], '$4')"
}

NS='xmlns="http://www.w3.org/2000/svg"'
add_file core_test audit evil-script.svg "<svg $NS><script>alert(1)</script></svg>"
add_file mod_scorm content evil-onload.SVG "<svg $NS onload=\"alert(2)\"/>"
add_file core_test audit clean.svg "<svg $NS><rect width=\"1\" height=\"1\"/></svg>"

add_file mod_resource content evil-page.html "<html><body><img src=x alt=a\"b onerror=alert(3)></body></html>"
add_file user private private-page.htm "<p><script>alert(4)</script></p>"
add_file mod_resource content clean.html "<p><a href=\"https://example.com\">Link</a></p>"

echo "--- Test: findings ---"
run_moosh audit:data -p "$MOODLE_PATH" -o csv; RC=$?
assert_exit_code "Succeeds without --fail-on-issues" 0 "$RC"
assert_output_contains "Script element" "script-tag" "$(grep "evil-script" <<< "$OUT")"
assert_output_contains "SCORM file is served inline" "inline,event-handler" "$(grep "evil-onload" <<< "$OUT")"
assert_output_not_contains "Clean image" "clean.svg" "$OUT"
assert_output_contains "HTML of a resource is inline" "inline,event-handler" "$(grep "evil-page" <<< "$OUT")"
assert_output_contains "Private file is downloaded" "download,script-tag" "$(grep "private-page" <<< "$OUT")"
assert_output_not_contains "Clean page" "clean.html" "$OUT"

echo "--- Test: formats and options ---"
run_moosh audit:data -p "$MOODLE_PATH"
assert_output_contains "Table output" "evil-script.svg" "$OUT"
run_moosh audit:data -p "$MOODLE_PATH" --type=svg -o json
assert_output_contains "JSON output" '"finding"' "$OUT"
run_moosh audit:data -p "$MOODLE_PATH" --type=html -o csv
assert_output_not_contains "Only HTML files" "evil-script.svg" "$OUT"
run_moosh audit:data -p "$MOODLE_PATH" --fail-on-issues; RC=$?
assert_exit_code "Fails when something is found" 1 "$RC"
run_moosh audit:data -p "$MOODLE_PATH" --type=nope; RC=$?
assert_exit_code "Unknown type" 1 "$RC"
run_moosh audit:data -p "$MOODLE_PATH" --max-size=abc; RC=$?
assert_exit_code "Invalid size" 1 "$RC"
run_moosh audit:data -p "$MOODLE_PATH" --help
assert_output_contains "Help lists the option" "--fail-on-issues" "$OUT"

bash "$(dirname "$0")/clear.sh" || exit 1
print_summary
