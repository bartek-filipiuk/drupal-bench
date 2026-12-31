<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Controls access to ideas and their moderation fields.
 */
final class IdeaAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL) {
    return AccessResult::allowedIfHasPermission($account, 'create ideas');
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account) {
    /** @var \Drupal\ideas\Entity\Idea $entity */
    $moderator = $account->hasPermission('administer ideas');
    $visible = $moderator || ($entity->isPublished() && $account->hasPermission('view ideas'));
    $current = !$entity->destinationId();
    $status = $entity->get('status')->value;

    $allowed = match ($operation) {
      'view' => $visible,
      'update' => $current && ($moderator || (
        $visible && $status === 'open' && $account->isAuthenticated()
        && $entity->getOwnerId() == $account->id() && $account->hasPermission('create ideas')
      )),
      'vote' => $current && $visible && $account->isAuthenticated()
        && $account->hasPermission('vote on ideas') && in_array($status, ['open', 'planned'], TRUE),
      'merge' => $current && $moderator,
      default => FALSE,
    };
    $result = AccessResult::allowedIf($allowed)->cachePerPermissions()->addCacheableDependency($entity);
    if ($operation === 'update' || $operation === 'vote') {
      $result->cachePerUser();
    }
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL) {
    if ($operation === 'edit') {
      return match ($field_definition->getName()) {
        'title', 'description' => AccessResult::allowed(),
        'status', 'published' => AccessResult::allowedIf(
          !$items?->getEntity()->isNew() && $account->hasPermission('administer ideas')
        )->cachePerPermissions(),
        default => AccessResult::forbidden(),
      };
    }
    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

}
