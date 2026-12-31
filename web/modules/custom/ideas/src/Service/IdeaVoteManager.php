<?php

declare(strict_types=1);

namespace Drupal\ideas\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Entity\IdeaInterface;

/**
 * Manages atomic, concurrent-safe voting on Idea entities.
 */
class IdeaVoteManager {

  /**
   * Chunk size for recounting affected ideas during user deletion.
   */
  private const int USER_DELETE_CHUNK_SIZE = 200;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Checks whether an account has an active vote on the given idea.
   */
  public function hasVoted(int $idea_id, AccountInterface $account): bool {
    $uid = (int) $account->id();
    if ($idea_id <= 0 || $account->isAnonymous() || $uid <= 0) {
      return FALSE;
    }

    return (bool) $this->database->select('ideas_vote', 'v')
      ->fields('v', ['idea_id'])
      ->condition('v.idea_id', $idea_id)
      ->condition('v.uid', $uid)
      ->range(0, 1)
      ->execute()
      ->fetchField();
  }

  /**
   * Checks whether an account is allowed to cast or remove a vote on an idea.
   */
  public function canVote(IdeaInterface $idea, AccountInterface $account): bool {
    $idea_id = $idea->id() !== NULL ? (int) $idea->id() : 0;
    $uid = (int) $account->id();

    return $idea_id > 0
      && $account->isAuthenticated()
      && $uid > 0
      && $account->hasPermission('vote on ideas')
      && $idea->isPublished()
      && !$idea->isMerged()
      && $idea->isVotable();
  }

  /**
   * Records a vote for an account on a votable idea.
   *
   * @return bool
   *   TRUE if a new vote was recorded, FALSE if disallowed or already voted.
   */
  public function vote(IdeaInterface $idea, AccountInterface $account): bool {
    if (!$this->canVote($idea, $account)) {
      return FALSE;
    }

    $idea_id = (int) $idea->id();
    $uid = (int) $account->id();

    $transaction = $this->database->startTransaction();
    try {
      // Write-first conditional update locks the idea row and verifies fresh
      // DB state so concurrent status/publish/merge changes cannot be raced.
      $affected = $this->database->update('idea')
        ->expression('vote_count', 'vote_count + 1')
        ->condition('id', $idea_id)
        ->condition('published', 1)
        ->isNull('merged_into')
        ->condition('status', IdeaInterface::VOTABLE_STATUSES, 'IN')
        ->execute();

      if ((int) $affected === 0) {
        $transaction->commitOrRelease();
        unset($transaction);
        return FALSE;
      }

      $this->database->insert('ideas_vote')
        ->fields([
          'idea_id' => $idea_id,
          'uid' => $uid,
          'created' => $this->time->getRequestTime(),
        ])
        ->execute();

      $this->registerPostCommitInvalidation([$idea_id]);
      $transaction->commitOrRelease();
      unset($transaction);
      return TRUE;
    }
    catch (IntegrityConstraintViolationException) {
      // Duplicate vote race hits the composite primary key; undo increment.
      $transaction->rollBack();
      unset($transaction);
      return FALSE;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      unset($transaction);
      throw $e;
    }
  }

  /**
   * Removes an account's vote from a votable idea.
   *
   * @return bool
   *   TRUE if an existing vote was removed, FALSE if disallowed or not voted.
   */
  public function unvote(IdeaInterface $idea, AccountInterface $account): bool {
    if (!$this->canVote($idea, $account)) {
      return FALSE;
    }

    $idea_id = (int) $idea->id();
    $uid = (int) $account->id();

    $transaction = $this->database->startTransaction();
    try {
      // Guard vote_count > 0 so MariaDB TRADITIONAL mode never raises an
      // unsigned integer underflow error before the DELETE check runs.
      $affected = $this->database->update('idea')
        ->expression('vote_count', 'vote_count - 1')
        ->condition('id', $idea_id)
        ->condition('published', 1)
        ->isNull('merged_into')
        ->condition('status', IdeaInterface::VOTABLE_STATUSES, 'IN')
        ->condition('vote_count', 0, '>')
        ->execute();

      if ((int) $affected === 0) {
        $transaction->commitOrRelease();
        unset($transaction);
        return FALSE;
      }

      $deleted = $this->database->delete('ideas_vote')
        ->condition('idea_id', $idea_id)
        ->condition('uid', $uid)
        ->execute();

      if ((int) $deleted === 0) {
        $transaction->rollBack();
        unset($transaction);
        return FALSE;
      }

      $this->registerPostCommitInvalidation([$idea_id]);
      $transaction->commitOrRelease();
      unset($transaction);
      return TRUE;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      unset($transaction);
      throw $e;
    }
  }

  /**
   * Removes all votes cast by a user and recounts every affected idea.
   *
   * Covers Open, Planned, Done, Declined, and merged target ideas so deleted
   * accounts leave zero lingering vote rows or stale counts.
   *
   * @param int $uid
   *   The user ID whose votes should be removed.
   *
   * @return int[]
   *   Ascending list of affected idea IDs.
   */
  public function removeVotesForUser(int $uid): array {
    if ($uid <= 0) {
      return [];
    }

    $transaction = $this->database->startTransaction();
    try {
      $affected_ids = [];
      $pending_target_ids = [];
      $checked_empty = [];

      while (TRUE) {
        if ($pending_target_ids !== []) {
          ksort($pending_target_ids, SORT_NUMERIC);
          $id_chunk = array_slice($pending_target_ids, 0, self::USER_DELETE_CHUNK_SIZE);
          foreach ($id_chunk as $id) {
            unset($pending_target_ids[$id]);
          }
        }
        else {
          $query = $this->database->select('ideas_vote', 'v')
            ->fields('v', ['idea_id'])
            ->condition('v.uid', $uid)
            ->orderBy('v.idea_id', 'ASC')
            ->range(0, self::USER_DELETE_CHUNK_SIZE);
          if ($checked_empty !== []) {
            $query->condition('v.idea_id', array_values($checked_empty), 'NOT IN');
          }
          $id_chunk = array_map('intval', $query->execute()->fetchCol());
          if ($id_chunk === []) {
            break;
          }
        }

        // Lock {idea} rows first in ascending ID order to match vote(),
        // unvote(), and merge() lock ordering and avoid InnoDB deadlocks.
        $locked_ideas = $this->database->select('idea', 'i')
          ->fields('i', ['id', 'merged_into'])
          ->condition('i.id', $id_chunk, 'IN')
          ->orderBy('i.id', 'ASC')
          ->forUpdate()
          ->execute()
          ->fetchAllKeyed();

        // Re-check {ideas_vote} via a current read after locking {idea}.
        $present_ids = array_map(
          'intval',
          $this->database->select('ideas_vote', 'v')
            ->fields('v', ['idea_id'])
            ->condition('v.uid', $uid)
            ->condition('v.idea_id', $id_chunk, 'IN')
            ->orderBy('v.idea_id', 'ASC')
            ->forUpdate()
            ->execute()
            ->fetchCol(),
        );

        if ($present_ids !== []) {
          // Decrement via current-read arithmetic so concurrent votes by other
          // users are never overwritten under MariaDB REPEATABLE READ.
          $this->database->update('idea')
            ->expression('vote_count', '[vote_count] - 1')
            ->condition('id', $present_ids, 'IN')
            ->condition('vote_count', 0, '>')
            ->execute();

          $this->database->delete('ideas_vote')
            ->condition('uid', $uid)
            ->condition('idea_id', $present_ids, 'IN')
            ->execute();

          foreach ($present_ids as $present_id) {
            $affected_ids[$present_id] = $present_id;
          }
        }

        foreach (array_diff($id_chunk, $present_ids) as $missing_id) {
          $checked_empty[$missing_id] = $missing_id;
          if (!empty($locked_ideas[$missing_id])) {
            $target_id = (int) $locked_ideas[$missing_id];
            if ($target_id > 0 && !isset($checked_empty[$target_id])) {
              $pending_target_ids[$target_id] = $target_id;
            }
          }
        }
      }

      if ($affected_ids === []) {
        $transaction->commitOrRelease();
        unset($transaction);
        return [];
      }

      ksort($affected_ids, SORT_NUMERIC);
      $affected_ids = array_values($affected_ids);

      $this->registerPostCommitInvalidation($affected_ids);
      $transaction->commitOrRelease();
      unset($transaction);
      return $affected_ids;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      unset($transaction);
      throw $e;
    }
  }

  /**
   * Schedules entity cache reset and tag invalidation after root DB commit.
   *
   * @param int[] $idea_ids
   *   Affected idea entity IDs.
   */
  private function registerPostCommitInvalidation(array $idea_ids): void {
    $this->database->transactionManager()->addPostTransactionCallback(
      function (bool $success) use ($idea_ids): void {
        if (!$success) {
          return;
        }
        $this->entityTypeManager->getStorage('idea')->resetCache($idea_ids);
        $tags = ['idea_list'];
        foreach ($idea_ids as $idea_id) {
          $tags[] = 'idea:' . $idea_id;
        }
        $this->cacheTagsInvalidator->invalidateTags($tags);
      }
    );
  }

}
