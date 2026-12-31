<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Exception\IdeaMergedException;

/**
 * Storage handler for Idea entities with row-level concurrency protection.
 */
final class IdeaStorage extends SqlContentEntityStorage {

  /**
   * {@inheritdoc}
   */
  public function save(EntityInterface $entity): int {
    if (!$entity instanceof Idea || $entity->isNew()) {
      return parent::save($entity);
    }

    $transaction = $this->database->startTransaction();
    try {
      // Lock the row to serialize against concurrent votes and merges.
      $row = $this->database->select('idea', 'i')
        ->fields('i', ['vote_count', 'merged_into'])
        ->condition('i.id', (int) $entity->id())
        ->forUpdate()
        ->execute()
        ->fetchAssoc();

      if (is_array($row)) {
        if ($row['merged_into'] !== NULL && !$entity->isMergedIntoExplicitlyChanged()) {
          throw new IdeaMergedException('Merged ideas cannot be modified.');
        }

        if (!$entity->isVoteCountExplicitlyChanged()) {
          $entity->refreshVoteCountFromStorage((int) $row['vote_count']);
        }
      }

      $result = parent::save($entity);
      $transaction->commitOrRelease();
      unset($transaction);
      return $result;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      unset($transaction);
      throw $e;
    }
  }

}
