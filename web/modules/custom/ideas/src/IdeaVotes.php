<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\ideas\Entity\Idea;

/**
 * Keeps the votes, and moves them when ideas are merged.
 *
 * Nothing here checks what a user is allowed to do, that is up to the access
 * control handler of the ideas.
 */
class IdeaVotes {

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Counts the votes of an idea.
   */
  public function count(int $idea_id): int {
    return (int) $this->database->select('idea_vote', 'v')
      ->condition('v.idea_id', $idea_id)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Whether a user voted for an idea.
   */
  public function hasVoted(int $idea_id, int $uid): bool {
    return (bool) $this->database->select('idea_vote', 'v')
      ->fields('v', ['uid'])
      ->condition('v.idea_id', $idea_id)
      ->condition('v.uid', $uid)
      ->execute()
      ->fetchField();
  }

  /**
   * Gives the vote of a user to an idea. A second vote changes nothing.
   *
   * @return bool
   *   FALSE when the idea does not take votes (any more).
   */
  public function add(int $idea_id, int $uid): bool {
    return $this->change($idea_id, function () use ($idea_id, $uid): void {
      try {
        $this->database->insert('idea_vote')
          ->fields(['idea_id' => $idea_id, 'uid' => $uid])
          ->execute();
      }
      catch (IntegrityConstraintViolationException) {
        // This person voted already, maybe in a request at the same time.
      }
    });
  }

  /**
   * Takes back the vote of a user for an idea.
   *
   * @return bool
   *   FALSE when the votes of the idea cannot be changed (any more).
   */
  public function remove(int $idea_id, int $uid): bool {
    return $this->change($idea_id, function () use ($idea_id, $uid): void {
      $this->database->delete('idea_vote')
        ->condition('idea_id', $idea_id)
        ->condition('uid', $uid)
        ->execute();
    });
  }

  /**
   * Merges an idea into another one.
   *
   * @return bool
   *   FALSE when one of the ideas is gone or was merged in the meantime.
   */
  public function merge(Idea $idea, Idea $target): bool {
    $id = (int) $idea->id();
    $target_id = (int) $target->id();
    if ($id === $target_id) {
      return FALSE;
    }

    $transaction = $this->database->startTransaction();
    try {
      // Only ideas that are not merged can be merged or merged into. So there
      // are never circles of merged ideas.
      $rows = $this->lock([$id, $target_id]);
      if (count($rows) !== 2 || array_filter(array_column($rows, 'merged_into'))) {
        $transaction->commitOrRelease();
        return FALSE;
      }

      // Who voted for both counts once.
      $votes = $this->database->select('idea_vote', 'v');
      $votes->leftJoin('idea_vote', 't', '[t].[uid] = [v].[uid] AND [t].[idea_id] = :target', [':target' => $target_id]);
      $votes->addExpression(':new', 'idea_id', [':new' => $target_id]);
      $votes->addField('v', 'uid', 'uid');
      $votes->condition('v.idea_id', $id)->isNull('t.uid');
      $this->database->insert('idea_vote')->from($votes)->execute();
      $this->database->delete('idea_vote')->condition('idea_id', $id)->execute();

      // Somebody may have edited the idea since it was loaded.
      $this->entityTypeManager->getStorage('idea')->loadUnchanged($id)
        ->set('merged_into', $target_id)
        ->save();
      $transaction->commitOrRelease();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    $this->invalidate([$id, $target_id]);
    return TRUE;
  }

  /**
   * Deletes all votes for the given ideas.
   *
   * @param int[] $idea_ids
   *   The IDs of the ideas, which are being deleted.
   */
  public function deleteByIdeas(array $idea_ids): void {
    if ($idea_ids) {
      $this->database->delete('idea_vote')->condition('idea_id', $idea_ids, 'IN')->execute();
    }
  }

  /**
   * Deletes all votes of a user.
   */
  public function deleteByUser(int $uid): void {
    $idea_ids = $this->database->select('idea_vote', 'v')
      ->fields('v', ['idea_id'])
      ->condition('v.uid', $uid)
      ->execute()
      ->fetchCol();
    if ($idea_ids) {
      $this->database->delete('idea_vote')->condition('uid', $uid)->execute();
      $this->invalidate($idea_ids);
    }
  }

  /**
   * Changes the votes of an idea, if they can be changed.
   */
  protected function change(int $idea_id, \Closure $change): bool {
    $transaction = $this->database->startTransaction();
    try {
      // The idea stays locked until the end: a vote that comes in while the
      // idea is being merged would be lost otherwise.
      $row = $this->lock([$idea_id])[$idea_id] ?? NULL;
      if (!$row || $row->merged_into || !IdeaStatus::from($row->status)->isVotable()) {
        $transaction->commitOrRelease();
        return FALSE;
      }
      $change();
      $transaction->commitOrRelease();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    $this->invalidate([$idea_id]);
    return TRUE;
  }

  /**
   * Locks ideas until the end of the transaction and reads their current state.
   *
   * @return object[]
   *   The rows that exist, keyed by ID.
   */
  protected function lock(array $idea_ids): array {
    // SQLite ignores FOR UPDATE, it has one writing transaction at a time.
    return $this->database->select('idea', 'i')
      ->fields('i', ['id', 'status', 'merged_into'])
      ->condition('i.id', $idea_ids, 'IN')
      ->orderBy('i.id')
      ->forUpdate()
      ->execute()
      ->fetchAllAssoc('id');
  }

  /**
   * Makes the new numbers visible everywhere, also in the page cache.
   */
  protected function invalidate(array $idea_ids): void {
    $tags = array_map(static fn ($id): string => 'idea:' . $id, $idea_ids);
    $this->cacheTagsInvalidator->invalidateTags([...$tags, 'idea_list']);
  }

}
