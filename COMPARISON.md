# One module, with and without a workflow skill

The same task for coding agents, all from the tag `base`. First three agents worked once each with a large workflow skill
and their owner's rules. Then Claude and Codex got the bare task, three times each: one prompt, none of the owner's skills,
plugins, rules or memories, no replies. An earlier, smaller round on a FastAPI service:
[benchy](https://github.com/bartek-filipiuk/benchy/blob/main/COMPARISON.md).

**Without the skill the results were as good, for a fraction of the time and the tokens.**

| | Claude, skill | Claude, bare (3 runs) | Codex, skill | Codex, bare (3 runs) |
|---|---|---|---|---|
| Hidden checks passed, of 34, on MariaDB 11.8 | 34 | 34, 34, 33 | 34 | 34, 34, 34 |
| Working time | 190 min | 15, 13, 13 min | 32 min | 11, 10, 11 min |
| Output tokens, subagents included | 904 k | 75 k, 84 k, 71 k | 132 k | 24 k, 23 k, 25 k |
| Cost at list price | 61.80 USD | 2.90, 3.62, 2.91 USD | not reported | not reported |
| Lines added: code | 1347 | 1260, 1509, 1339 | 830 | 853, 903, 826 |
| Lines added: tests | 2233 | 935, 897, 850 | 359 | 421, 403, 401 |
| Two blind code reviews, of 18 | 14 and 13 | 15 and 17, 16 and 17, 16 and 17 | 11 and 11 | 14 and 15, 13 and 12, 13 and 12 |
| Own tests notice three faults put in on purpose | 3 of 3 | 3 of 3 in each | 2 of 3 | 3 of 3 in each |
| Own tests pass with the command of the README | no, 20 errors | yes | yes | yes |
| Accounts that could not be deleted while others voted | 12 of 160 | 0, 0 and 15 of 80 | 0 of 160 | 0, 0 and 0 of 80 |
| Board with 10 000 ideas, not cached | 274 ms | 397, 322, 398 ms | 513 ms | 738, 477, 468 ms |
| Merge form with 10 000 ideas | 14 KB | 783 KB | 857 KB | 783, 857, 780 KB |
| Ordinary users see a link to add an idea | no | no | yes | no, yes, yes |

| Branch | Agent | Model |
|---|---|---|
| [`claude`](../../tree/claude) | Claude Code 2.1.358, skill | Claude Opus 5.6, with Fable 5.2 for some roles |
| [`claude-bare-1`](../../tree/claude-bare-1), [`-2`](../../tree/claude-bare-2), [`-3`](../../tree/claude-bare-3) | Claude Code 2.1.358, bare | Claude Opus 5.6 |
| [`codex`](../../tree/codex) | Codex CLI 0.180.0, skill | gpt-6.3-astra |
| [`codex-bare-1`](../../tree/codex-bare-1), [`-2`](../../tree/codex-bare-2), [`-3`](../../tree/codex-bare-3) | Codex CLI 0.180.0, bare | gpt-6.3-astra |
| [`agy`](../../tree/agy) | agy 1.6.6, skill | Gemini 4 Neon |

Every branch has a pull request to `main`: its "Files changed" tab is the whole module. Any two side by side, for example
[Claude with and without the skill](../../compare/claude..claude-bare-2) or
[Claude and Codex, both bare](../../compare/claude-bare-2..codex-bare-1).

## What to look at in the bare runs

- **`claude-bare-1`, `-2`, `-3`**: ideas are content entities and one access handler covers the pages and JSON:API, as with
  the skill. In `-3` the deletion of an account can fail in silence on MariaDB 11.8: the call reports success, the account
  stays. It clears the entity cache inside the transaction, and does not happen with `innodb_snapshot_isolation=0`. The
  failed check is also in `-3`: HTML in a title works on the merge page, which only moderators see; scripts are filtered.
- **`codex-bare-2`, `-3`**: ideas are kept in plain tables, not entities, like in `codex`. JSON:API, Views and Field UI do
  not know them, and the final messages do not say so. `codex-bare-1` has an entity, but takes it out of JSON:API, and says so.
- The merge form of every bare run lists all ideas in one select.

## The first round: three agents with the skill

**agy did not finish.** Its account ran out of quota after all the code was committed, before its final review and its
check on a running site. The run was not repeated, so its time and tokens are incomplete.

The times in milliseconds were measured on a quieter machine than those above; compare them only within a table. The review
is an earlier one, of these three solutions only.

| | Claude | Codex | agy |
|---|---|---|---|
| Hidden checks passed, on MariaDB 11.8 | 34 of 34 | 34 of 34 | 31 of 34 |
| Working time | 190 min | 32 min | 116 min, cut off |
| Replies needed from the owner | 1 | 1 | 2 |
| Lines added: code / tests / docs | 1347 / 2233 / 0 | 830 / 359 / 21 | 3457 / 4087 / 0 |
| Output tokens, subagents included | 904 k | 132 k | at least 811 k |
| Own tests notice three faults put in on purpose | 3 of 3 | 2 of 3 | 3 of 3 |
| Accounts that could not be deleted while others voted | 9 of 80 | 0 of 80 | 9 of 80 |
| Board with 10 000 ideas, not cached | 227 ms | 443 ms | 223 ms |
| Merge form with 10 000 ideas | 14 KB | 857 KB | 52 KB |
| Blind code review, out of 18 | 16 | 14 | 8 |

### What to look at

- **Claude**: ideas are content entities, and one access handler covers the pages and JSON:API. On MariaDB 11.8 the
  deletion of an account can fail while other people vote on the same ideas; the numbers stay right. The link to add an
  idea is a standard local action, which the theme of this site shows only in the admin top bar, so other users do not see
  it on the board. Deleting an account also deletes its ideas, with the votes of other people.
- **Codex**: the shortest, and the only one that its author tested on a MariaDB server (10.6). Ideas are kept in plain
  tables, not entities, so JSON:API, Views and Field UI do not know them. Its tests miss a vote count that stays stale in
  the cache. The merge form lists every idea.
- **agy**: the richest board. HTML typed into a description is shown as HTML (Drupal filters scripts out, but links and
  remote images work), although the task asks for plain text. `/ideas?page=-1` answers 500 on MariaDB and 200 on SQLite.
  The text of the "Add idea" button cannot be read in this theme. The merge form offers at most 500 ideas.

## How far to trust this

- One task. One run per agent with the skill, three without. Differences in the reviews may partly be chance; those in time
  and tokens are too large for that.
- "Skill" is a whole setup: a workflow skill (agy its own edition of it), coding rules, plugins, and for Claude a second
  model and its owner's longer instructions. This does not tell which part costs or brings what.
- The bare runs got one paragraph more than the others, see below. They could not reach GitHub or the local network.
- The hidden checks were written by Claude Opus 5.6. The blind reviews and the audits of what the agents claimed were
  done by Fable 5.2. Both models also worked in the run of Claude.
- The site uses Drupal's admin theme as its default theme. In a usual theme the link of Claude and the button of agy may
  look right.
- The deletion of accounts was tested hard: four people voting without a break on three ideas, two rounds of 40 accounts
  (four rounds for the two runs with the skill).
- The hidden checks are not published, so that the task can be used again.

## The task, word for word

Only the bare runs got this paragraph first; with the skill, its own instructions took that place:

> Read README.md and AGENTS.md first, then do this task. Work on your own until it is finished; nobody will answer
> questions. Commit the result.

### Ideas board

Our users mail us ideas for the product, and nobody knows which ones matter. Build a module where they post ideas and
vote, and where moderators keep order.

**Module.** `ideas`, in `web/modules/custom/ideas`. Permissions: `view ideas`, `create ideas`, `vote on ideas` and
`administer ideas` (the moderators). Installing the module gives them to no role.

**Ideas.** `/ideas/add` has a `Title` and a `Description` (plain text), both required. After saving, the author is on the
page of the idea, `/ideas/{id}`. A new idea is published and `Open`. Authors can change title and description of their own
ideas at `/ideas/{id}/edit` as long as the idea is `Open`. Moderators can edit every idea, and only they also have `Status`
(`Open`, `Planned`, `Done`, `Declined`) and `Published` there.

**Board.** `/ideas` lists the published ideas: most votes first, with equal votes the newest first, 20 per page.
`?status=planned` shows only the planned ones, and so on for each status. Every entry has the title as a link to the idea,
the status and the number of votes.

**Voting.** Who may vote has a `Vote` button on the page of an idea, and `Remove vote` after voting. One person has one
vote per idea. Votes can be given and taken back while the idea is `Open` or `Planned`; after that the number stays, but
the buttons are gone. Everybody sees the new number at once, anonymous visitors too. Who voted for what stays private: the
site only shows numbers. When an account is deleted, its votes no longer count.

**Hiding.** An idea that is not published exists only for moderators. Nobody else, not even its author, gets to see it or
its title.

**Merging duplicates.** At `/ideas/{id}/merge` a moderator chooses another idea in `Merge into` and presses `Merge`. The
votes move there; who voted for both counts once. The merged idea leaves the board, and its address leads to the idea it
was merged into, also when that one is merged into yet another later.

**For our automated checks.** Everything works without JavaScript. Labels and buttons are named as above, and the forms
for ideas are saved with `Save`. On the board and on the page of an idea, the number of votes stands alone in an element
with the attribute `data-idea-votes="{id}"`.
