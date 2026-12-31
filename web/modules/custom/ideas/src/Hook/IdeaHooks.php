<?php

declare(strict_types=1);

namespace Drupal\ideas\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Service\IdeaVoteManager;
use Drupal\jsonapi\JsonApiFilter;

/**
 * Hook implementations for the Ideas module.
 */
class IdeaHooks {

  /**
   * Chunk size for reassigning authored ideas when a user is deleted.
   */
  private const int AUTHOR_REASSIGN_CHUNK_SIZE = 200;

  public function __construct(
    private readonly AccountInterface $currentUser,
    private readonly RendererInterface $renderer,
    private readonly IdeaVoteManager $voteManager,
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'ideas_board' => [
        'variables' => [
          'items' => [],
          'filters' => [],
          'can_create' => FALSE,
          'add_url' => NULL,
          'pager' => NULL,
        ],
      ],
      'idea_detail' => [
        'variables' => [
          'idea_id' => 0,
          'description' => '',
          'status_key' => '',
          'status_label' => '',
          'is_published' => TRUE,
          'vote_count' => 0,
          'vote_form' => NULL,
          'edit_link' => NULL,
          'merge_url' => NULL,
          'board_url' => NULL,
        ],
      ],
    ];
  }

  /**
   * Implements hook_jsonapi_ENTITY_TYPE_filter_access() for 'idea'.
   */
  #[Hook('jsonapi_idea_filter_access')]
  public function jsonapiIdeaFilterAccess(EntityTypeInterface $entity_type, AccountInterface $account): array {
    return [
      JsonApiFilter::AMONG_ALL => AccessResult::allowedIfHasPermission($account, 'administer ideas'),
      JsonApiFilter::AMONG_PUBLISHED => AccessResult::allowedIfHasPermission($account, 'view ideas'),
      // Unpublished ideas are hidden even from their authors.
      JsonApiFilter::AMONG_OWN => AccessResult::forbidden('Authors cannot filter unpublished ideas.')
        ->cachePerPermissions(),
    ];
  }

  /**
   * Implements hook_query_TAG_alter() for 'idea_access'.
   */
  #[Hook('query_idea_access_alter')]
  public function queryIdeaAccessAlter(AlterableInterface $query): void {
    if (!$query instanceof SelectInterface) {
      return;
    }

    // Bubble list-visibility cache context whenever a query runs inside a
    // render context, including for moderators and empty-result accounts.
    if ($this->renderer->hasRenderContext()) {
      $build = ['#cache' => ['contexts' => ['user.idea_list_access']]];
      $this->renderer->render($build);
    }

    $account = $query->getMetaData('account');
    if (!$account instanceof AccountInterface) {
      $account = $this->currentUser;
    }

    if ($account->hasPermission('administer ideas')) {
      return;
    }

    // Snapshot existing idea tables before adding our target join.
    $tables = $query->getTables();
    $idea_aliases = [];
    foreach ($tables as $alias => $table_info) {
      if (is_string($table_info['table'] ?? NULL) && $table_info['table'] === 'idea') {
        $idea_aliases[] = (string) $alias;
      }
    }

    if ($idea_aliases === []) {
      return;
    }

    // Wrap top-level OR queries so access restrictions cannot be bypassed.
    $conditions = &$query->conditions();
    if (($conditions['#conjunction'] ?? 'AND') === 'OR') {
      $existing = $query->orConditionGroup();
      $existing_conditions = &$existing->conditions();
      $existing_conditions = $conditions;
      $conditions = ['#conjunction' => 'AND'];
      if ($existing->count() > 0) {
        $query->condition($existing);
      }
    }

    $can_view_published = $account->hasPermission('view ideas');
    $can_view_own_published = $account->isAuthenticated() && $account->hasPermission('create ideas');

    if (!$can_view_published && !$can_view_own_published) {
      $query->alwaysFalse();
      return;
    }

    foreach ($idea_aliases as $alias) {
      $query->condition("{$alias}.published", 1);

      // Exclude merged ideas whose target is unpublished, missing, or itself
      // merged so multi-hop chains and cycles fail closed in SQL.
      $target_alias = $query->leftJoin('idea', "{$alias}_merge_target", "[{$alias}].[merged_into] = [%alias].[id]");
      $valid_target = $query->andConditionGroup()
        ->condition("{$target_alias}.published", 1)
        ->isNull("{$target_alias}.merged_into");
      $target_group = $query->orConditionGroup()
        ->isNull("{$alias}.merged_into")
        ->condition($valid_target);
      $query->condition($target_group);

      if (!$can_view_published) {
        $query->condition("{$alias}.uid", (int) $account->id());
      }
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for 'user'.
   */
  #[Hook('user_delete')]
  public function userDelete(AccountInterface $account): void {
    $uid = (int) $account->id();
    if ($uid <= 0) {
      return;
    }

    $this->voteManager->removeVotesForUser($uid);

    // Reassign authored ideas to uid = 0 so community ideas are preserved
    // without leaving dangling owner references.
    $transaction = $this->database->startTransaction();
    try {
      $authored_ids = array_map(
        'intval',
        $this->database->select('idea', 'i')
          ->fields('i', ['id'])
          ->condition('i.uid', $uid)
          ->orderBy('i.id', 'ASC')
          ->execute()
          ->fetchCol(),
      );

      if ($authored_ids === []) {
        $transaction->commitOrRelease();
        unset($transaction);
        return;
      }

      foreach (array_chunk($authored_ids, self::AUTHOR_REASSIGN_CHUNK_SIZE) as $id_chunk) {
        $this->database->update('idea')
          ->fields(['uid' => 0])
          ->condition('id', $id_chunk, 'IN')
          ->execute();
      }

      $this->database->transactionManager()->addPostTransactionCallback(
        function (bool $success) use ($authored_ids): void {
          if (!$success) {
            return;
          }
          $this->entityTypeManager->getStorage('idea')->resetCache($authored_ids);
          $tags = ['idea_list'];
          foreach ($authored_ids as $id) {
            $tags[] = 'idea:' . $id;
          }
          $this->cacheTagsInvalidator->invalidateTags($tags);
        }
      );

      $transaction->commitOrRelease();
      unset($transaction);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      unset($transaction);
      throw $e;
    }
  }

}
