#!/bin/sh
# A fresh site, set up like production. Wipes the database it points to (SQLite in data/, or DB_URL).
set -e
cd "$(dirname "$0")"
drush=vendor/bin/drush
$drush site:install standard -y --site-name=Bench --account-pass=admin
$drush pm:install -y jsonapi
$drush config:set -y jsonapi.settings read_only 0
