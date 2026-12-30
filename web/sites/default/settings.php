<?php

/**
 * @file
 * Settings of the local site. SQLite, unless DB_URL names another database.
 */

use Drupal\Core\Database\Database;

$databases['default']['default'] = Database::convertDbUrlToConnectionInfo(
  getenv('DB_URL') ?: 'sqlite://localhost/' . dirname(__DIR__, 3) . '/data/site.sqlite',
  DRUPAL_ROOT,
);
// A local site without real data: a fixed salt is fine here, never on a server.
$settings['hash_salt'] = 'local-development-only';
$settings['config_sync_directory'] = '../config/sync';
$settings['file_private_path'] = '../private';
$settings['trusted_host_patterns'] = ['^localhost$', '^127\.0\.0\.1$'];
// The files stay writable: copies of this project are made and removed often.
$settings['skip_permissions_hardening'] = TRUE;
