<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Entity\IdeaInterface;

/**
 * Access controller for the Idea entity.
 */
class IdeaAccessControlHandler extends EntityAccessControlHandler {

  /**
   * Maximum hops allowed when resolving a merge chain to guard against cycles.
   */
  private const int MAX_MERGE_DEPTH = 50;

  /**
   * System-managed fields that cannot be edited via forms or APIs by any role.
   */
  private const array LOCKED_EDIT_FIELDS = [
    'vote_count',
    'merged_into',
    'uid',
    'created',
    'changed',
  ];

  /**
   * Moderator-only editable fields.
   */
  private const array MODERATOR_EDIT_FIELDS = [
    'status',
    'published',
  ];

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    if (!$entity instanceof IdeaInterface) {
      return AccessResult::neutral();
    }

    if ($operation === 'delete') {
      // Ideas are never deleted; moderation uses unpublish or merge.
      return AccessResult::forbidden('Ideas cannot be deleted.');
    }

    if ($operation === 'view') {
      return $this->checkViewAccess($entity, $account);
    }

    if ($operation === 'update') {
      if ($entity->isMerged()) {
        return AccessResult::forbidden('Merged ideas cannot be edited.')
          ->addCacheableDependency($entity);
      }

      if ($account->hasPermission('administer ideas')) {
        return AccessResult::allowed()
          ->cachePerPermissions()
          ->addCacheableDependency($entity);
      }

      if (!$entity->isPublished()) {
        return AccessResult::forbidden('Unpublished ideas exist only for moderators.')
          ->cachePerPermissions()
          ->addCacheableDependency($entity);
      }

      if ($account->isAnonymous()) {
        // Never attach per-user context for anonymous to preserve PageCache.
        return AccessResult::forbidden('Anonymous users cannot edit ideas.')
          ->cachePerPermissions()
          ->addCacheContexts(['user.roles:authenticated'])
          ->addCacheableDependency($entity);
      }

      if (!$account->hasPermission('create ideas') || !$entity->isOpen()) {
        return AccessResult::forbidden()
          ->cachePerPermissions()
          ->addCacheableDependency($entity);
      }

      if ((int) $entity->getOwnerId() === (int) $account->id()) {
        return AccessResult::allowed()
          ->cachePerPermissions()
          ->cachePerUser()
          ->addCacheableDependency($entity);
      }

      return AccessResult::forbidden()
        ->cachePerPermissions()
        ->cachePerUser()
        ->addCacheableDependency($entity);
    }

    if ($operation === 'merge') {
      if ($entity->isMerged()) {
        return AccessResult::forbidden('Merged ideas cannot be merged again.')
          ->addCacheableDependency($entity);
      }

      return AccessResult::allowedIfHasPermission($account, 'administer ideas')
        ->addCacheableDependency($entity);
    }

    return AccessResult::neutral();
  }

  /**
   * Checks view access for an Idea entity, including merge target visibility.
   */
  private function checkViewAccess(IdeaInterface $entity, AccountInterface $account): AccessResultInterface {
    if ($account->hasPermission('administer ideas')) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    if (!$entity->isPublished()) {
      return AccessResult::forbidden('Unpublished ideas exist only for moderators.')
        ->cachePerPermissions()
        ->addCacheableDependency($entity);
    }

    $chain = [$entity];
    if ($entity->isMerged()) {
      [$final_target, $chain] = $this->resolveMergeChain($entity);
      if ($final_target === NULL || !$final_target->isPublished()) {
        $result = AccessResult::forbidden('Merged target is unpublished.')
          ->cachePerPermissions();
        foreach ($chain as $item) {
          $result->addCacheableDependency($item);
        }
        return $result;
      }
    }

    if ($account->hasPermission('view ideas')) {
      $result = AccessResult::allowed()->cachePerPermissions();
    }
    elseif ($account->isAnonymous()) {
      $result = AccessResult::forbidden()
        ->cachePerPermissions()
        ->addCacheContexts(['user.roles:authenticated']);
    }
    elseif (!$account->hasPermission('create ideas')) {
      $result = AccessResult::forbidden()
        ->cachePerPermissions();
    }
    elseif ((int) $entity->getOwnerId() === (int) $account->id()) {
      $result = AccessResult::allowed()
        ->cachePerPermissions()
        ->cachePerUser();
    }
    else {
      $result = AccessResult::forbidden()
        ->cachePerPermissions()
        ->cachePerUser();
    }

    foreach ($chain as $item) {
      $result->addCacheableDependency($item);
    }

    return $result;
  }

  /**
   * Walks merged_into links with cycle and depth protection.
   *
   * @return array{0: ?\Drupal\ideas\Entity\IdeaInterface, 1: \Drupal\ideas\Entity\IdeaInterface[]}
   *   Tuple of final target (or NULL if broken/cyclic) and all visited ideas.
   */
  private function resolveMergeChain(IdeaInterface $entity): array {
    $chain = [$entity];
    $visited = [];
    if ($entity->id() !== NULL) {
      $visited[(int) $entity->id()] = TRUE;
    }

    $current = $entity;
    $steps = 0;
    while ($current->isMerged()) {
      $steps++;
      if ($steps > self::MAX_MERGE_DEPTH) {
        return [NULL, $chain];
      }

      $target_id = $current->getMergedIntoId();
      if ($target_id === NULL || isset($visited[$target_id])) {
        return [NULL, $chain];
      }
      $visited[$target_id] = TRUE;

      $next = $current->getMergedInto();
      if (!$next instanceof IdeaInterface) {
        return [NULL, $chain];
      }

      $chain[] = $next;
      $current = $next;
    }

    return [$current, $chain];
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIfHasPermissions($account, ['create ideas', 'administer ideas'], 'OR');
  }

  /**
   * {@inheritdoc}
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $field_name = $field_definition->getName();

    if ($operation === 'edit') {
      if (in_array($field_name, self::LOCKED_EDIT_FIELDS, TRUE)) {
        return AccessResult::forbidden('This field is system-managed.');
      }

      if (in_array($field_name, self::MODERATOR_EDIT_FIELDS, TRUE)) {
        return $account->hasPermission('administer ideas')
          ? AccessResult::allowed()->cachePerPermissions()
          : AccessResult::forbidden('Only moderators can edit this field.')->cachePerPermissions();
      }
    }

    if ($operation === 'view' && $field_name === 'merged_into') {
      return $account->hasPermission('administer ideas')
        ? AccessResult::allowed()->cachePerPermissions()
        : AccessResult::forbidden('Only moderators can view merge targets.')->cachePerPermissions();
    }

    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

}
