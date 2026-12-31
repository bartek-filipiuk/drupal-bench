<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * What happens with an idea.
 */
enum IdeaStatus: string {

  case Open = 'open';
  case Planned = 'planned';
  case Done = 'done';
  case Declined = 'declined';

  /**
   * Returns the name for people.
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
  public function allowsVoting(): bool {
    return $this === self::Open || $this === self::Planned;
  }

  /**
   * Returns all labels, keyed by value.
   *
   * This is the allowed values function of the field.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The labels.
   *
   * @see options_allowed_values()
   */
  public static function options(): array {
    $options = [];
    foreach (self::cases() as $status) {
      $options[$status->value] = $status->label();
    }
    return $options;
  }

}
