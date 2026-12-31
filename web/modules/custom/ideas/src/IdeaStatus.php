<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The statuses of an idea.
 */
enum IdeaStatus: string {

  case Open = 'open';
  case Planned = 'planned';
  case Done = 'done';
  case Declined = 'declined';

  /**
   * Gets the human-readable name.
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
   * Whether votes can be given and taken back.
   */
  public function acceptsVotes(): bool {
    return $this === self::Open || $this === self::Planned;
  }

  /**
   * The allowed values of the status field.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The labels, keyed by value.
   *
   * @see callback_allowed_values_function()
   */
  public static function allowedValues(): array {
    $values = [];
    foreach (self::cases() as $status) {
      $values[$status->value] = $status->label();
    }
    return $values;
  }

}
