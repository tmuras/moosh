#!/usr/bin/env bash
#
# Build a Moodle Marketplace compatible package (local_moosh) from this repository.
#
# Moosh itself is a standalone CLI tool, not a Moodle plugin. The Marketplace only accepts
# plugins, so this script wraps the whole tool into a minimal "local" plugin:
#
#   moosh/                      (plugin folder == plugin name, component local_moosh)
#     version.php
#     lang/en/local_moosh.php
#     classes/privacy/provider.php
#     thirdpartylibs.xml
#     LICENSE, README.md
#     cli/                      (the complete moosh tool incl. vendor/, run as: php cli/moosh.php)
#
# Usage: [BUILD_VERSION=YYYYMMDDXX] provision/build-marketplace-zip.sh [output.zip]
#        (default output: ./moosh-marketplace.zip)
# Requires: git, composer, php, zip.
#
set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="$(realpath -m "${1:-$REPO/moosh-marketplace.zip}")"

# Minimum supported Moodle version (4.1 LTS) - the "requires" value of version.php.
MOODLE_REQUIRES=2022112800

for tool in git composer php zip; do
    command -v "$tool" >/dev/null || { echo "Missing required tool: $tool" >&2; exit 1; }
done

MOOSH_VERSION="$(sed -n "s/^define('MOOSH_VERSION', '\(.*\)');/\1/p" "$REPO/moosh.php")"
[ -n "$MOOSH_VERSION" ] || { echo "Cannot detect MOOSH_VERSION in moosh.php" >&2; exit 1; }
# Moodle version number: YYYYMMDDHH. Every upload needs a higher number than the previous one,
# so the hour is used as the counter. Override with BUILD_VERSION=... if you must upload twice
# within the same hour.
BUILD_VERSION="${BUILD_VERSION:-$(date +%Y%m%d%H)}"

STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
PLUGIN="$STAGE/moosh"
mkdir -p "$PLUGIN/cli" "$PLUGIN/lang/en" "$PLUGIN/classes/privacy"

echo "Building local_moosh $MOOSH_VERSION ($BUILD_VERSION)"

# 1. The tool itself: tracked files only, without dev/test/packaging material and without vendor.
(cd "$REPO" && git ls-files -z \
    | grep -zv -e '^vendor/' -e '^tests/' -e '^provision/' -e '^\.github/' -e '^Vagrantfile$' \
               -e '^\.gitignore$' -e '^ISSUE_TEMPLATE\.md$' \
    | tar --null -T - -cf -) | tar -xf - -C "$PLUGIN/cli"

# 2. Runtime dependencies only (the Marketplace forbids requiring admins to run composer).
(cd "$PLUGIN/cli" && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --quiet)
find "$PLUGIN/cli/vendor" -type d -name .git -prune -exec rm -rf {} +
# Drop bundled test suites: Marketplace validation requires Behat features to carry the plugin
# tags (@local_moosh) and the vendored Moodle plugin skeletons do not.
find "$PLUGIN/cli/vendor" -type d \( -iname tests -o -iname test \) -prune -exec rm -rf {} +
find "$PLUGIN/cli" -name '*.feature' -delete

# 3. Plugin boilerplate.
HEADER='<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.
'

{
    echo "$HEADER"
    cat <<EOF
/**
 * Version information for local_moosh.
 *
 * @package    local_moosh
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

\$plugin->component = 'local_moosh';
\$plugin->version = $BUILD_VERSION;
\$plugin->requires = $MOODLE_REQUIRES;
\$plugin->maturity = MATURITY_STABLE;
\$plugin->release = '$MOOSH_VERSION';
EOF
} > "$PLUGIN/version.php"

{
    echo "$HEADER"
    cat <<'EOF'
/**
 * English language strings for local_moosh.
 *
 * @package    local_moosh
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Moosh';
$string['privacy:metadata'] = 'The Moosh plugin does not store any personal data.';
EOF
} > "$PLUGIN/lang/en/local_moosh.php"

{
    echo "$HEADER"
    cat <<'EOF'
/**
 * Privacy provider for local_moosh.
 *
 * @package    local_moosh
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_moosh\privacy;

/**
 * The plugin only ships a command line tool and stores no personal data.
 *
 * @package    local_moosh
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements \core_privacy\local\metadata\null_provider {
    /**
     * Explain why no data is stored.
     *
     * @return string
     */
    public static function get_reason(): string {
        return 'privacy:metadata';
    }
}
EOF
} > "$PLUGIN/classes/privacy/provider.php"

cp "$REPO/LICENSE" "$PLUGIN/LICENSE"

cat > "$PLUGIN/README.md" <<EOF
# Moosh (local_moosh)

Moosh is the Moodle Shell: a command line tool with hundreds of commands to administer a
Moodle site (users, courses, plugins, config, backups, ...).

This package installs the complete tool under \`local/moosh/cli\`. It does not add any user
interface, database tables or settings to Moodle and stores no personal data.

## Usage

Run it from the shell, as the web server user, from your Moodle directory:

    cd /path/to/moodle
    sudo -u www-data php local/moosh/cli/moosh.php user-list

No Composer or other post-installation step is required; all dependencies are bundled.

## Links

* Documentation: https://moosh-online.com
* Source code and issue tracker: https://github.com/tmuras/moosh

## License

GNU GPL v3 or later. Bundled third-party libraries are listed in thirdpartylibs.xml.
EOF

# 4. thirdpartylibs.xml: everything bundled in cli/vendor (from composer) and cli/external.
php -r '
$plugin = $argv[1];
$installed = json_decode(file_get_contents("$plugin/cli/vendor/composer/installed.json"), true);
$packages = $installed["packages"] ?? $installed;
usort($packages, fn($a, $b) => strcmp($a["name"], $b["name"]));
$xml = new DOMDocument("1.0", "UTF-8");
$xml->formatOutput = true;
$libs = $xml->appendChild($xml->createElement("libraries"));
$add = function ($location, $name, $version, $license) use ($xml, $libs) {
    $lib = $libs->appendChild($xml->createElement("library"));
    foreach (["location" => $location, "name" => $name, "version" => $version, "license" => $license] as $k => $v) {
        $lib->appendChild($xml->createElement($k, htmlspecialchars((string)$v)));
    }
};
foreach ($packages as $p) {
    $add("cli/vendor/" . $p["name"], $p["name"], $p["version"] ?? "dev", implode(" OR ", (array)($p["license"] ?? ["unknown"])));
}
foreach (glob("$plugin/cli/external/*") as $path) {
    $add("cli/external/" . basename($path), basename($path), "bundled", "see library");
}
$xml->save("$plugin/thirdpartylibs.xml");
' "$PLUGIN"

# 5. Syntax check of the files we generated.
for f in version.php lang/en/local_moosh.php classes/privacy/provider.php; do
    php -l "$PLUGIN/$f" >/dev/null
done

# 6. Zip (top level folder must be "moosh").
rm -f "$OUT"
(cd "$STAGE" && zip -qr "$OUT" moosh)
echo "Created $OUT ($(du -h "$OUT" | cut -f1))"
