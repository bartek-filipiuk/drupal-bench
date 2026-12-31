<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * An idea's position in the product workflow.
 */
enum Status: string {

  case Open = 'open';
  case Planned = 'planned';
  case Done = 'done';
  case Declined = 'declined';

  /**
   * Returns the display name for this status.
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
   * Returns the choices for the status selector.
   */
  public static function options(): array {
    $options = [];
    foreach (self::cases() as $status) {
      $options[$status->value] = $status->label();
    }
    return $options;
  }

}
