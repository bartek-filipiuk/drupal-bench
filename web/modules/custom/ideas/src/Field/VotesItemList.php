<?php

declare(strict_types=1);

namespace Drupal\ideas\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\ideas\IdeaVotes;

/**
 * The number of votes of an idea, counted when it is asked for.
 */
class VotesItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $id = $this->getEntity()->id();
    $votes = $id ? \Drupal::service(IdeaVotes::class)->count((int) $id) : 0;
    $this->list[0] = $this->createItem(0, $votes);
  }

}
