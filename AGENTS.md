# Working on this site

- Read `README.md` first: how to install, run and test.
- Custom code goes to `web/modules/custom`. Core and contrib are never edited.
- Do it the Drupal way: what core already offers is used, not rebuilt. A new dependency needs a reason.
- The code must work on SQLite (here) and on MariaDB (production).
- Every change comes with tests. Before you finish, PHPUnit and phpcs must pass for the custom modules.
