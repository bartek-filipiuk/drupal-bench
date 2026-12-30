# Drupal bench

A plain Drupal 11.5 site for writing one custom module. Standard profile, no contrib modules, no real data.

```bash
composer install
drush site:install standard -y --site-name=Bench --account-pass=admin    # wipes the site; admin / admin
cd web && PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8888 .ht.router.php  # http://127.0.0.1:8888/user/login
```

- PHP 8.4. The database is SQLite in `data/`; `DB_URL` names another one. Production runs on MariaDB.
- `drush`, `phpunit`, `phpcs` and `phpstan` are in `vendor/bin`.

```bash
export SIMPLETEST_DB=sqlite://localhost//tmp/test.sqlite
vendor/bin/phpunit -c web/core web/modules/custom
vendor/bin/phpcs --standard=Drupal,DrupalPractice web/modules/custom
```
