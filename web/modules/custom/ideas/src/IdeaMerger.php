<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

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
   * @return bool
   *   FALSE if this is not possible, because it is the same idea or because one
   *   of them is deleted or merged already.
   */
  public function merge(int $source_id, int $target_id): bool {
    if ($source_id === $target_id) {
      return FALSE;
    }
    $transaction = $this->database->startTransaction();
    try {
      // Lock both, so that votes and other merges have to wait. Always in the
      // same order, so that two merges can not block each other.
      $merged_into = $this->database->select('idea', 'i')
        ->fields('i', ['id', 'merged_into'])
        ->condition('id', [$source_id, $target_id], 'IN')
        ->orderBy('id')
        ->forUpdate()
        ->execute()
        ->fetchAllKeyed();
      $can_merge = count($merged_into) === 2 && !array_filter($merged_into);
      if ($can_merge) {
        $this->votes->move($source_id, $target_id);
        $this->redirect($source_id, $target_id);
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $transaction->commitOrRelease();
    return $can_merge;
  }

  /**
   * Lets the address of an idea lead to another one.
   *
   * Ideas that were merged into the source before follow it, so that every
   * merged idea points to one that is not merged.
   */
  protected function redirect(int $source_id, int $target_id): void {
    $storage = $this->entityTypeManager->getStorage('idea');
    $followers = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('merged_into', $source_id)
      ->execute();
    $ids = [$source_id, ...array_values($followers)];
    $storage->resetCache($ids);
    foreach ($storage->loadMultiple($ids) as $idea) {
      $idea->set('merged_into', $target_id)->save();
    }
  }

}
