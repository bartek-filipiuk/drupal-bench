<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * What the moderators decided about an idea.
 */
enum IdeaStatus: string {

  case Open = 'open';
  case Planned = 'planned';
  case Done = 'done';
  case Declined = 'declined';

  /**
   * The name of the status.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Open => new TranslatableMarkup('Open'),
      self::Planned => new TranslatableMarkup('Planned'),
      self::Done => new TranslatableMarkup('Done'),
      self::Declined => new TranslatableMarkup('Declined'),
    };
  }

  /**
   * Whether votes can be given and taken back in this status.
   */
  public function isVotable(): bool {
    return $this === self::Open || $this === self::Planned;
  }

  /**
   * Allowed values callback of the status field.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The labels, keyed by status.
   */
  public static function options(): array {
    $options = [];
    foreach (self::cases() as $status) {
      $options[$status->value] = $status->label();
    }
    return $options;
  }

}
