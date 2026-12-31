<?php

declare(strict_types=1);

namespace Drupal\ideas\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * Provides an interface defining an Idea content entity.
 */
interface IdeaInterface extends ContentEntityInterface, EntityChangedInterface, EntityOwnerInterface, EntityPublishedInterface {

  public const string STATUS_OPEN = 'open';
  public const string STATUS_PLANNED = 'planned';
  public const string STATUS_DONE = 'done';
  public const string STATUS_DECLINED = 'declined';

  public const array VOTABLE_STATUSES = [
    self::STATUS_OPEN,
    self::STATUS_PLANNED,
  ];

  public const array STATUS_LABELS = [
    self::STATUS_OPEN => 'Open',
    self::STATUS_PLANNED => 'Planned',
    self::STATUS_DONE => 'Done',
    self::STATUS_DECLINED => 'Declined',
  ];

  /**
   * Returns allowed status machine names mapped to display labels.
   *
   * @return array<string, string>
   *   Map of status keys to labels.
   */
  public static function allowedStatuses(): array;

  /**
   * Parses a raw status query parameter into an unambiguous filter descriptor.
   *
   * @param string|null $raw
   *   Raw status query value.
   *
   * @return array{active: bool, status: ?string}
   *   Filter descriptor:
   *   - active FALSE, status NULL: no filter (show all statuses).
   *   - active TRUE, status string: valid normalized status machine name.
   *   - active TRUE, status NULL: unrecognized status (show empty list).
   */
  public static function parseStatusFilter(?string $raw): array;

  /**
   * Gets the idea title.
   */
  public function getTitle(): string;

  /**
   * Sets the idea title.
   */
  public function setTitle(string $title): static;

  /**
   * Gets the idea description.
   */
  public function getDescription(): string;

  /**
   * Sets the idea description.
   */
  public function setDescription(string $description): static;

  /**
   * Gets the workflow status machine name.
   */
  public function getStatus(): string;

  /**
   * Gets the human-readable workflow status label.
   */
  public function getStatusLabel(): string;

  /**
   * Sets the workflow status machine name.
   */
  public function setStatus(string $status): static;

  /**
   * Checks whether the idea status is Open.
   */
  public function isOpen(): bool;

  /**
   * Checks whether the idea status accepts votes (Open or Planned).
   */
  public function isVotable(): bool;

  /**
   * Gets the denormalized vote count.
   */
  public function getVoteCount(): int;

  /**
   * Sets the denormalized vote count.
   */
  public function setVoteCount(int $count): static;

  /**
   * Gets the target idea ID if this idea was merged.
   */
  public function getMergedIntoId(): ?int;

  /**
   * Loads the target idea entity if this idea was merged.
   */
  public function getMergedInto(): ?IdeaInterface;

  /**
   * Checks whether this idea has been merged into another idea.
   */
  public function isMerged(): bool;

  /**
   * Sets or clears the merge target idea ID.
   */
  public function setMergedInto(?int $target_id): static;

  /**
   * Gets the creation Unix timestamp.
   */
  public function getCreatedTime(): int;

  /**
   * Sets the creation Unix timestamp.
   */
  public function setCreatedTime(int $timestamp): static;

}
