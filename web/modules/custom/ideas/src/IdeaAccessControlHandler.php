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
 * Controls access to ideas, on the site and through JSON:API.
 *
 * Besides the usual operations there are 'vote' (give a vote or take it back)
 * and 'merge'.
 */
class IdeaAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    /** @var \Drupal\ideas\Entity\Idea $entity */
    $is_moderator = parent::checkAccess($entity, $operation, $account);

    switch ($operation) {
      case 'view':
        $is_visible = AccessResult::allowedIf(!$entity->isHidden())->addCacheableDependency($entity);
        if ($target = $entity->getMergedInto()) {
          $is_visible->addCacheableDependency($target);
        }
        return $is_moderator->orIf(
          AccessResult::allowedIfHasPermission($account, 'view ideas')->andIf($is_visible)
        );

      case 'update':
        // All anonymous visitors share one user ID, so none of them is the
        // author. An author does not get to see a hidden idea here either.
        $is_author = $account->isAuthenticated() && $entity->getOwnerId() == $account->id();
        $is_editable = $entity->getStatus() === IdeaStatus::Open && $entity->isPublished() && !$entity->isMerged();
        return $is_moderator->orIf(
          AccessResult::allowedIf($is_author && $is_editable)
            ->cachePerUser()
            ->addCacheableDependency($entity)
        );

      case 'vote':
        // A vote belongs to a person, and an anonymous visitor could be anyone.
        $is_votable = $entity->getStatus()->acceptsVotes() && !$entity->isMerged();
        return $entity->access('view', $account, TRUE)
          ->andIf(AccessResult::allowedIfHasPermission($account, 'vote on ideas'))
          ->andIf(AccessResult::allowedIf($account->isAuthenticated())->addCacheContexts(['user.roles:authenticated']))
          ->andIf(AccessResult::allowedIf($is_votable)->addCacheableDependency($entity));

      case 'merge':
        return $is_moderator->andIf(
          AccessResult::allowedIf(!$entity->isMerged())->addCacheableDependency($entity)
        );
    }
    return $is_moderator;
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
    if ($operation !== 'edit') {
      return parent::checkFieldAccess($operation, $field_definition, $account, $items);
    }
    switch ($field_definition->getName()) {
      case 'title':
      case 'description':
        return AccessResult::allowed();

      case 'status':
      case 'published':
        // Every new idea is published and open.
        if ($items?->getEntity()->isNew()) {
          return AccessResult::forbidden('A new idea is always published and open.');
        }
        return AccessResult::allowedIfHasPermission($account, 'administer ideas');

      default:
        // The rest is not for editing. In particular, 'merged_into' is set only
        // by merging, because the votes have to move too.
        return AccessResult::forbidden();
    }
  }

}
