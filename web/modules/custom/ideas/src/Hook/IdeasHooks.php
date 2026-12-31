<?php

declare(strict_types=1);

namespace Drupal\ideas\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\ideas\IdeaBoard;
use Drupal\user\UserInterface;

/**
 * Cleans up account data.
 */
final class IdeasHooks {

  public function __construct(private IdeaBoard $board) {}

  /**
   * Implements hook_user_delete().
   */
  #[Hook('user_delete')]
  public function userDelete(UserInterface $account): void {
    $this->board->deleteVotes((int) $account->id());
  }

}
