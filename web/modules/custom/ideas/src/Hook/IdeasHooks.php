<?php

declare(strict_types=1);

namespace Drupal\ideas\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\IdeaVotes;
use Drupal\jsonapi\JsonApiFilter;
use Drupal\user\UserInterface;

/**
 * Hook implementations for the Ideas module.
 */
class IdeasHooks {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected RendererInterface $renderer,
    protected IdeaVotes $votes,
  ) {}

  /**
   * Implements hook_query_TAG_alter() for 'idea_access'.
   *
   * Keeps hidden ideas out of the entity queries with an access check, such as
   * the lists in JSON:API and the suggestions of entity reference fields.
   */
  #[Hook('query_idea_access_alter')]
  public function queryIdeaAccessAlter(SelectInterface $query): void {
    if ($this->renderer->hasRenderContext()) {
      $build = ['#cache' => ['contexts' => ['user.permissions']]];
      $this->renderer->render($build);
    }

    $account = $query->getMetaData('account') ?: $this->currentUser;
    if ($account->hasPermission('administer ideas')) {
      return;
    }
    if (!$account->hasPermission('view ideas')) {
      $query->alwaysFalse();
      return;
    }
    foreach ($query->getTables() as $alias => $table) {
      if ($table['table'] === 'idea') {
        $query->condition("$alias.published", 1);
        return;
      }
    }
  }

  /**
   * Implements hook_jsonapi_ENTITY_TYPE_filter_access() for 'idea'.
   *
   * Moderators can filter all ideas, thanks to the admin permission.
   */
  #[Hook('jsonapi_idea_filter_access')]
  public function jsonapiIdeaFilterAccess(EntityTypeInterface $entity_type, AccountInterface $account): array {
    return [
      JsonApiFilter::AMONG_PUBLISHED => AccessResult::allowedIfHasPermission($account, 'view ideas'),
    ];
  }

  /**
   * Implements hook_user_cancel().
   *
   * What happens to the ideas of an account is the choice of who cancels it.
   * The method to delete them comes with the deletion of the account.
   *
   * @see self::userPredelete()
   */
  #[Hook('user_cancel')]
  public function userCancel(array $edit, UserInterface $account, string $method): void {
    foreach ($this->loadIdeasOf($account) as $idea) {
      match ($method) {
        'user_cancel_block_unpublish' => $idea->setUnpublished()->save(),
        'user_cancel_reassign' => $idea->setOwnerId(0)->save(),
        default => NULL,
      };
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_predelete() for users.
   *
   * Ideas are deleted with their author, like all content.
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $account): void {
    $this->entityTypeManager->getStorage('idea')->delete($this->loadIdeasOf($account));
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for users.
   */
  #[Hook('user_delete')]
  public function userDelete(UserInterface $account): void {
    $this->votes->deleteByUser((int) $account->id());
  }

  /**
   * Loads the ideas of an author.
   *
   * @return \Drupal\ideas\Entity\Idea[]
   *   The ideas, also the hidden and the merged ones.
   */
  protected function loadIdeasOf(UserInterface $account): array {
    $storage = $this->entityTypeManager->getStorage('idea');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $account->id())
      ->execute();
    return $storage->loadMultiple($ids);
  }

}
