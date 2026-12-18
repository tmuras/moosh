#!/usr/bin/env bash
#
# Integration tests for ai:*
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_ai.sh
#

source "$(dirname "$0")/common.sh"
bash "$(dirname "$0")/clear.sh" || exit 1

BRANCH=$(grep -oP "^\\\$branch\s*=\s*'\K\d+" "$MOODLE_PATH/version.php")

echo "--- Test: create and list ---"
run_moosh ai:provider-list -p "$MOODLE_PATH" --plugins -o csv
assert_output_contains "Settings of OpenAI" "openai,yes,\"apikey, orgid" "$OUT"
run_moosh ai:provider-create -p "$MOODLE_PATH" openai "First" --apikey=sk-verysecret --setting=orgid=org1 --enable
assert_output_contains "Dry run notice" "Dry run" "$OUT"
assert_output_not_contains "Key is masked in the dry run" "verysecret" "$OUT"
run_moosh ai:provider-create -p "$MOODLE_PATH" openai "First" --apikey=sk-verysecret --setting=orgid=org1 --enable --run
ID1=$(grep -oP 'ID=\K\d+' <<< "$OUT")
OUT=$(echo "sk-stdin" | $PHP $MOOSH ai:provider-create -p "$MOODLE_PATH" aiprovider_openai "Second" --apikey=- --run 2>&1)
ID2=$(grep -oP 'ID=\K\d+' <<< "$OUT")
run_moosh ai:provider-list -p "$MOODLE_PATH" -o csv
assert_output_contains "First instance" "$ID1,First,openai,yes,yes" "$OUT"
assert_output_contains "Second instance, key read from stdin" "$ID2,Second,openai,no,yes" "$OUT"
assert_output_contains "Setting is shown" "orgid=org1" "$OUT"
assert_output_not_contains "Key is masked in the list" "verysecret" "$OUT"
run_moosh ai:provider-create -p "$MOODLE_PATH" ollama "Empty"
assert_output_contains "Warns about missing settings" "Settings required by the plugin are missing" "$OUT"

echo "--- Test: validation ---"
run_moosh ai:provider-create -p "$MOODLE_PATH" nosuchplugin "Bad" --run; RC=$?
assert_exit_code "Unknown plugin" 1 "$RC"
run_moosh ai:provider-create -p "$MOODLE_PATH" openai "Bad" --setting=foo=1 --run; RC=$?
assert_exit_code "Unknown setting" 1 "$RC"
run_moosh ai:provider-mod -p "$MOODLE_PATH" 9999 --enable --run; RC=$?
assert_exit_code "Unknown instance" 1 "$RC"
run_moosh ai:provider-mod -p "$MOODLE_PATH" "$ID1" --action-setting=generate_text:foo=1 --run; RC=$?
assert_exit_code "Unknown action setting" 1 "$RC"

echo "--- Test: mod ---"
run_moosh ai:provider-mod -p "$MOODLE_PATH" "$ID2" --name="Renamed" --enable --first --disable-action=generate_image --action-setting=generate_text:model=my-model --run; RC=$?
assert_exit_code "Modified" 0 "$RC"
run_moosh ai:provider-list -p "$MOODLE_PATH" -i
assert_output_contains "Order is changed" "$ID2 $ID1" "$OUT"
run_moosh ai:provider-list -p "$MOODLE_PATH" -o csv
assert_output_contains "Renamed and enabled, key is kept" "$ID2,Renamed,openai,yes,yes" "$OUT"
run_moosh ai:provider-list -p "$MOODLE_PATH" --actions -o csv
assert_output_contains "Model is changed" "$ID2,Renamed,generate_text,yes,\"model=my-model" "$OUT"
assert_output_contains "Action is disabled" "$ID2,Renamed,generate_image,no" "$OUT"
run_moosh ai:provider-mod -p "$MOODLE_PATH" "$ID2" --disable --run
run_moosh ai:provider-list -p "$MOODLE_PATH" -o csv
assert_output_contains "Disabled" "$ID2,Renamed,openai,no" "$OUT"

echo "--- Test: delete ---"
run_moosh ai:provider-delete -p "$MOODLE_PATH" "$ID1" "$ID2"
assert_output_contains "Dry run notice" "Dry run" "$OUT"
run_moosh ai:provider-delete -p "$MOODLE_PATH" "$ID1" "$ID2" --run
run_moosh ai:provider-list -p "$MOODLE_PATH" -i
assert_exit_code "All deleted" 0 "$(grep -c '[0-9]' <<< "$OUT")"

echo "--- Test: usage ---"
if [ "$BRANCH" -ge 503 ]; then
    for ROW in "'generate_text',1,1,3,1,'aiprovider_openai',NULL,1767268800,'gpt',100,50,2" \
               "'generate_text',2,1,4,1,'aiprovider_openai',NULL,1767272400,'gpt',10,5,2" \
               "'summarise_text',3,0,3,1,'aiprovider_ollama',429,1767441600,NULL,NULL,NULL,-1"; do
        run_moosh sql:run -p "$MOODLE_PATH" "INSERT INTO {ai_action_register} (actionname,actionid,success,userid,contextid,provider,errorcode,timecreated,model,prompttokens,completiontokens,courseid) VALUES ($ROW)" --run
    done
    run_moosh ai:usage -p "$MOODLE_PATH" -o csv
    assert_output_contains "By provider" "aiprovider_openai,2,0,2,110,55,165" "$OUT"
    assert_output_contains "Failures" "aiprovider_ollama,1,1,1,0,0,0" "$OUT"
    run_moosh ai:usage -p "$MOODLE_PATH" --by=course -o csv
    assert_output_contains "By course" "(ID=2)\",2,0,2,110,55,165" "$OUT"
    assert_output_contains "Outside of courses" "(outside of courses)\",1,1" "$OUT"
    run_moosh ai:usage -p "$MOODLE_PATH" --by=day --from=2026-01-03 -o csv
    assert_output_contains "By day" "2026-01-03,1,1,1,0,0,0" "$OUT"
    assert_output_not_contains "--from is respected" "2026-01-01" "$OUT"
    run_moosh ai:usage -p "$MOODLE_PATH" --by=user --userid=3 -o csv
    assert_output_contains "By user" "student01 (ID=3)\",2,1,1,100,50,150" "$OUT"
    run_moosh ai:usage -p "$MOODLE_PATH" --by=error -o csv
    assert_output_contains "By error" "429,1,1" "$OUT"
    run_moosh ai:usage -p "$MOODLE_PATH" --by=nonsense; RC=$?
    assert_exit_code "Invalid --by" 1 "$RC"
else
    run_moosh ai:usage -p "$MOODLE_PATH"; RC=$?
    assert_exit_code "ai:usage requires Moodle 5.3" 1 "$RC"
fi

print_summary
