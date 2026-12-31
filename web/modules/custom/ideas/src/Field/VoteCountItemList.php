<?php

declare(strict_types=1);

namespace Drupal\ideas\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\ideas\IdeaVotes;

/**
 * The number of votes of an idea, for JSON:API clients.
 */
class VoteCountItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $idea = $this->getEntity();
    $count = $idea->isNew() ? 0 : \Drupal::service(IdeaVotes::class)->count((int) $idea->id());
    $this->list[0] = $this->createItem(0, $count);
  }

}
