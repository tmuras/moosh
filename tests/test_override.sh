#!/usr/bin/env bash
#
# Integration tests for override:*
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_override.sh
#

source "$(dirname "$0")/common.sh"
bash "$(dirname "$0")/clear.sh" || exit 1

BRANCH=$(grep -oP "^\\\$branch\s*=\s*'\K\d+" "$MOODLE_PATH/version.php")

TMP=$(mktemp -d)
ids() { echo "$OUT" | tail -1 | grep -oP '\d+' | head -1; }

# Dates of the activities: opens 2027-01-01, due 2027-01-10, closes 2027-01-20.
OPEN=$($PHP -r "echo strtotime('2027-01-01 00:00');")
DUE=$($PHP -r "echo strtotime('2027-01-10 12:00');")
CLOSE=$($PHP -r "echo strtotime('2027-01-20 12:00');")
run_moosh activity:create -p "$MOODLE_PATH" --run assign 2 --name="Essay" -S allowsubmissionsfromdate=$OPEN -S duedate=$DUE -S cutoffdate=$CLOSE
run_moosh activity:create -p "$MOODLE_PATH" --run quiz 2 --name="Test quiz" -S timeopen=$OPEN -S timeclose=$CLOSE -S timelimit=600 -S attempts=1
run_moosh sql:run -p "$MOODLE_PATH" "SELECT cm.id FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module JOIN {assign} a ON a.id = cm.instance WHERE m.name = 'assign' AND a.name = 'Essay'" -o csv
ASSIGN=$(ids)
run_moosh sql:run -p "$MOODLE_PATH" "SELECT cm.id FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module JOIN {quiz} q ON q.id = cm.instance WHERE m.name = 'quiz' AND q.name = 'Test quiz'" -o csv
QUIZ=$(ids)
assert_output_not_empty "Assignment is created" "$ASSIGN"
assert_output_not_empty "Quiz is created" "$QUIZ"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT u.id, u.username FROM {user} u JOIN {user_enrolments} ue ON ue.userid = u.id JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = 2 AND u.username LIKE 'student%' ORDER BY u.id" -o csv
S1ID=$(echo "$OUT" | sed -n 2p | cut -d, -f1)
S1=$(echo "$OUT" | sed -n 2p | cut -d, -f2)
S2=$(echo "$OUT" | sed -n 3p | cut -d, -f2)
run_moosh group:create -p "$MOODLE_PATH" "Group A" 2 --run
run_moosh group:create -p "$MOODLE_PATH" "Group B" 2 --run
run_moosh sql:run -p "$MOODLE_PATH" "SELECT id, name FROM {groups} WHERE courseid = 2 AND name LIKE 'Group _' ORDER BY id" -o csv
GA=$(echo "$OUT" | grep "Group A" | cut -d, -f1)
GB=$(echo "$OUT" | grep "Group B" | cut -d, -f1)

echo "--- Test: create for an assignment ---"
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --username="$S1" --extend="+3 days" --reason="Illness"
assert_output_contains "Dry run notice" "Dry run" "$OUT"
assert_output_contains "Extended due date" "due=2027-01-13 12:00:00, close=2027-01-23 12:00:00" "$OUT"
run_moosh override:list -p "$MOODLE_PATH" "$ASSIGN" -i
assert_exit_code "Dry run creates nothing" 0 "$(grep -c '[0-9]' <<< "$OUT")"
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --username="$S1" --extend="+3 days" --reason="Illness" --run
assert_output_contains "Created" "Created override for user $S1ID" "$OUT"
assert_output_not_contains "No PHP notices" "Warning" "$OUT"

echo "--- Test: update keeps the other settings ---"
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --userid="$S1ID" --timelimit=3600 --run
assert_output_contains "Updated" "Updated override" "$OUT"
run_moosh override:list -p "$MOODLE_PATH" "$ASSIGN" -o csv
assert_output_contains "All the settings are there" "\"2027-01-13 12:00:00\",\"2027-01-23 12:00:00\",3600" "$OUT"
assert_output_contains "Reason is kept" "Illness" "$OUT"
assert_exit_code "There is one override" 1 "$(grep -c ",$ASSIGN,assign," <<< "$OUT")"

echo "--- Test: groups ---"
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --groupid="$GA" --due="2027-01-11 12:00" --run
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --groupid="$GB" --close=0 --run
assert_output_contains "Limit removed" "close=none" "$OUT"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT o.groupid, o.sortorder FROM {assign_overrides} o WHERE o.groupid IS NOT NULL ORDER BY o.sortorder" -o csv
assert_output_contains "Order of the first group" "$GA,1" "$OUT"
assert_output_contains "Order of the second group" "$GB,2" "$OUT"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT COUNT(1) AS n FROM {event} WHERE modulename = 'assign' AND groupid = $GA AND priority IS NOT NULL" -o csv
assert_output_contains "Calendar event is created" "1" "$(echo "$OUT" | tail -1)"

echo "--- Test: validation ---"
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --username="$S2" --due="2027-02-10" --run; RC=$?
assert_exit_code "Due date after the closing date of the activity" 1 "$RC"
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --username="$S2" --due="$DUE" --run; RC=$?
assert_exit_code "Nothing would change" 1 "$RC"
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --username="$S2" --attempts=2 --run; RC=$?
assert_exit_code "Attempts are only for a quiz" 1 "$RC"
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --username="$S2" --due="not a date" --run; RC=$?
assert_exit_code "Invalid date" 1 "$RC"
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --username=guest --extend="+1 day" --run; RC=$?
assert_exit_code "User is not enrolled" 1 "$RC"
run_moosh override:create -p "$MOODLE_PATH" "$ASSIGN" --username="$S2" --groupid="$GA" --extend="+1 day" --run; RC=$?
assert_exit_code "User and group together" 1 "$RC"
run_moosh override:create -p "$MOODLE_PATH" 999999 --username="$S2" --extend="+1 day" --run; RC=$?
assert_exit_code "Unknown activity" 1 "$RC"

echo "--- Test: quiz ---"
run_moosh override:create -p "$MOODLE_PATH" "$QUIZ" --username="$S1" --timelimit=1200 --attempts=0 --password=letmein --run
assert_output_contains "Created" "timelimit=1200, attempts=0, password=********" "$OUT"
run_moosh override:create -p "$MOODLE_PATH" "$QUIZ" --username="$S1" --extend="+1 week" --run
assert_output_contains "Updated" "Updated override" "$OUT"
run_moosh override:list -p "$MOODLE_PATH" --courseid=2 -o csv
assert_output_contains "Quiz settings are merged" "\"2027-01-27 12:00:00\",1200,0,********" "$OUT"
assert_output_contains "Both activities are listed" "$ASSIGN,assign,Essay,group,$GA" "$OUT"
if [ "$BRANCH" -ge 503 ]; then
    run_moosh override:create -p "$MOODLE_PATH" "$QUIZ" --groupid="$GA" --due="2027-01-15" --run; RC=$?
    assert_exit_code "Due date of a quiz" 0 "$RC"
else
    run_moosh override:create -p "$MOODLE_PATH" "$QUIZ" --groupid="$GA" --due="2027-01-15" --run; RC=$?
    assert_exit_code "Due date of a quiz requires 5.3" 1 "$RC"
fi

echo "--- Test: import ---"
printf 'cmid,username,groupid,extend,due,reason\n%s,%s,,+5 days,,New\n%s,%s,,+5 days,,\n%s,,%s,,2027-01-12 10:00,\n' \
    "$ASSIGN" "$S1" "$ASSIGN" "$S2" "$ASSIGN" "$GB" > "$TMP/ok.csv"
run_moosh override:import -p "$MOODLE_PATH" "$TMP/ok.csv"
assert_output_contains "Dry run" "Overrides to create: 1, to update: 2." "$OUT"
run_moosh override:import -p "$MOODLE_PATH" "$TMP/ok.csv" --run
assert_output_contains "Imported" "Overrides created: 1, updated: 2." "$OUT"
run_moosh override:list -p "$MOODLE_PATH" "$ASSIGN" -o csv
assert_output_contains "Existing override is updated" "\"2027-01-15 12:00:00\",\"2027-01-25 12:00:00\",3600" "$OUT"
printf 'cmid,username,extend\n%s,%s,+9 days\n%s,nobody,+9 days\n' "$ASSIGN" "$S2" "$ASSIGN" > "$TMP/bad.csv"
run_moosh override:import -p "$MOODLE_PATH" "$TMP/bad.csv" --run; RC=$?
assert_exit_code "Invalid row" 1 "$RC"
assert_output_contains "Row number is reported" "Row 3: User 'nobody' not found" "$OUT"
run_moosh override:list -p "$MOODLE_PATH" "$ASSIGN" -o csv
assert_output_not_contains "Nothing is saved from an invalid file" "2027-01-19" "$OUT"
printf 'cmid,foo\n1,2\n' > "$TMP/header.csv"
run_moosh override:import -p "$MOODLE_PATH" "$TMP/header.csv" --run; RC=$?
assert_exit_code "Invalid header" 1 "$RC"

echo "--- Test: delete ---"
run_moosh override:list -p "$MOODLE_PATH" "$ASSIGN" -i
FIRST=$(cut -d' ' -f1 <<< "$OUT")
run_moosh override:delete -p "$MOODLE_PATH" "$ASSIGN" "$FIRST"
assert_output_contains "Dry run notice" "Dry run" "$OUT"
run_moosh override:delete -p "$MOODLE_PATH" "$ASSIGN" "$FIRST" --run
assert_output_contains "Deleted" "Deleted override(s): $FIRST." "$OUT"
run_moosh override:delete -p "$MOODLE_PATH" "$ASSIGN" "$FIRST" --run; RC=$?
assert_exit_code "Override does not exist any more" 1 "$RC"
run_moosh override:delete -p "$MOODLE_PATH" "$ASSIGN" --all --run
run_moosh override:delete -p "$MOODLE_PATH" "$QUIZ" --all --run
run_moosh override:list -p "$MOODLE_PATH" --courseid=2 -i
assert_exit_code "No overrides are left" 0 "$(grep -c '[0-9]' <<< "$OUT")"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT COUNT(1) AS n FROM {event} WHERE modulename IN ('assign', 'quiz') AND priority IS NOT NULL" -o csv
assert_output_contains "Calendar events are deleted" "0" "$(echo "$OUT" | tail -1)"
rm -rf "$TMP"

print_summary
