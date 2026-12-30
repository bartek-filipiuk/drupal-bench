<?php

declare(strict_types=1);

namespace Drupal\ideas\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\IdeaVoting;
use Drupal\jsonapi\JsonApiFilter;
use Drupal\user\UserInterface;

/**
 * Hook implementations for ideas.
 */
class IdeasHooks {

  public function __construct(
    protected AccountInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected IdeaVoting $voting,
  ) {}

  /**
   * Implements hook_query_TAG_alter() for 'idea_access'.
   *
   * Lists show published ideas that are not merged, and everything to
   * moderators. This is a join because an entity query with the conjunction OR
   * would take a condition as one more alternative and return hidden ideas.
   *
   * The result varies by permissions. No cache context is added here: render
   * arrays always vary by 'user.permissions' (renderer.config), and JSON:API
   * adds it to every response that can be cached.
   */
  #[Hook('query_idea_access_alter')]
  public function queryIdeaAccessAlter(SelectInterface $query): void {
    $account = $query->getMetaData('account') ?: $this->currentUser;
    if ($account->hasPermission('administer ideas')) {
      return;
    }
    $alias = array_find_key($query->getTables(), static fn (array $table): bool => $table['table'] === 'idea');
    $condition = $alias !== NULL && $account->hasPermission('view ideas')
      ? "[idea_access].[id] = [$alias].[id] AND [idea_access].[published] = 1 AND [idea_access].[merged_into] IS NULL"
      : '1 = 0';
    $query->innerJoin('idea', 'idea_access', $condition);
  }

  /**
   * Implements hook_jsonapi_ENTITY_TYPE_filter_access() for 'idea'.
   *
   * @return array<string, \Drupal\Core\Access\AccessResultInterface>
   *   Access results keyed by the subset of ideas they are for.
   */
  #[Hook('jsonapi_idea_filter_access')]
  public function jsonapiIdeaFilterAccess(EntityTypeInterface $entity_type, AccountInterface $account): array {
    // Never the own ideas as such: a hidden idea is hidden from its author too.
    return [
      JsonApiFilter::AMONG_PUBLISHED => AccessResult::allowedIfHasPermission($account, 'view ideas'),
    ];
  }

  /**
   * Implements hook_user_cancel().
   *
   * The ideas of a cancelled account are treated like its other content. The
   * votes of a blocked account still count.
   *
   * @param array<string, mixed> $edit
   *   The submitted values of the cancel form.
   * @param \Drupal\user\UserInterface $account
   *   The account.
   * @param string $method
   *   The cancel method.
   */
  #[Hook('user_cancel')]
  public function userCancel(array $edit, UserInterface $account, string $method): void {
    if (!in_array($method, ['user_cancel_block_unpublish', 'user_cancel_reassign'], TRUE)) {
      return;
    }
    foreach ($this->ideasOf($account) as $idea) {
      $method === 'user_cancel_reassign' ? $idea->setOwnerId(0) : $idea->setUnpublished();
      $idea->save();
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_predelete() for user entities.
   *
   * This runs in the transaction of the deletion. The account is locked first,
   * as in voting, or a vote of this account on an own idea could deadlock.
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $account): void {
    $this->voting->lockAccount((int) $account->id());
    $this->entityTypeManager->getStorage('idea')->delete($this->ideasOf($account));
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for user entities.
   *
   * Not in predelete: only when the row of the account is gone can no other
   * request add a vote any more.
   *
   * @see \Drupal\ideas\IdeaVoting::vote()
   */
  #[Hook('user_delete')]
  public function userDelete(UserInterface $account): void {
    $this->voting->deleteVotesOfUser((int) $account->id());
  }

  /**
   * Loads all ideas of an account.
   *
   * @return \Drupal\ideas\Entity\Idea[]
   *   The ideas, hidden and merged ones included.
   */
  private function ideasOf(UserInterface $account): array {
    $storage = $this->entityTypeManager->getStorage('idea');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('uid', $account->id())->execute();
    /** @var \Drupal\ideas\Entity\Idea[] */
    return $storage->loadMultiple($ids);
  }

}
