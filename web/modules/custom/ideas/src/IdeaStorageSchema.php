<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Defines the SQL storage schema for the Idea entity.
 */
class IdeaStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * {@inheritdoc}
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);

    if ($base_table = $this->storage->getBaseTable()) {
      $schema[$base_table]['indexes'] += [
        'idea__board' => ['published', 'merged_into', 'vote_count', 'created', 'id'],
        'idea__board_status' => ['published', 'merged_into', ['status', 16], 'vote_count', 'created', 'id'],
      ];
    }

    return $schema;
  }

}
