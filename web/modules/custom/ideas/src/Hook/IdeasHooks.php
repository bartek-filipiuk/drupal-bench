<?php

declare(strict_types=1);

namespace Drupal\ideas\Hook;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Entity\Idea;
use Drupal\user\UserInterface;

/**
 * Integrates idea access and vote cleanup with the entity API.
 */
final class IdeasHooks {

  public function __construct(
    private readonly Connection $database,
    private readonly CacheTagsInvalidatorInterface $invalidator,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Implements hook_query_idea_access_alter().
   *
   * Keep private titles out of access-checked entity reference lookups.
   */
  #[Hook('query_idea_access_alter')]
  public function queryIdeaAccessAlter(SelectInterface $query): void {
    if ($this->currentUser->hasPermission('administer ideas')) {
      return;
    }
    if (!$this->currentUser->hasPermission('view ideas')) {
      $query->alwaysFalse();
      return;
    }
    foreach ($query->getTables() as $alias => $table) {
      if ($table['table'] === 'ideas_idea') {
        $query->condition("$alias.published", 1)->isNull("$alias.merged_into");
      }
    }
  }

  /**
   * Implements hook_user_delete().
   */
  #[Hook('user_delete')]
  public function userDelete(UserInterface $account): void {
    $deleted = $this->database->delete('ideas_vote')->condition('uid', $account->id())->execute();
    if ($deleted) {
      $this->invalidator->invalidateTags(['idea_list', 'idea_voters']);
    }
  }

  /**
   * Implements hook_idea_delete().
   */
  #[Hook('idea_delete')]
  public function ideaDelete(Idea $idea): void {
    $this->database->delete('ideas_vote')->condition('idea_id', $idea->id())->execute();
  }

}
