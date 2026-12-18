#!/usr/bin/env bash
#
# Integration tests for gradebook:freeze-list, gradebook:unfreeze and moodle:preupgrade-check
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_gradebook_freeze.sh
#

source "$(dirname "$0")/common.sh"
bash "$(dirname "$0")/clear.sh" || exit 1

BRANCH=$(grep -oP "^\\\$branch\s*=\s*'\K\d+" "$MOODLE_PATH/version.php")

echo "--- Test: freeze-list ---"
run_moosh gradebook:freeze-list -p "$MOODLE_PATH" -i
assert_exit_code "Nothing is frozen" 0 "$(grep -c '[0-9]' <<< "$OUT")"
run_moosh config:set -p "$MOODLE_PATH" gradebook_calculations_freeze_2 20160518 --run
run_moosh config:set -p "$MOODLE_PATH" gradebook_calculations_freeze_3 20160518 --run
run_moosh config:set -p "$MOODLE_PATH" gradebook_calculations_freeze_99999 20160518 --run
run_moosh gradebook:freeze-list -p "$MOODLE_PATH" -i
assert_output_contains "Frozen courses, without a deleted one" "2 3" "$OUT"
assert_output_not_contains "Deleted course" "99999" "$OUT"

echo "--- Test: unfreeze ---"
run_moosh gradebook:unfreeze -p "$MOODLE_PATH" 2
assert_output_contains "Dry run notice" "Dry run" "$OUT"
run_moosh gradebook:unfreeze -p "$MOODLE_PATH" 4 --run; RC=$?
assert_exit_code "Course is not frozen" 1 "$RC"
run_moosh gradebook:unfreeze -p "$MOODLE_PATH" --run; RC=$?
assert_exit_code "No courses given" 1 "$RC"
run_moosh gradebook:unfreeze -p "$MOODLE_PATH" 2 --run; RC=$?
assert_exit_code "Unfrozen" 0 "$RC"
assert_output_contains "Reports changed grades" "grades changed:" "$OUT"
assert_output_not_contains "No PHP notices" "Warning" "$OUT"
run_moosh gradebook:freeze-list -p "$MOODLE_PATH" -i
assert_output_contains "The other course is still frozen" "3" "$OUT"
assert_output_not_contains "Course 2 is not frozen" "2" "$OUT"
run_moosh gradebook:unfreeze -p "$MOODLE_PATH" --all --run
assert_output_contains "The other course is unfrozen" "(ID=3)" "$OUT"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT COUNT(1) AS n FROM {grade_items} WHERE needsupdate <> 0 AND courseid IN (2, 3)" -o csv
assert_output_contains "Courses are regraded" "0" "$(echo "$OUT" | tail -1)"

if [ "$BRANCH" -ge 503 ]; then
    echo "--- Test: penalised grade is repaired ---"
    # Moodle before 5.3 could deduct the penalty twice: the grade is 80, the penalty 10, but the raw grade was saved as 70.
    run_moosh activity:create -p "$MOODLE_PATH" --run assign 4 --name="Penalised"
    run_moosh sql:run -p "$MOODLE_PATH" "INSERT INTO {assign_grades} (assignment, userid, timecreated, timemodified, grader, grade, attemptnumber) SELECT id, 3, 1, 1, 2, 80, 0 FROM {assign} WHERE name = 'Penalised'" --run
    run_moosh sql:run -p "$MOODLE_PATH" "INSERT INTO {assign_submission} (assignment, userid, timecreated, timemodified, status, groupid, attemptnumber, latest) SELECT id, 3, 1, 1, 'submitted', 0, 0, 1 FROM {assign} WHERE name = 'Penalised'" --run
    run_moosh sql:run -p "$MOODLE_PATH" "INSERT INTO {grade_grades} (itemid, userid, rawgrade, rawgrademax, rawgrademin, finalgrade, deductedmark) SELECT id, 3, 70, 100, 0, 60, 10 FROM {grade_items} WHERE itemname = 'Penalised'" --run
    run_moosh config:set -p "$MOODLE_PATH" gradebook_calculations_freeze_4 20260808 --run
    run_moosh gradebook:freeze-list -p "$MOODLE_PATH" -o csv
    assert_output_contains "Penalised grades are counted" "20260808,1" "$OUT"
    run_moosh gradebook:unfreeze -p "$MOODLE_PATH" 4 --run
    # The grade of the activity and the course total.
    assert_output_contains "Changed grades are reported" "grades changed: 2" "$OUT"
    run_moosh sql:run -p "$MOODLE_PATH" "SELECT g.rawgrade, g.finalgrade FROM {grade_grades} g JOIN {grade_items} i ON i.id = g.itemid WHERE i.itemname = 'Penalised'" -o csv
    assert_output_contains "Grade is repaired" "80.00000,70.00000" "$OUT"
fi

echo "--- Test: preupgrade-check ---"
run_moosh moodle:preupgrade-check -p "$MOODLE_PATH" -o csv
assert_output_contains "PHP is checked" "PHP version" "$OUT"
assert_output_contains "Classic is not used" "\"Classic theme in use\",OK" "$OUT"
run_moosh sql:run -p "$MOODLE_PATH" "UPDATE {course} SET theme = 'classic' WHERE id = 2" --run
run_moosh moodle:preupgrade-check -p "$MOODLE_PATH" -o csv
assert_output_contains "Classic is used in a course" "\"Classic theme in use\",WARNING,\"courses: 1" "$OUT"
OUT=$($PHP -d max_input_vars=1000 $MOOSH moodle:preupgrade-check -p "$MOODLE_PATH" -o csv 2>&1); RC=$?
assert_output_contains "Low max_input_vars" "\"PHP max_input_vars\",FAIL" "$OUT"
assert_exit_code "Exit code on a failure" 1 "$RC"

print_summary
