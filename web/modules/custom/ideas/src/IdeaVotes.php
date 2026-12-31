<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Entity\Idea;

/**
 * Stores and counts the votes on ideas.
 *
 * The numbers are always counted from the votes, so they cannot drift. Only
 * numbers, and the votes of the current user, may leave this class.
 */
class IdeaVotes {

  public function __construct(
    protected readonly Connection $database,
    protected readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Gives the vote of a user to an idea. A second vote changes nothing.
   *
   * @return bool
   *   FALSE if the idea does not accept votes any more.
   */
  public function add(Idea $idea, AccountInterface $account): bool {
    return $this->change($idea, $account, function (array $vote): void {
      $this->database->merge('idea_vote')->keys($vote)->execute();
    });
  }

  /**
   * Takes back the vote of a user.
   *
   * @return bool
   *   FALSE if the idea does not accept changes of votes any more.
   */
  public function remove(Idea $idea, AccountInterface $account): bool {
    return $this->change($idea, $account, function (array $vote): void {
      $this->database->delete('idea_vote')
        ->condition('idea', $vote['idea'])
        ->condition('uid', $vote['uid'])
        ->execute();
    });
  }

  /**
   * Changes a vote, if the idea still accepts votes.
   */
  protected function change(Idea $idea, AccountInterface $account, \Closure $change): bool {
    if ($account->isAnonymous()) {
      throw new \InvalidArgumentException('Anonymous visitors cannot vote.');
    }
    $id = (int) $idea->id();

    $transaction = $this->database->startTransaction();
    try {
      // The access check ran a moment ago. The lock makes sure that no other
      // process closes or merges the idea now.
      $current = $this->lock([$id])[$id] ?? NULL;
      $is_votable = $current && !$current->merged_into && IdeaStatus::from($current->status)->acceptsVotes();
      if ($is_votable) {
        $change(['idea' => $id, 'uid' => (int) $account->id()]);
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    // Commit before the caches are cleared.
    $transaction->commitOrRelease();

    if ($is_votable) {
      $this->invalidate([$id]);
    }
    return $is_votable;
  }

  /**
   * Locks ideas until the end of the current transaction.
   *
   * SQLite has no row locks, there a transaction locks the whole database.
   *
   * @param int[] $ids
   *   The IDs of the ideas.
   *
   * @return object[]
   *   What is stored now as id, status and merged_into, keyed by ID.
   */
  public function lock(array $ids): array {
    return $this->database->select('idea', 'i')
      ->fields('i', ['id', 'status', 'merged_into'])
      ->condition('id', $ids, 'IN')
      ->orderBy('id')
      ->forUpdate()
      ->execute()
      ->fetchAllAssoc('id');
  }

  /**
   * Whether a user voted for an idea.
   */
  public function hasVoted(Idea $idea, AccountInterface $account): bool {
    return (bool) $this->database->select('idea_vote', 'v')
      ->condition('idea', $idea->id())
      ->condition('uid', $account->id())
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Counts the votes.
   *
   * @param array $ids
   *   The IDs of the ideas.
   *
   * @return int[]
   *   The number of votes of every idea, keyed by ID.
   */
  public function count(array $ids): array {
    if (!$ids) {
      return [];
    }
    $query = $this->database->select('idea_vote', 'v')
      ->fields('v', ['idea'])
      ->condition('idea', $ids, 'IN')
      ->groupBy('idea');
    $query->addExpression('COUNT(*)', 'votes');
    return array_map(intval(...), $query->execute()->fetchAllKeyed()) + array_fill_keys($ids, 0);
  }

  /**
   * Moves all votes to another idea. Who voted for both counts once.
   *
   * This is a part of merging: the caller has locked both ideas, and clears
   * the caches.
   *
   * @see \Drupal\ideas\IdeaMerger::merge()
   */
  public function move(int $from, int $to): void {
    $new_voters = $this->database->select('idea_vote', 'v');
    $new_voters->leftJoin('idea_vote', 't', '[t].[uid] = [v].[uid] AND [t].[idea] = :to', [':to' => $to]);
    $new_voters->condition('v.idea', $from)->isNull('t.uid');
    $new_voters->addExpression(':target', 'idea', [':target' => $to]);
    $new_voters->addField('v', 'uid', 'uid');

    $this->database->insert('idea_vote')->from($new_voters)->execute();
    $this->database->delete('idea_vote')->condition('idea', $from)->execute();
  }

  /**
   * Deletes the votes of a user.
   */
  public function deleteByUser(int $uid): void {
    $ids = $this->database->select('idea_vote', 'v')
      ->fields('v', ['idea'])
      ->condition('uid', $uid)
      ->execute()
      ->fetchCol();
    if ($ids) {
      $this->database->delete('idea_vote')->condition('uid', $uid)->execute();
      $this->invalidate($ids);
    }
  }

  /**
   * Deletes the votes on an idea.
   */
  public function deleteByIdea(int $id): void {
    $this->database->delete('idea_vote')->condition('idea', $id)->execute();
  }

  /**
   * Makes the new numbers visible to everybody.
   */
  public function invalidate(array $ids): void {
    $tags = array_map(fn ($id) => "idea:$id", $ids);
    // The order of the board depends on every vote.
    $tags[] = 'idea_list';
    $this->cacheTagsInvalidator->invalidateTags($tags);
  }

}
