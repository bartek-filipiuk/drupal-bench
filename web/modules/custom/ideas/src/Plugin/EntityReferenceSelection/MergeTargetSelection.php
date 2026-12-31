<?php

declare(strict_types=1);

namespace Drupal\ideas\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\Entity\Plugin\EntityReferenceSelection\DefaultSelection;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ideas\Entity\Idea;

/**
 * Ideas that another idea can be merged into.
 *
 * The idea to merge is the setting `entity`.
 */
#[EntityReferenceSelection(
  id: 'ideas_merge_target',
  label: new TranslatableMarkup('Targets of a merge'),
  group: 'ideas_merge_target',
  weight: 0,
  entity_types: ['idea'],
)]
class MergeTargetSelection extends DefaultSelection {

  /**
   * {@inheritdoc}
   */
  protected function buildEntityQuery($match = NULL, $match_operator = 'CONTAINS'): QueryInterface {
    $query = parent::buildEntityQuery($match, $match_operator)->notExists('merged_into');
    $source = $this->configuration['entity'] ?? NULL;
    if ($source instanceof Idea) {
      $query->condition('id', $source->id(), '<>');
    }
    return $query;
  }

}
