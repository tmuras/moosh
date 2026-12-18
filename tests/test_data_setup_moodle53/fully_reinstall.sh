#!/bin/bash -x
#
# Drops everything, reinstalls Moodle from scratch, populates test data,
# and creates a fresh dump (dump.sql.gz + data.tar.gz).
#

set -euo pipefail

DB_NAME="moodle53"
DB_USER="root"
DB_PASS="a"
DB_HOST="localhost"
DATAROOT="/opt/data/moodle53"
MOODLE_DIR="/var/www/html/moodle53"
WWWROOT="http://localhost/moodle53/public"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ADMIN_USER="admin"
ADMIN_PASS="a"
ADMIN_EMAIL="admin@example.com"
SITE_FULLNAME="Moodle 5.3 Dev"
SITE_SHORTNAME="moodle53"
PHP=/usr/bin/php

echo "=== Moodle 5.3 full reinstall ==="

# Drop and recreate database.
echo "Dropping and recreating database '$DB_NAME'..."
mysql -u"$DB_USER" -p"$DB_PASS" -h"$DB_HOST" <<SQL
DROP DATABASE IF EXISTS \`$DB_NAME\`;
CREATE DATABASE \`$DB_NAME\` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
SQL
echo "Database recreated."

# Clear dataroot.
echo "Clearing dataroot '$DATAROOT'..."
sudo rm -rf "${DATAROOT:?}"/*
echo "Dataroot cleared."

# Install Moodle.
echo "Installing Moodle..."
sudo -u www-data $PHP "$MOODLE_DIR/admin/cli/install_database.php" \
    --adminuser="$ADMIN_USER" \
    --adminpass="$ADMIN_PASS" \
    --adminemail="$ADMIN_EMAIL" \
    --fullname="$SITE_FULLNAME" \
    --shortname="$SITE_SHORTNAME" \
    --agree-license
echo "Moodle installed."

# Run test data setup.
echo "Populating test data..."
sudo -u www-data $PHP "$SCRIPT_DIR/setup_testdata.php" $MOODLE_DIR
echo "Test data created."

# Run Moodle cron
echo "Running Moodle cron..."
sudo -u www-data $PHP "$MOODLE_DIR/admin/cli/cron.php"
echo "Moodle cron complete."

# Create dump (run from SCRIPT_DIR so files land here).
echo "Creating dump..."
cd "$SCRIPT_DIR"
bash "$SCRIPT_DIR/dump.sh"

echo "=== Full reinstall complete ==="
