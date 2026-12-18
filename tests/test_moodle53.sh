#!/usr/bin/env bash
#
# Integration tests for changes of the existing commands for Moodle 5.3
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_moodle53.sh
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

echo "--- Test: course:delete ---"
run_moosh config:set -p "$MOODLE_PATH" enablecourseasyncdeletion 1 --plugin=moodlecourse --run
run_moosh course:delete -p "$MOODLE_PATH" 5 --force --run; RC=$?
assert_exit_code "Course is deleted" 0 "$RC"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT COUNT(1) AS n FROM {course} WHERE id = 5" -o csv
assert_output_contains "Deleted at once, also with asynchronous deletion enabled" "0" "$(echo "$OUT" | tail -1)"
run_moosh course:delete -p "$MOODLE_PATH" 6 --force --async --run
assert_output_contains "Deletion is scheduled" "Scheduled deletion of course" "$OUT"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT COUNT(1) AS n FROM {task_adhoc} WHERE classname LIKE '%course_async_deletion'" -o csv
assert_output_contains "Ad hoc task is queued" "1" "$(echo "$OUT" | tail -1)"
run_moosh config:set -p "$MOODLE_PATH" enablecourseasyncdeletion 0 --plugin=moodlecourse --run
run_moosh course:delete -p "$MOODLE_PATH" 7 --force --async --run; RC=$?
assert_exit_code "--async requires the setting" 1 "$RC"

echo "--- Test: user:create and user:delete do not use deprecated functions ---"
run_moosh user:create -p "$MOODLE_PATH" newuser53 --run; RC=$?
assert_exit_code "User is created" 0 "$RC"
assert_output_not_contains "No deprecation notice" "deprecated" "$OUT"
run_moosh user:delete -p "$MOODLE_PATH" newuser53 --run; RC=$?
assert_exit_code "User is deleted" 0 "$RC"
assert_output_not_contains "No deprecation notice" "deprecated" "$OUT"

echo "--- Test: task:run --asap ---"
TASK='\core\task\session_cleanup_task'
run_moosh sql:run -p "$MOODLE_PATH" "UPDATE {task_scheduled} SET nextruntime = 4000000000" --run
run_moosh task:run -p "$MOODLE_PATH" "$TASK" --asap; RC=$?
assert_exit_code "Scheduled" 0 "$RC"
assert_output_contains "Message" "by the next cron run" "$OUT"
run_moosh sql:run -p "$MOODLE_PATH" "SELECT COUNT(1) AS n FROM {task_scheduled} WHERE nextruntime < 4000000000" -o csv
assert_output_contains "Only this task is due" "1" "$(echo "$OUT" | tail -1)"
run_moosh task:run -p "$MOODLE_PATH" '\no\such\task' --asap; RC=$?
assert_exit_code "Unknown task" 1 "$RC"
run_moosh sql:run -p "$MOODLE_PATH" "UPDATE {task_scheduled} SET disabled = 1" --run
run_moosh task:run -p "$MOODLE_PATH" "$TASK" --asap; RC=$?
assert_exit_code "Disabled task" 1 "$RC"

print_summary
