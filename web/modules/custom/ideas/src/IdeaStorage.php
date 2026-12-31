<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Session\AccountInterface;

/**
 * Stores ideas and private votes, deriving all counts from the votes table.
 */
final class IdeaStorage {

  public function __construct(
    private readonly Connection $database,
    private readonly CacheTagsInvalidatorInterface $invalidator,
  ) {}

  /**
   * Loads an idea, including unpublished and merged records for access checks.
   */
  public function load(int $id): ?Idea {
    $row = $this->database->select('ideas', 'i')
      ->fields('i')
      ->condition('id', $id)
      ->execute()->fetchObject();
    return $row ? new Idea(
      (int) $row->id,
      (int) $row->uid,
      $row->title,
      $row->description,
      Status::from($row->status),
      (bool) $row->published,
      isset($row->merged_into) ? (int) $row->merged_into : NULL,
    ) : NULL;
  }

  /**
   * Gets one page of published ideas, with serial IDs breaking ties by recency.
   */
  public function board(?Status $status): iterable {
    $query = $this->database->select('ideas', 'i')
      ->condition('i.published', 1)
      ->isNull('i.merged_into');
    if ($status) {
      $query->condition('i.status', $status->value);
    }
    $count = $query->countQuery();
    $query->leftJoin('ideas_vote', 'v', 'v.idea_id = i.id');
    $query->fields('i', ['id', 'title', 'status']);
    $query->addExpression('COUNT(v.uid)', 'votes');
    $query->groupBy('i.id')->groupBy('i.title')->groupBy('i.status');
    $query->orderBy('votes', 'DESC')->orderBy('i.id', 'DESC');
    $pager = $query->extend(PagerSelectExtender::class);
    $pager->setCountQuery($count);
    return $pager->limit(20)->execute();
  }

  /**
   * Lists possible destinations for a moderator, excluding redirects and self.
   */
  public function mergeTargets(int $source): array {
    return $this->database->select('ideas', 'i')
      ->fields('i', ['id', 'title'])
      ->isNull('merged_into')
      ->condition('id', $source, '<>')
      ->orderBy('title')
      ->execute()->fetchAllKeyed();
  }

  /**
   * Creates a published, open idea.
   */
  public function create(AccountInterface $author, string $title, string $description): int {
    $id = (int) $this->database->insert('ideas')
      ->fields([
        'uid' => $author->id(),
        'title' => $title,
        'description' => $description,
      ])->execute();
    // Like a new content entity, this URL may have a cached 404.
    $this->invalidator->invalidateTags(['ideas_list', 'ideas:' . $id, '4xx-response']);
    return $id;
  }

  /**
   * Updates an idea if the account still has edit access.
   */
  public function edit(int $id, AccountInterface $account, string $title, string $description, ?Status $status = NULL, ?bool $published = NULL): bool {
    return $this->withLockedIdeas([$id], function (Idea $idea) use ($account, $title, $description, $status, $published) {
      if (!$idea->canEdit($account)) {
        return FALSE;
      }
      $fields = ['title' => $title, 'description' => $description];
      if ($account->hasPermission('administer ideas')) {
        $fields['status'] = ($status ?? $idea->status)->value;
        $fields['published'] = (int) ($published ?? $idea->published);
      }
      $this->database->update('ideas')->fields($fields)
        ->condition('id', $idea->id)->execute();
      return TRUE;
    });
  }

  /**
   * Counts all votes or checks for one account's vote.
   */
  public function countVotes(int $id, ?int $uid = NULL): int {
    $query = $this->database->select('ideas_vote', 'v')->condition('idea_id', $id);
    if ($uid !== NULL) {
      $query->condition('uid', $uid);
    }
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Sets an explicit vote state so repeated submissions are idempotent.
   */
  public function setVote(int $id, AccountInterface $account, bool $vote): bool {
    return $this->withLockedIdeas([$id], function (Idea $idea) use ($account, $vote) {
      if (!$idea->canVote($account)) {
        return FALSE;
      }
      $uid = (int) $account->id();
      if ($vote) {
        // Serialize with account deletion, even for an in-flight request.
        $exists = $this->database->select('users', 'u')->fields('u', ['uid'])
          ->condition('uid', $uid)->forUpdate()->execute()->fetchField();
        if (!$exists) {
          return FALSE;
        }
        $this->database->upsert('ideas_vote')
          ->key(['idea_id', 'uid'])
          ->fields(['idea_id' => $idea->id, 'uid' => $uid])
          ->execute();
      }
      else {
        $this->database->delete('ideas_vote')
          ->condition('idea_id', $idea->id)
          ->condition('uid', $uid)->execute();
      }
      return TRUE;
    });
  }

  /**
   * Removes a deleted account's votes, including those on closed ideas.
   */
  public function removeAccountVotes(int $uid): void {
    if ($this->database->delete('ideas_vote')->condition('uid', $uid)->execute()) {
      // A concurrent merge can change which ideas lost a vote.
      $this->invalidator->invalidateTags(['ideas_list', 'ideas_votes']);
    }
  }

  /**
   * Unions votes and turns the source into a redirect in one transaction.
   */
  public function merge(int $source, int $target): bool {
    if ($source === $target) {
      return FALSE;
    }
    return $this->withLockedIdeas([$source, $target], function (Idea $from, Idea $to) {
      // Only roots can be merged, so a redirect cycle cannot be introduced.
      if ($from->mergedInto !== NULL || $to->mergedInto !== NULL) {
        return FALSE;
      }

      // Remove overlaps first, then move the remaining rows in place. No
      // account's vote can be recreated if it is concurrently deleted.
      $duplicates = $this->database->select('ideas_vote', 's');
      $duplicates->join('ideas_vote', 't', 't.uid = s.uid');
      $uids = $duplicates->fields('s', ['uid'])
        ->condition('s.idea_id', $from->id)
        ->condition('t.idea_id', $to->id)
        ->execute()->fetchCol();
      foreach (array_chunk($uids, 500) as $chunk) {
        $this->database->delete('ideas_vote')
          ->condition('idea_id', $from->id)
          ->condition('uid', $chunk, 'IN')->execute();
      }
      $this->database->update('ideas_vote')->fields(['idea_id' => $to->id])
        ->condition('idea_id', $from->id)->execute();
      $this->database->update('ideas')->fields(['merged_into' => $to->id])
        ->condition('id', $from->id)->execute();
      return TRUE;
    });
  }

  /**
   * Serializes changes and rechecks current records after acquiring locks.
   *
   * Take write locks in ID order to avoid opposing merges deadlocking. The
   * no-op update also locks SQLite before any read (it ignores FOR UPDATE).
   */
  private function withLockedIdeas(array $ids, callable $operation): bool {
    $transaction = $this->database->startTransaction();
    try {
      $ordered = $ids;
      sort($ordered, SORT_NUMERIC);
      foreach ($ordered as $id) {
        $this->database->update('ideas')->expression('id', 'id')
          ->condition('id', $id)->execute();
      }
      $ideas = array_map($this->load(...), $ids);
      if (in_array(NULL, $ideas, TRUE) || !$operation(...$ideas)) {
        $transaction->rollBack();
        return FALSE;
      }
      $this->invalidate(...$ids);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $transaction->commitOrRelease();
    return TRUE;
  }

  /**
   * Expires the affected pages and every sort/filter variation of the board.
   */
  private function invalidate(int ...$ids): void {
    $tags = ['ideas_list'];
    foreach ($ids as $id) {
      $tags[] = 'ideas:' . $id;
    }
    $this->invalidator->invalidateTags($tags);
  }

}
