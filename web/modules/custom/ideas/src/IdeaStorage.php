<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Session\AccountInterface;

/**
 * Stores ideas and their votes without exposing voter records as resources.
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
    $row = $this->database->select('ideas_idea', 'i')
      ->fields('i')
      ->condition('id', $id)
      ->execute()->fetchObject();
    return $row ? new Idea(
      (int) $row->id,
      (int) $row->uid,
      $row->title,
      $row->description,
      $row->status,
      (bool) $row->published,
      isset($row->merged_into) ? (int) $row->merged_into : NULL,
    ) : NULL;
  }

  /**
   * Lists published ideas. Serial IDs also break ties within the same second.
   */
  public function board(?string $status): iterable {
    $query = $this->database->select('ideas_idea', 'i')
      ->condition('i.published', 1)
      ->isNull('i.merged_into');
    if ($status !== NULL) {
      $query->condition('i.status', $status);
    }
    $count = $query->countQuery();
    $query->leftJoin('ideas_vote', 'v', 'v.idea_id = i.id');
    $query->fields('i', ['id', 'title', 'status']);
    $query->addExpression('COUNT(v.uid)', 'votes');
    $query->groupBy('i.id')->groupBy('i.title')->groupBy('i.status');
    $pager = $query->orderBy('votes', 'DESC')->orderBy('i.id', 'DESC')
      ->extend(PagerSelectExtender::class)->limit(20);
    $pager->setCountQuery($count);
    return $pager->execute();
  }

  /**
   * Returns merge destinations for the moderator form.
   */
  public function destinations(int $source): array {
    return $this->database->select('ideas_idea', 'i')
      ->fields('i', ['id', 'title'])
      ->isNull('merged_into')
      ->condition('id', $source, '<>')
      ->orderBy('title')
      ->execute()->fetchAllKeyed();
  }

  /**
   * Creates a published, open idea.
   */
  public function create(int $uid, string $title, string $description): int {
    $id = (int) $this->database->insert('ideas_idea')->fields([
      'uid' => $uid,
      'title' => $title,
      'description' => $description,
    ])->execute();
    $this->invalidate($id);
    return $id;
  }

  /**
   * Rechecks author access under lock and limits moderation to administrators.
   */
  public function edit(int $id, AccountInterface $account, string $title, string $description, ?string $status, bool $published): bool {
    return $this->change([$id], function () use ($id, $account, $title, $description, $status, $published) {
      if (!$this->load($id)?->canEdit($account)) {
        return FALSE;
      }
      $fields = ['title' => $title, 'description' => $description];
      if ($account->hasPermission('administer ideas')) {
        if (!isset(Idea::statuses()[$status])) {
          return FALSE;
        }
        $fields['status'] = $status;
        $fields['published'] = (int) $published;
      }
      $this->database->update('ideas_idea')->fields($fields)
        ->condition('id', $id)->execute();
      return TRUE;
    });
  }

  /**
   * Counts all votes on an idea, or just the current voter's.
   */
  public function countVotes(int $id, ?int $uid = NULL): int {
    $query = $this->database->select('ideas_vote', 'v')->condition('idea_id', $id);
    if ($uid !== NULL) {
      $query->condition('uid', $uid);
    }
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Sets an explicit vote state so replaying a request is idempotent.
   */
  public function setVote(int $id, AccountInterface $account, bool $vote): bool {
    return $this->change([$id], function () use ($id, $account, $vote) {
      if (!$this->load($id)?->canVote($account)) {
        return FALSE;
      }
      $uid = (int) $account->id();
      if ($vote) {
        // Serialize with account deletion, even for an in-flight request.
        if (!$this->database->select('users', 'u')->fields('u', ['uid'])
          ->condition('uid', $uid)->forUpdate()->execute()->fetchField()) {
          return FALSE;
        }
        $this->database->upsert('ideas_vote')
          ->key(['idea_id', 'uid'])
          ->fields(['idea_id' => $id, 'uid' => $uid])->execute();
      }
      else {
        $this->database->delete('ideas_vote')
          ->condition('idea_id', $id)->condition('uid', $uid)->execute();
      }
      return TRUE;
    });
  }

  /**
   * Removes votes in the user deletion transaction, including closed ideas.
   */
  public function deleteVotes(int $uid): void {
    $ids = $this->database->select('ideas_vote', 'v')
      ->fields('v', ['idea_id'])->condition('uid', $uid)
      ->forUpdate()->execute()->fetchCol();
    if ($ids) {
      $this->database->delete('ideas_vote')->condition('uid', $uid)->execute();
      $this->invalidate(...array_map('intval', $ids));
    }
  }

  /**
   * Moves only votes missing at the destination and retains the old address.
   */
  public function merge(int $source, int $target): bool {
    if ($source === $target) {
      return FALSE;
    }
    return $this->change([$source, $target], function () use ($source, $target) {
      // Only current, distinct roots can be joined. This prevents cycles,
      // including when two moderators submit opposite merges concurrently.
      $roots = $this->database->select('ideas_idea', 'i')
        ->condition('id', [$source, $target], 'IN')->isNull('merged_into')
        ->countQuery()->execute()->fetchField();
      if ((int) $roots !== 2) {
        return FALSE;
      }
      $missing = $this->database->select('ideas_vote', 's');
      // Lock the accounts as we copy, just as when adding an individual vote.
      // A concurrent deletion must either run first or remove the moved vote.
      $missing->innerJoin('users', 'u', 'u.uid = s.uid');
      $missing->forUpdate();
      $missing->leftJoin('ideas_vote', 't', 't.uid = s.uid AND t.idea_id = :target', [':target' => $target]);
      $missing->fields('s', ['uid'])->condition('s.idea_id', $source)->isNull('t.uid');
      $missing->addExpression(':destination', 'idea_id', [':destination' => $target]);
      $this->database->insert('ideas_vote')->from($missing)->execute();
      $this->database->delete('ideas_vote')->condition('idea_id', $source)->execute();
      $this->database->update('ideas_idea')->fields(['merged_into' => $target])
        ->condition('id', $source)->execute();
      return TRUE;
    });
  }

  /**
   * Locks affected ideas in ID order, then checks and changes their state.
   *
   * A write before the first read takes a write lock even on SQLite, where
   * SELECT FOR UPDATE is ignored. On InnoDB only the selected rows are locked.
   */
  private function change(array $ids, callable $operation): bool {
    sort($ids, SORT_NUMERIC);
    $transaction = $this->database->startTransaction();
    try {
      foreach ($ids as $id) {
        $this->database->update('ideas_idea')->expression('published', '[published]')
          ->condition('id', $id)->execute();
      }
      $changed = $operation();
      if ($changed) {
        // Core delays tag invalidation until the transaction commits.
        $this->invalidate(...$ids);
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $transaction->commitOrRelease();
    return $changed;
  }

  /**
   * Invalidates every page of the board and only affected idea pages.
   */
  private function invalidate(int ...$ids): void {
    $tags = ['ideas:board'];
    foreach ($ids as $id) {
      $tags[] = "ideas:$id";
    }
    $this->invalidator->invalidateTags($tags);
  }

}
