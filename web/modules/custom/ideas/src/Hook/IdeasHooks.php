<?php

declare(strict_types=1);

namespace Drupal\ideas\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\jsonapi\JsonApiFilter;

/**
 * Hook implementations for ideas.
 */
class IdeasHooks {

  public function __construct(protected AccountInterface $currentUser) {}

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

}
