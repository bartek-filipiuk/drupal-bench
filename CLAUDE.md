@AGENTS.md

## Project map (2026-12-31)

Drupal 11.5 uses SQLite locally and MariaDB in production. Read README.md before running the site.
The install script resets its target database. Use an isolated DB_URL for a fresh test site.

### Ideas

Start in `web/modules/custom/ideas/ideas.routing.yml`. Keep authorization and writes in
`src/IdeaBoard.php`. The two tables in `ideas.install` stay private to the module, so enabling
JSON:API writes does not expose votes or offer alternate moderation routes.

- List and detail requests go through `src/Controller/IdeaController.php` to the board service.
  Preserve anonymous page caching. Invalidate the list and affected idea tags on changes.
- The three forms in `src/Form` use Drupal Form API. Check visibility along the entire merge
  chain and recheck permissions and state under the database lock before updating an idea.
- Account removal calls `src/Hook/IdeasHooks.php` to remove that account's votes.

Extend `tests/src/Kernel/IdeaBoardTest.php` alongside behavior changes. From the repository root run
`SIMPLETEST_DB=sqlite://localhost//tmp/test.sqlite vendor/bin/phpunit -c web/core web/modules/custom`
and `vendor/bin/phpcs --standard=Drupal,DrupalPractice web/modules/custom`. Both should exit zero.
