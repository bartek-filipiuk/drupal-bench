<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\ideas\Entity\Idea;

/**
 * Merges duplicate ideas.
 */
class IdeaMerger {

  public function __construct(
    protected readonly Connection $database,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly IdeaVotes $votes,
  ) {}

  /**
   * Merges an idea into another one.
   *
   * @param \Drupal\ideas\Entity\Idea $idea
   *   The duplicate.
   * @param \Drupal\ideas\Entity\Idea $target
   *   The idea that gets the votes.
   *
   * @return bool
   *   FALSE if it is not possible, because one of them is already merged or
   *   deleted.
   */
  public function merge(Idea $idea, Idea $target): bool {
    $id = (int) $idea->id();
    $target_id = (int) $target->id();
    if ($id === $target_id) {
      return FALSE;
    }
    $storage = $this->entityTypeManager->getStorage('idea');

    $transaction = $this->database->startTransaction();
    try {
      // Another moderator may be merging the same ideas right now, and people
      // are voting. They wait for this lock.
      $current = $this->votes->lock([$id, $target_id]);
      if (count($current) < 2 || $current[$id]->merged_into || $current[$target_id]->merged_into) {
        $transaction->commitOrRelease();
        return FALSE;
      }
      $this->votes->move($id, $target_id);

      // Ideas that were merged into this one follow. So every merged idea
      // points straight to the one that is left.
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('merged_into', $id)
        ->execute();
      $ids[] = $id;
      $storage->resetCache($ids);
      foreach ($storage->loadMultiple($ids) as $merged) {
        $merged->set('merged_into', $target_id)->save();
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    // Commit before the caches are cleared.
    $transaction->commitOrRelease();

    // Another process may have cached the old values before the commit.
    $storage->resetCache($ids);
    // Saving did this for the merged ideas and the board. The target has a new
    // number of votes.
    $this->votes->invalidate([...$ids, $target_id]);
    return TRUE;
  }

}
