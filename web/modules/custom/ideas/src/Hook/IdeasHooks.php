<?php

declare(strict_types=1);

namespace Drupal\ideas\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\ideas\IdeaStorage;
use Drupal\user\UserInterface;

/**
 * Responds to account deletion.
 */
final class IdeasHooks {

  public function __construct(
    private readonly IdeaStorage $storage,
  ) {}

  /**
   * Implements hook_user_delete().
   */
  #[Hook('user_delete')]
  public function userDelete(UserInterface $account): void {
    $this->storage->deleteVotes((int) $account->id());
  }

}
