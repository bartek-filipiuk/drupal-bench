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

/**
 * Decides who can do what with ideas, on the site and in JSON:API.
 *
 * Apart from the usual operations there are 'vote' and 'merge'.
 */
class IdeaAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    /** @var \Drupal\ideas\Entity\Idea $entity */
    $is_moderator = AccessResult::allowedIfHasPermission($account, 'administer ideas');

    switch ($operation) {
      case 'view':
        return $is_moderator->orIf(
          AccessResult::allowedIf($entity->isPublished() && $account->hasPermission('view ideas'))
            ->cachePerPermissions()
            ->addCacheableDependency($entity)
        );

      case 'update':
        // Ideas of anonymous visitors, or of deleted accounts, have the owner
        // 0. Nobody can prove to be the author of these.
        $is_open = $entity->isPublished() && !$entity->isMerged() && $entity->getStatus() === IdeaStatus::Open;
        $is_author = $account->isAuthenticated() && (int) $entity->getOwnerId() === (int) $account->id();
        return $is_moderator->orIf(
          AccessResult::allowedIf($is_open && $is_author)
            ->cachePerUser()
            ->addCacheableDependency($entity)
        );

      case 'merge':
        return $is_moderator->andIf(
          AccessResult::allowedIf(!$entity->isMerged())->addCacheableDependency($entity)
        );

      case 'vote':
        // One person has one vote, so this needs to be somebody we know.
        return AccessResult::allowedIfHasPermission($account, 'vote on ideas')
          ->andIf(AccessResult::allowedIf($account->isAuthenticated())->addCacheContexts(['user.roles:authenticated']))
          ->andIf(AccessResult::allowedIf(!$entity->isMerged() && $entity->getStatus()->isVotable())->addCacheableDependency($entity))
          ->andIf($this->checkAccess($entity, 'view', $account));

      default:
        return $is_moderator;
    }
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
    $name = $field_definition->getName();

    if ($operation === 'edit') {
      return match ($name) {
        'status', 'published' => AccessResult::allowedIfHasPermission($account, 'administer ideas'),
        'id', 'uuid', 'langcode', 'uid', 'created', 'changed', 'votes', 'merged_into' => AccessResult::forbidden('This field is not editable.'),
        default => parent::checkFieldAccess($operation, $field_definition, $account, $items),
      };
    }

    // Do not give away that there is a hidden idea.
    if ($name === 'merged_into' && $items && !$items->isEmpty()) {
      $target = $items->entity;
      return $target ? $target->access('view', $account, TRUE) : AccessResult::neutral();
    }

    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

}
