# Ideas

A board at `/ideas` where people post ideas for the product and vote on them. Moderators set the status, hide ideas and
merge duplicates. Installing the module gives its permissions to no role: do that at `/admin/people/permissions/module/ideas`.

How it works:

- An idea is a content entity (`idea`). All rules are in `IdeaAccessControlHandler`, so they hold for the pages and for
  JSON:API alike. `votes` is a read-only number there; voting and merging are only possible on the site.
- Votes are rows in the table `idea_vote`, written only by the service `IdeaVotes`. They are not entities, because who
  voted for what is private. They are counted when needed; there is no stored number that could go wrong.
- A vote invalidates the cache tags of the idea and of the list, so the page cache shows the new number at once.
- Merging sets `merged_into`. The address of a merged idea redirects to the end of that chain.
- Cancelling an account treats its ideas like other content: kept, unpublished, made anonymous or deleted, as chosen.
