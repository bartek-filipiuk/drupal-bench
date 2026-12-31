<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Entity\Idea;

/**
 * Coordinates changes to ideas and votes across concurrent requests.
 */
final class IdeaOperations {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
    private readonly CacheTagsInvalidatorInterface $invalidator,
  ) {}

  /**
   * Applies only the editable fields to the latest version of the idea.
   */
  public function update(Idea $submitted): bool {
    return $this->withLockedIdeas([$submitted->id()], function (Idea $idea) use ($submitted) {
      if (!$idea->access('update')) {
        return FALSE;
      }
      foreach (['title', 'description', 'status', 'published'] as $name) {
        if ($idea->get($name)->access('edit')) {
          $idea->set($name, $submitted->get($name)->getValue());
        }
      }
      $idea->save();
      return TRUE;
    });
  }

  /**
   * Returns the public vote total.
   */
  public function countVotes(int $id): int {
    return (int) $this->database->select('ideas_vote', 'v')
      ->condition('idea_id', $id)
      ->countQuery()->execute()->fetchField();
  }

  /**
   * Checks only the current account's vote.
   */
  public function hasVoted(int $id): bool {
    return (bool) $this->database->select('ideas_vote', 'v')
      ->condition('idea_id', $id)
      ->condition('uid', $this->currentUser->id())
      ->countQuery()->execute()->fetchField();
  }

  /**
   * Sets an explicit vote state so a retried submission is idempotent.
   */
  public function setVote(int $id, bool $vote): bool {
    return $this->withLockedIdeas([$id], function (Idea $idea) use ($id, $vote) {
      if (!$idea->access('vote')) {
        return FALSE;
      }
      $uid = $this->currentUser->id();
      if ($vote) {
        // Serialize with account deletion, including an already in-flight POST.
        $exists = $this->database->select('users', 'u')->fields('u', ['uid'])
          ->condition('uid', $uid)->forUpdate()->execute()->fetchField();
        if (!$exists) {
          return FALSE;
        }
        $this->database->upsert('ideas_vote')
          ->key(['idea_id', 'uid'])
          ->fields(['idea_id' => $id, 'uid' => $uid])
          ->execute();
      }
      else {
        $this->database->delete('ideas_vote')
          ->condition('idea_id', $id)->condition('uid', $uid)->execute();
      }
      $this->invalidator->invalidateTags(['idea_list', "idea_votes:$id"]);
      return TRUE;
    });
  }

  /**
   * Moves the union of votes and retires the source in one transaction.
   */
  public function merge(int $source, int $target): bool {
    if ($source === $target) {
      return FALSE;
    }
    return $this->withLockedIdeas([$source, $target], function (Idea $from, Idea $into) use ($source, $target) {
      // Only current ideas can be selected on either side, preventing cycles.
      if (!$from->access('merge') || !$into->access('merge')) {
        return FALSE;
      }

      $missing = $this->database->select('ideas_vote', 's');
      $missing->leftJoin('ideas_vote', 't', 't.uid = s.uid AND t.idea_id = :target', [':target' => $target]);
      // Protect the rows being transferred against concurrent account deletion.
      $missing->condition('s.idea_id', $source)->isNull('t.uid')->forUpdate();
      $missing->addField('s', 'uid');
      $missing->addExpression(':destination', 'idea_id', [':destination' => $target]);
      $this->database->insert('ideas_vote')->from($missing)->execute();
      $this->database->delete('ideas_vote')->condition('idea_id', $source)->execute();
      $from->set('merged_into', $target)->save();
      $this->invalidator->invalidateTags(["idea_votes:$target"]);
      return TRUE;
    });
  }

  /**
   * Locks in ID order, then repeats access checks against fresh entities.
   *
   * A no-op UPDATE takes a write lock even on SQLite, where FOR UPDATE
   * is ignored. The callback receives ideas in the original argument order.
   */
  private function withLockedIdeas(array $ids, \Closure $operation): bool {
    $transaction = $this->database->startTransaction();
    try {
      $ordered = $ids;
      sort($ordered, SORT_NUMERIC);
      foreach ($ordered as $id) {
        $this->database->update('ideas_idea')
          ->expression('published', '[published]')
          ->condition('id', $id)->execute();
      }
      $storage = $this->entityTypeManager->getStorage('idea');
      $storage->resetCache($ids);
      $this->entityTypeManager->getAccessControlHandler('idea')->resetCache();
      $ideas = $storage->loadMultiple($ids);
      $result = count($ideas) === count($ids) && $operation(...array_values($ideas));
      $transaction->commitOrRelease();
      return $result;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

}
