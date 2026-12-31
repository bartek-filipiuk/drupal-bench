<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Writes votes and keeps the number of votes of every idea exact.
 *
 * Many processes vote at once, so what is allowed is decided from rows locked
 * in the same transaction, never from a loaded idea. Locks are taken in one
 * order: the account, the ideas by id, the votes.
 *
 * Permissions are not checked here.
 *
 * @see \Drupal\ideas\IdeaAccessControlHandler
 */
class IdeaVoting {

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Gives the vote of a person to an idea; a second time changes nothing.
   *
   * @return bool
   *   FALSE when voting on the idea is closed or the account does not exist.
   */
  public function vote(int $idea_id, int $uid): bool {
    return $this->inTransaction(function () use ($idea_id, $uid): bool {
      // An account that is being deleted cannot leave a vote behind: either the
      // deletion waits for this vote and removes it, or the row is gone here.
      // Anonymous visitors have a row too.
      if ($uid === 0 || !$this->lockAccount($uid) || !$this->lockOpenIdea($idea_id)) {
        return FALSE;
      }
      try {
        $this->database->insert('idea_vote')->fields(['idea_id' => $idea_id, 'uid' => $uid])->execute();
      }
      catch (IntegrityConstraintViolationException) {
        // The person has voted already.
      }
      $this->recount([$idea_id]);
      return TRUE;
    });
  }

  /**
   * Takes the vote of a person back; without a vote nothing changes.
   *
   * @return bool
   *   FALSE when voting on the idea is closed.
   */
  public function unvote(int $idea_id, int $uid): bool {
    return $this->inTransaction(function () use ($idea_id, $uid): bool {
      if (!$this->lockOpenIdea($idea_id)) {
        return FALSE;
      }
      $this->database->delete('idea_vote')->condition('idea_id', $idea_id)->condition('uid', $uid)->execute();
      $this->recount([$idea_id]);
      return TRUE;
    });
  }

  /**
   * Whether the person has voted for the idea.
   */
  public function hasVoted(int $idea_id, int $uid): bool {
    return (bool) $this->database->select('idea_vote', 'v')
      ->fields('v', ['uid'])
      ->condition('idea_id', $idea_id)
      ->condition('uid', $uid)
      ->execute()?->fetchField();
  }

  /**
   * Merges an idea into another one, which gets its votes.
   *
   * Ideas that were merged into the source follow it, so that a target is never
   * merged itself and every old address leads on in one step.
   *
   * @return bool
   *   FALSE when both are the same, one does not exist or is merged already.
   */
  public function merge(int $source_id, int $target_id): bool {
    if ($source_id === $target_id) {
      return FALSE;
    }
    $storage = $this->entityTypeManager->getStorage('idea');
    // Outside the transaction: with REPEATABLE READ this read would decide what
    // the ones after the locks see. It only serves the order of the locks.
    $merged = $this->database->select('idea', 'i')->fields('i', ['id'])->condition('merged_into', $source_id)->execute()?->fetchCol() ?? [];

    return $this->inTransaction(function () use ($source_id, $target_id, $storage, $merged): bool {
      $ideas = $this->database->select('idea', 'i')
        ->fields('i', ['id', 'merged_into'])
        ->condition('id', [$source_id, $target_id, ...$merged], 'IN')
        ->orderBy('id');
      $ideas->forUpdate();
      $not_merged = array_keys($ideas->execute()?->fetchAllKeyed() ?? [], NULL, TRUE);
      if (array_diff([$source_id, $target_id], $not_merged)) {
        return FALSE;
      }

      $voters = $this->database->select('idea_vote', 't')->fields('t', ['uid'])->condition('idea_id', $target_id);
      $votes = $this->database->select('idea_vote', 'v')
        ->fields('v', ['uid'])
        ->condition('idea_id', $source_id)
        ->condition('uid', $voters, 'NOT IN');
      $votes->addExpression(':target_id', 'idea_id', [':target_id' => $target_id]);
      $this->database->insert('idea_vote')->from($votes)->execute();
      $this->database->delete('idea_vote')->condition('idea_id', $source_id)->execute();

      // Read again: one more may have been merged before the source was locked.
      $followers = $this->database->select('idea', 'i')->fields('i', ['id'])->condition('merged_into', $source_id)->orderBy('id');
      $followers->forUpdate();
      $ids = [$source_id, ...$followers->execute()?->fetchCol() ?? []];
      $storage->resetCache($ids);
      /** @var \Drupal\ideas\Entity\Idea $idea */
      foreach ($storage->loadMultiple($ids) as $idea) {
        $idea->set('merged_into', $target_id)->save();
      }
      $this->recount([$source_id, $target_id]);
      return TRUE;
    });
  }

  /**
   * Removes all votes of a deleted account, also from closed ideas.
   */
  public function deleteVotesOfUser(int $uid): void {
    $this->inTransaction(function () use ($uid): bool {
      // The first read does not lock, because ideas are locked before votes. It
      // may be out of date, so locking reads follow until nothing is left.
      $locking = FALSE;
      do {
        $votes = $this->database->select('idea_vote', 'v')->fields('v', ['idea_id'])->condition('uid', $uid)->orderBy('idea_id');
        if ($locking) {
          $votes->forUpdate();
        }
        $found = $votes->execute()?->fetchCol() ?? [];
        foreach (array_chunk($found, 500) as $ids) {
          $ideas = $this->database->select('idea', 'i')->fields('i', ['id'])->condition('id', $ids, 'IN')->orderBy('id');
          $ideas->forUpdate();
          $ideas->execute()?->fetchCol();
          $this->database->delete('idea_vote')->condition('uid', $uid)->condition('idea_id', $ids, 'IN')->execute();
          $this->recount($ids);
        }
        $done = $locking && !$found;
        $locking = TRUE;
      } while (!$done);
      return TRUE;
    });
  }

  /**
   * Locks an account until the end of the transaction of the caller.
   *
   * @return bool
   *   Whether the account exists.
   */
  public function lockAccount(int $uid): bool {
    $query = $this->database->select('users', 'u')->fields('u', ['uid'])->condition('uid', $uid);
    $query->forUpdate();
    return (bool) $query->execute()?->fetchField();
  }

  /**
   * Locks an idea until the end of the transaction, if it takes votes.
   *
   * @return bool
   *   Whether the idea exists and voting on it is open.
   */
  private function lockOpenIdea(int $idea_id): bool {
    $query = $this->database->select('idea', 'i')
      ->fields('i', ['id'])
      ->condition('id', $idea_id)
      ->condition('published', 1)
      ->condition('status', ['open', 'planned'], 'IN')
      ->isNull('merged_into');
    $query->forUpdate();
    return (bool) $query->execute()?->fetchField();
  }

  /**
   * Sets the number of votes from the existing votes.
   *
   * The caller has locked the ideas. Without that, parallel votes on one idea
   * deadlock with REPEATABLE READ.
   *
   * @param array<int|string> $ids
   *   The ids of the ideas.
   */
  private function recount(array $ids): void {
    $this->database->update('idea')
      ->expression('votes', '(SELECT COUNT(*) FROM {idea_vote} [v] WHERE [v].[idea_id] = {idea}.[id])')
      ->condition('id', $ids, 'IN')
      ->execute();
    $this->entityTypeManager->getStorage('idea')->resetCache($ids);
    // Core holds the tags back until the transaction is committed.
    $this->cacheTagsInvalidator->invalidateTags(Cache::mergeTags(Cache::buildTags('idea', $ids), ['idea_list']));
  }

  /**
   * Runs the work in one transaction and returns its result.
   *
   * @param \Closure(): bool $work
   *   The work.
   */
  private function inTransaction(\Closure $work): bool {
    $transaction = $this->database->startTransaction();
    try {
      $result = $work();
      $transaction->commitOrRelease();
      return $result;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

}
