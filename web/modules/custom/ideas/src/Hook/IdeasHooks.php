<?php

declare(strict_types=1);

namespace Drupal\ideas\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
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
    protected readonly IdeaVotes $votes,
  ) {}

  /**
   * Implements hook_query_TAG_alter() for "idea_access".
   *
   * Leaves out the ideas that the user may not view. Otherwise JSON:API would
   * tell how many hidden ideas there are, and list their UUIDs.
   *
   * @see \Drupal\ideas\IdeaAccessControlHandler::checkAccess()
   */
  #[Hook('query_idea_access_alter')]
  public function queryIdeaAccessAlter(AlterableInterface $query): void {
    assert($query instanceof SelectInterface);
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
        $query->condition($alias . '.status', 1);
        $query->isNull($alias . '.merged_into');
        return;
      }
    }
  }

  /**
   * Implements hook_jsonapi_ENTITY_TYPE_filter_access() for "idea".
   *
   * JSON:API itself takes care of the moderators.
   */
  #[Hook('jsonapi_idea_filter_access')]
  public function jsonapiIdeaFilterAccess(EntityTypeInterface $entity_type, AccountInterface $account): array {
    return [
      JsonApiFilter::AMONG_PUBLISHED => AccessResult::allowedIfHasPermission($account, 'view ideas'),
    ];
  }

  /**
   * Implements hook_user_cancel().
   */
  #[Hook('user_cancel')]
  public function userCancel(array $edit, UserInterface $account, string $method): void {
    if ($method !== 'user_cancel_block_unpublish' && $method !== 'user_cancel_reassign') {
      return;
    }
    foreach ($this->loadIdeasOf($account) as $idea) {
      if ($method === 'user_cancel_reassign') {
        $idea->setOwnerId(0);
      }
      else {
        $idea->setUnpublished();
      }
      $idea->save();
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_predelete() for "user".
   *
   * Like for nodes and comments: what still belongs to the account, because it
   * was not reassigned before, is deleted too.
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $account): void {
    $this->entityTypeManager->getStorage('idea')->delete($this->loadIdeasOf($account));
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for "user".
   */
  #[Hook('user_delete')]
  public function userDelete(UserInterface $account): void {
    $this->votes->deleteByUser((int) $account->id());
  }

  /**
   * Loads the ideas of an author.
   *
   * @return \Drupal\ideas\IdeaInterface[]
   *   The ideas.
   */
  protected function loadIdeasOf(UserInterface $account): array {
    return $this->entityTypeManager->getStorage('idea')->loadByProperties(['uid' => $account->id()]);
  }

}
