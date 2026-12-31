<?php

declare(strict_types=1);

namespace Drupal\ideas\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVotes;
use Drupal\jsonapi\JsonApiFilter;
use Drupal\user\UserInterface;

/**
 * Hook implementations for the Ideas module.
 */
class IdeasHooks {

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly AccountInterface $currentUser,
    protected readonly RendererInterface $renderer,
    protected readonly IdeaVotes $votes,
  ) {}

  /**
   * Implements hook_query_TAG_alter() for idea_access.
   *
   * Lists of ideas, for example in JSON:API, leave out the hidden and merged
   * ones, except for moderators.
   */
  #[Hook('query_idea_access_alter')]
  public function queryIdeaAccessAlter(AlterableInterface $query): void {
    if (!$query instanceof SelectInterface) {
      return;
    }
    if ($this->renderer->hasRenderContext()) {
      // The result depends on the permissions, tell it to who caches it.
      $build = ['#cache' => ['contexts' => ['user.permissions']]];
      $this->renderer->render($build);
    }
    $account = $query->getMetaData('account') ?: $this->currentUser;
    if ($account->hasPermission('administer ideas')) {
      return;
    }
    foreach ($query->getTables() as $alias => $table) {
      // Only when this is a list of ideas. The first table has no join type.
      if ($table['table'] === 'idea' && $table['join type'] === NULL) {
        $query->condition("$alias.published", 1);
        $query->isNull("$alias.merged_into");
      }
    }
  }

  /**
   * Implements hook_jsonapi_ENTITY_TYPE_filter_access() for idea.
   */
  #[Hook('jsonapi_idea_filter_access')]
  public function jsonapiIdeaFilterAccess(EntityTypeInterface $entity_type, AccountInterface $account): array {
    return [
      JsonApiFilter::AMONG_PUBLISHED => AccessResult::allowedIfHasPermission($account, 'view ideas'),
    ];
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for idea.
   */
  #[Hook('idea_delete')]
  public function ideaDelete(Idea $idea): void {
    $this->votes->deleteByIdea((int) $idea->id());
  }

  /**
   * Implements hook_user_cancel().
   *
   * Does with the ideas of the account what the chosen method says.
   */
  #[Hook('user_cancel')]
  public function userCancel(array $edit, UserInterface $account, string $method): void {
    $change = match ($method) {
      'user_cancel_block_unpublish' => fn (Idea $idea) => $idea->setUnpublished(),
      'user_cancel_reassign' => fn (Idea $idea) => $idea->setOwnerId(0),
      default => NULL,
    };
    if ($change) {
      foreach ($this->loadByAuthor($account) as $idea) {
        $change($idea)->save();
      }
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_predelete() for user.
   *
   * As with all other content, the ideas are deleted together with the account,
   * unless the chosen method gave them to the anonymous user before.
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $account): void {
    $this->entityTypeManager->getStorage('idea')->delete($this->loadByAuthor($account));
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for user.
   */
  #[Hook('user_delete')]
  public function userDelete(UserInterface $account): void {
    $this->votes->deleteByUser((int) $account->id());
  }

  /**
   * Loads all ideas of an author.
   *
   * @return \Drupal\ideas\Entity\Idea[]
   *   The ideas, hidden and merged ones too.
   */
  protected function loadByAuthor(UserInterface $account): array {
    $storage = $this->entityTypeManager->getStorage('idea');
    return $storage->loadMultiple($storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $account->id())
      ->execute());
  }

}
