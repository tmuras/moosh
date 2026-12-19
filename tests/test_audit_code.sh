#!/usr/bin/env bash
#
# Integration test for moosh2 audit:code. Adds files to the Moodle code and removes them again.
#
# Usage: MOODLE_DIR=/path/to/moodle bash tests/test_audit_code.sh
#

source "$(dirname "$0")/common.sh"

BRANCH=$(grep -oP "^\\\$branch\s*=\s*'\K\d+" "$MOODLE_PATH/version.php")

if [ "$BRANCH" -lt 503 ]; then
    echo "SKIP: this command requires Moodle 5.3, found $BRANCH"
    run_moosh audit:code -p "$MOODLE_PATH"; RC=$?
    assert_exit_code "Refused on an older Moodle" 1 "$RC"
    print_summary
    exit 0
fi

PLUGIN="$MOODLE_PATH/local/moosh_audit_test"
EXTRA="$MOODLE_PATH/lib/moosh_audit_test.php"
remove_test_files() {
    rm -rf "$PLUGIN" "$EXTRA"
    _moosh_test_release_lock
}
trap remove_test_files EXIT

mkdir -p "$PLUGIN/classes"
echo "<?php \$plugin->component = 'local_moosh_audit_test';" > "$PLUGIN/version.php"
echo "<?php" > "$PLUGIN/classes/thing.php"
echo "<?php" > "$EXTRA"

echo "--- Test: new files and directories ---"
run_moosh audit:code -p "$MOODLE_PATH" -o csv; RC=$?
assert_exit_code "Succeeds without --fail-on-issues" 0 "$RC"
assert_output_contains "New file" "file,public/lib/moosh_audit_test.php" "$OUT"
assert_output_contains "New plugin" "directory,public/local/moosh_audit_test/,2,2,local_moosh_audit_test" "$OUT"
assert_output_not_contains "Directory is collapsed" "classes/thing.php" "$OUT"
assert_output_not_contains "Standard file" "public/version.php" "$OUT"

echo "--- Test: options ---"
run_moosh audit:code -p "$MOODLE_PATH" --expand -o csv
assert_output_contains "Expanded directory" "public/local/moosh_audit_test/classes/thing.php" "$OUT"
run_moosh audit:code -p "$MOODLE_PATH" --all -o json
assert_output_contains "JSON output" '"php files"' "$OUT"
run_moosh audit:code -p "$MOODLE_PATH" --fail-on-issues; RC=$?
assert_exit_code "Fails when something is found" 1 "$RC"
echo "--- Test: hashes ---"
# A signed database is built from the installed files, so that the test needs no network.
DIR=$(mktemp -d)
MOOSH_DIR=$(dirname "$MOOSH")
MOOSH_SIGNING_PASSPHRASE= $PHP "$MOOSH_DIR/bin/generate-hashes-key.php" --key="$DIR/key.pem" --public-key="$DIR/key.pub" > /dev/null
$PHP -r '
    require $argv[1] . "/vendor/autoload.php";
    preg_match("/release\\s*=\\s*\x27([^\x27]+)/", file_get_contents("$argv[2]/version.php"), $release);
    $db = new PDO("sqlite:$argv[3]/db");
    $db->exec(Moosh2\Command\Audit\HashDatabase::SCHEMA);
    $db->prepare("INSERT INTO release VALUES (0, ?, 0)")->execute([$release[1]]);
    $insert = $db->prepare("INSERT INTO file VALUES (?, ?, 0, 0)");
    $insert->execute(["public/index.php", Moosh2\Command\Audit\HashDatabase::hashFile("$argv[2]/index.php")]);
    $insert->execute(["public/version.php", str_repeat("0", 20)]);
    $db = null;
    $data = gzencode(file_get_contents("$argv[3]/db"));
    file_put_contents("$argv[3]/db.gz", $data);
    $key = openssl_pkey_get_private(file_get_contents("$argv[3]/key.pem"));
    file_put_contents("$argv[3]/db.gz.sig", Moosh2\Command\Audit\HashSignature::sign($data, $key, "503"));
' "$MOOSH_DIR" "$MOODLE_PATH" "$DIR"
OPTIONS=(--hashes-db="$DIR/db.gz" --public-key="$DIR/key.pub")
run_moosh audit:code -p "$MOODLE_PATH" "${OPTIONS[@]}" -o csv
assert_output_contains "Modified file" "modified,public/version.php" "$OUT"
assert_output_not_contains "Unchanged file" "modified,public/index.php" "$OUT"
echo x >> "$DIR/db.gz"
run_moosh audit:code -p "$MOODLE_PATH" "${OPTIONS[@]}"; RC=$?
assert_exit_code "Changed database is refused" 1 "$RC"
assert_output_contains "Signature error" "signature" "$OUT"
run_moosh audit:code -p "$MOODLE_PATH" --hashes-db=/nonexistent --public-key="$DIR/key.pub"; RC=$?
assert_exit_code "Missing database" 1 "$RC"
rm -rf "$DIR"

run_moosh audit:code -p "$MOODLE_PATH" --help
assert_output_contains "Help lists the option" "--expand" "$OUT"

print_summary
