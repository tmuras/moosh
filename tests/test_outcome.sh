#!/usr/bin/env bash
#
# Integration tests for outcome:*
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_outcome.sh
#

source "$(dirname "$0")/common.sh"
bash "$(dirname "$0")/clear.sh" || exit 1

BRANCH=$(grep -oP "^\\\$branch\s*=\s*'\K\d+" "$MOODLE_PATH/version.php")

if [ "$BRANCH" -lt 503 ]; then
    echo "SKIP: these commands require Moodle 5.3, found $BRANCH"
    run_moosh outcome:list -p "$MOODLE_PATH"; RC=$?
    assert_exit_code "Refused on an older Moodle" 1 "$RC"
    print_summary
    exit 0
fi

TMP=$(mktemp -d)
run_moosh config:set -p "$MOODLE_PATH" enableoutcomes 1 --run
run_moosh activity:create -p "$MOODLE_PATH" --run assign 2 --name="Essay"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT cm.id FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module JOIN {assign} a ON a.id = cm.instance WHERE m.name = 'assign' AND a.name = 'Essay'" -o csv
CMID=$(echo "$OUT" | tail -1)
run_moosh sql:run -p "$MOODLE_PATH" "SELECT MIN(id) AS id FROM {scale} WHERE courseid = 0" -o csv
SCALE=$(echo "$OUT" | tail -1)

echo "--- Test: create ---"
run_moosh outcome:create -p "$MOODLE_PATH" LO1 "First outcome"
assert_output_contains "Dry run notice" "Dry run" "$OUT"
run_moosh outcome:create -p "$MOODLE_PATH" LO1 "First outcome" --run
LO1=$(grep -oP 'ID=\K\d+' <<< "$OUT")
run_moosh outcome:create -p "$MOODLE_PATH" LO2 "Second outcome" --courseid=2 --scaleid="$SCALE" --run
LO2=$(grep -oP 'ID=\K\d+' <<< "$OUT")
run_moosh outcome:create -p "$MOODLE_PATH" LO3 "Other course" --courseid=3 --run
LO3=$(grep -oP 'ID=\K\d+' <<< "$OUT")
run_moosh outcome:create -p "$MOODLE_PATH" LO1 "Duplicate" --run; RC=$?
assert_exit_code "Duplicate short name" 1 "$RC"
run_moosh outcome:create -p "$MOODLE_PATH" LO4 "Bad" --scaleid=9999 --run; RC=$?
assert_exit_code "Unknown scale" 1 "$RC"
run_moosh outcome:list -p "$MOODLE_PATH" -o csv
assert_output_contains "Site outcome" "$LO1,LO1,\"First outcome\",site,,0" "$OUT"
assert_output_contains "Course outcome" "$LO2,LO2,\"Second outcome\"" "$OUT"

echo "--- Test: map ---"
run_moosh outcome:map -p "$MOODLE_PATH" "$CMID" "$LO1" "$LO2"
assert_output_contains "Dry run notice" "Dry run" "$OUT"
run_moosh outcome:map -p "$MOODLE_PATH" "$CMID" "$LO1" "$LO2" --run; RC=$?
assert_exit_code "Mapped" 0 "$RC"
assert_output_not_contains "No PHP notices" "Warning" "$OUT"
run_moosh outcome:list -p "$MOODLE_PATH" --cmid="$CMID" -i
assert_output_contains "Both are mapped" "$LO1 $LO2" "$OUT"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT itemnumber, scaleid FROM {grade_items} WHERE outcomeid = $LO2" -o csv
assert_output_contains "Grade item is created for the outcome with a scale" "1000,$SCALE" "$OUT"
run_moosh outcome:map -p "$MOODLE_PATH" "$CMID" "$LO1" --run
assert_output_contains "Already mapped" "already mapped" "$OUT"
run_moosh outcome:map -p "$MOODLE_PATH" "$CMID" "$LO3" --run; RC=$?
assert_exit_code "Outcome of another course" 1 "$RC"

echo "--- Test: unmap ---"
run_moosh outcome:map -p "$MOODLE_PATH" "$CMID" "$LO1" "$LO2" --unmap --run
run_moosh outcome:list -p "$MOODLE_PATH" --cmid="$CMID" -i
assert_exit_code "Nothing is mapped" 0 "$(grep -c '[0-9]' <<< "$OUT")"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT COUNT(1) AS n FROM {grade_items} WHERE outcomeid = $LO2" -o csv
assert_output_contains "Grade item is deleted" "0" "$(echo "$OUT" | tail -1)"

echo "--- Test: import ---"
cat > "$TMP/outcomes.csv" <<'CSV'
outcome_name;outcome_shortname;outcome_description;scale_name;scale_items;scale_description
"Participation";P1;"Takes part";"Participation scale";"Little, Enough, Great";"About participation"
"Teamwork";P2;;"Participation scale";"Little,Enough,Great";
"Without a scale";P3;;;;
"Existing";LO1;;;;
CSV
run_moosh outcome:import -p "$MOODLE_PATH" "$TMP/outcomes.csv"
assert_output_contains "Dry run" "Outcomes to create: 3, skipped: 1." "$OUT"
run_moosh outcome:import -p "$MOODLE_PATH" "$TMP/outcomes.csv" --run
assert_output_contains "Imported" "Outcomes created: 3, skipped: 1." "$OUT"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT COUNT(1) AS n FROM {scale} WHERE name = 'Participation scale'" -o csv
assert_output_contains "Scale is created once" "1" "$(echo "$OUT" | tail -1)"
printf 'outcome_name;outcome_shortname\nGood;G1\nNo short name;\n' > "$TMP/bad.csv"
run_moosh outcome:import -p "$MOODLE_PATH" "$TMP/bad.csv" --run; RC=$?
assert_exit_code "Invalid row" 1 "$RC"
run_moosh outcome:list -p "$MOODLE_PATH" -o csv
assert_output_not_contains "Nothing is imported from an invalid file" "G1" "$OUT"
rm -rf "$TMP"

print_summary
