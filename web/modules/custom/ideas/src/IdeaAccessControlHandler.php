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
 * Controls access to ideas.
 *
 * Besides the usual operations there are "vote" (give a vote or take it back)
 * and "merge".
 */
class IdeaAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    assert($entity instanceof IdeaInterface);
    $is_moderator = parent::checkAccess($entity, $operation, $account);

    switch ($operation) {
      case 'view':
        // A merged idea is only an address that leads to another idea.
        // @see \Drupal\ideas\Controller\IdeaController::access()
        $is_public = AccessResult::allowedIf($entity->isPublished() && !$entity->isMerged())
          ->addCacheableDependency($entity);
        return AccessResult::allowedIfHasPermission($account, 'view ideas')
          ->andIf($is_public)
          ->orIf($is_moderator);

      case 'update':
        // Authors have to be able to view the idea: the form would show them
        // the title of an idea that is hidden.
        $is_author = $account->isAuthenticated() && (int) $entity->getOwnerId() === (int) $account->id();
        return AccessResult::allowedIf($is_author && $entity->getStatus() === IdeaStatus::Open)
          ->cachePerUser()
          ->addCacheableDependency($entity)
          ->andIf($entity->access('view', $account, TRUE))
          ->orIf($is_moderator);

      case 'vote':
        // Anonymous visitors can not be told apart, so they have no vote.
        $takes_votes = $entity->getStatus()->allowsVoting() && !$entity->isMerged();
        return AccessResult::allowedIf($account->isAuthenticated() && $takes_votes)
          ->addCacheContexts(['user.roles:authenticated'])
          ->addCacheableDependency($entity)
          ->andIf(AccessResult::allowedIfHasPermission($account, 'vote on ideas'))
          ->andIf($entity->access('view', $account, TRUE));

      case 'merge':
        return AccessResult::allowedIf(!$entity->isMerged())
          ->addCacheableDependency($entity)
          ->andIf($is_moderator);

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
    $field_name = $field_definition->getName();
    if ($operation === 'edit') {
      return match ($field_name) {
        'title', 'description' => AccessResult::allowed(),
        // Only voting and merging change these.
        'votes', 'merged_into' => AccessResult::forbidden(),
        default => AccessResult::allowedIfHasPermission($account, 'administer ideas'),
      };
    }
    if ($field_name === 'merged_into') {
      // The other idea can be a hidden one.
      return AccessResult::allowedIfHasPermission($account, 'administer ideas');
    }
    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

}
