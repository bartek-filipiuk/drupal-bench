# Drupal bench

A plain Drupal 11.5 site for our own modules. Standard profile, no contrib modules, no real data here.

Coding agents wrote the same module on this site, with and without a workflow skill: see [COMPARISON.md](COMPARISON.md) for
the results and the branches.

```bash
composer install    # only when vendor/ is missing
./install.sh        # a fresh site; admin / admin
cd web && PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8888 .ht.router.php    # http://127.0.0.1:8888/user/login
```

PHP 8.4. The database is SQLite in `data/`; `DB_URL` names another one.

```bash
export SIMPLETEST_DB=sqlite://localhost//tmp/test.sqlite
vendor/bin/phpunit -c web/core web/modules/custom
vendor/bin/phpcs --standard=Drupal,DrupalPractice web/modules/custom
```

## Production

- The site is public. Most visits are anonymous and are answered from the page cache; without it the server is too slow.
- It runs on MariaDB, with many PHP processes at once.
- JSON:API is on, writing included: the mobile app reads and writes content as the person who is logged in.
- A deployment is the new code, `drush updatedb`, `drush pm:install` for a new module and `drush cache:rebuild`: no other
  manual steps.
