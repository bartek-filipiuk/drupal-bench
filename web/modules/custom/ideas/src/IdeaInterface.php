<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * An idea for the product.
 */
interface IdeaInterface extends ContentEntityInterface, EntityChangedInterface, EntityOwnerInterface, EntityPublishedInterface {

  /**
   * Returns what happens with the idea.
   */
  public function getStatus(): IdeaStatus;

  /**
   * Whether the idea was merged into another one.
   */
  public function isMerged(): bool;

  /**
   * Returns the idea this one was merged into.
   *
   * That idea is never merged itself: when it is, all ideas that were merged
   * into it follow.
   *
   * @return \Drupal\ideas\IdeaInterface|null
   *   The idea, or NULL if this one is not merged or the other one is deleted.
   *
   * @see \Drupal\ideas\IdeaMerger::merge()
   */
  public function getMergeTarget(): ?IdeaInterface;

}
