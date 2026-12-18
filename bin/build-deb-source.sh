#!/bin/bash
#
# Build a Debian source package for upload to the Launchpad PPA
# (https://launchpad.net/~zabuch/+archive/ubuntu/ppa).
#
# Usage:
#   bin/build-deb-source.sh            # signed, ready for dput (default)
#   bin/build-deb-source.sh -us -uc    # unsigned, for local testing
#
# Extra arguments are passed straight to debuild.
#
# The .orig.tar.gz is created from the committed tree (HEAD) plus vendor/ (not tracked in git,
# because Launchpad builders have no network access and must compile the phar offline).
# Untracked local files are never included.
#
# After a successful signed build, upload with:
#   dput ppa:zabuch/ppa ../moosh2_<version>_source.changes
#
# @copyright  2012 onwards Tomasz Muras
# @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later

set -e

cd "$(dirname "$0")/.."

VERSION=$(grep -oP "const VERSION = '\K[^']+" src/Application.php)
if [ -z "$VERSION" ]; then
    echo "Error: could not detect version from src/Application.php" >&2
    exit 1
fi

if [ ! -d vendor ]; then
    echo "Error: vendor/ is missing. Run first:" >&2
    echo "  composer install --no-dev --classmap-authoritative" >&2
    exit 1
fi

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo "Error: tracked files have uncommitted changes. Commit them first (the package is built from HEAD)." >&2
    exit 1
fi

# Build in a clean staging directory: only committed files (git archive) plus vendor/, so untracked
# local files (.env.local, node_modules, archives, ...) can never end up in the public source package.
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
SRC="$STAGE/moosh2-${VERSION}"
ORIG="$STAGE/moosh2_${VERSION}.orig.tar.gz"
mkdir "$SRC"

git archive HEAD | tar -x -C "$SRC"
tar --exclude-vcs -cf - vendor | tar -x -C "$SRC"

echo "Creating moosh2_${VERSION}.orig.tar.gz (upstream version ${VERSION}, includes vendor/)"
tar -C "$STAGE" \
    --exclude="moosh2-${VERSION}/debian" \
    --exclude="moosh2-${VERSION}/.claude" \
    --exclude="moosh2-${VERSION}/.github" \
    --exclude="moosh2-${VERSION}/documentation" \
    --exclude="moosh2-${VERSION}/tests" \
    -czf "$ORIG" "moosh2-${VERSION}"

# Keep the tree identical to the orig tarball (apart from debian/).
rm -rf "$SRC/.claude" "$SRC/.github" "$SRC/documentation" "$SRC/tests"

# -S: source-only (Launchpad rejects binary uploads)
# -sa: always include the orig tarball in the upload
(cd "$SRC" && debuild -S -sa "$@")

cp "$STAGE"/moosh2_* ../
echo "Source package files copied to $(cd .. && pwd)/"
