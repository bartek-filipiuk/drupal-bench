<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Stores and counts the votes on ideas.
 *
 * Nothing here tells who voted for what, except whether one given person did,
 * which is only meant for that person.
 */
class IdeaVotes {

  public function __construct(
    protected readonly Connection $database,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Gives the vote of a person to an idea.
   *
   * @return bool
   *   FALSE if the idea does not take votes (any more).
   */
  public function add(int $idea_id, int $uid): bool {
    return $this->change($idea_id, function () use ($idea_id, $uid): void {
      $this->database->merge('idea_vote')
        ->keys(['idea_id' => $idea_id, 'uid' => $uid])
        ->execute();
    });
  }

  /**
   * Takes back the vote of a person.
   *
   * @return bool
   *   FALSE if the votes of the idea can not be changed (any more).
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
   * Whether a person voted for an idea.
   */
  public function has(int $idea_id, int $uid): bool {
    return (bool) $this->database->select('idea_vote', 'v')
      ->condition('idea_id', $idea_id)
      ->condition('uid', $uid)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Counts the votes of an idea.
   */
  public function count(int $idea_id): int {
    return (int) $this->database->select('idea_vote', 'v')
      ->condition('idea_id', $idea_id)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Moves all votes from one idea to another, one per person.
   */
  public function move(int $from_id, int $to_id): void {
    $already_there = $this->database->select('idea_vote', 't')
      ->fields('t', ['uid'])
      ->condition('t.idea_id', $to_id);
    $votes = $this->database->select('idea_vote', 'v')
      ->fields('v', ['uid'])
      ->condition('v.idea_id', $from_id)
      ->condition('v.uid', $already_there, 'NOT IN');
    $votes->addExpression(':to_id', 'idea_id', [':to_id' => $to_id]);
    $this->database->insert('idea_vote')->from($votes)->execute();
    $this->database->delete('idea_vote')->condition('idea_id', $from_id)->execute();
    $this->resetIdeas([$from_id, $to_id]);
  }

  /**
   * Deletes all votes of a person.
   */
  public function deleteByUser(int $uid): void {
    $idea_ids = $this->database->select('idea_vote', 'v')
      ->fields('v', ['idea_id'])
      ->condition('uid', $uid)
      ->execute()
      ->fetchCol();
    if ($idea_ids) {
      $this->database->delete('idea_vote')->condition('uid', $uid)->execute();
      $this->resetIdeas($idea_ids);
    }
  }

  /**
   * Deletes all votes of ideas that are deleted.
   *
   * @param int[] $idea_ids
   *   The IDs of the ideas.
   */
  public function deleteByIdeas(array $idea_ids): void {
    if ($idea_ids) {
      $this->database->delete('idea_vote')->condition('idea_id', $idea_ids, 'IN')->execute();
    }
  }

  /**
   * Changes the votes of an idea, if it takes votes.
   *
   * The row of the idea stays locked meanwhile. So no vote can get lost on an
   * idea that is closed or merged by somebody else at the same time.
   */
  protected function change(int $idea_id, callable $change): bool {
    $transaction = $this->database->startTransaction();
    try {
      $idea = $this->database->select('idea', 'i')
        ->fields('i', ['state', 'merged_into'])
        ->condition('id', $idea_id)
        ->forUpdate()
        ->execute()
        ->fetchObject();
      $takes_votes = $idea && !$idea->merged_into && IdeaStatus::from($idea->state)->allowsVoting();
      if ($takes_votes) {
        $change();
        $this->resetIdeas([$idea_id]);
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $transaction->commitOrRelease();
    return $takes_votes;
  }

  /**
   * Makes the new numbers visible everywhere, in cached pages too.
   */
  protected function resetIdeas(array $idea_ids): void {
    $this->entityTypeManager->getStorage('idea')->resetCache($idea_ids);
    $tags = array_map(static fn ($id): string => 'idea:' . $id, $idea_ids);
    // The order on the board depends on the numbers.
    $list_tags = $this->entityTypeManager->getDefinition('idea')->getListCacheTags();
    $this->cacheTagsInvalidator->invalidateTags([...$tags, ...$list_tags]);
  }

}
