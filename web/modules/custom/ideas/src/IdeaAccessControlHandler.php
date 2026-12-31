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
use Drupal\ideas\Entity\Idea;

/**
 * Decides who sees, edits, votes on and merges ideas.
 *
 * JSON:API writes go through here and nowhere else, so every rule of the forms
 * has to be here too.
 */
class IdeaAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    assert($entity instanceof Idea);
    $moderator = $account->hasPermission('administer ideas');
    $may_view = $moderator || ($entity->isPublished() && $account->hasPermission('view ideas'));
    $merged = !$entity->get('merged_into')->isEmpty();
    $status = $entity->get('status')->value;

    $result = match ($operation) {
      'view' => AccessResult::allowedIf($may_view),
      'update' => match (TRUE) {
        $merged => AccessResult::forbidden(),
        $moderator => AccessResult::allowed(),
        default => AccessResult::allowedIf($may_view && $status === 'open' && $this->isOwner($entity, $account))->cachePerUser(),
      },
      'delete' => AccessResult::forbidden(),
      // Accounts and anonymous visitors can have the same permissions.
      // Moderators see hidden ideas, but those take no votes.
      'vote' => AccessResult::allowedIf($may_view && $entity->isPublished() && !$merged && $account->isAuthenticated()
        && $account->hasPermission('vote on ideas') && in_array($status, ['open', 'planned'], TRUE))
        ->addCacheContexts(['user.roles:authenticated']),
      'merge' => AccessResult::allowedIf($moderator && !$merged),
      default => AccessResult::neutral(),
    };
    return $result->cachePerPermissions()->addCacheableDependency($entity);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param array<string, mixed> $context
   *   Not used, like the bundle.
   * @param string|null $entity_bundle
   *   The bundle.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'create ideas');
  }

  /**
   * {@inheritdoc}
   *
   * @param string $operation
   *   Either `view` or `edit`.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>|null $items
   *   The values, or NULL when the question is not about a certain idea.
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $name = $field_definition->getName();
    $idea = $items?->getEntity();
    $moderator = $account->hasPermission('administer ideas');

    if ($operation === 'edit') {
      // A list of what is allowed, so that a new field starts out closed.
      $allowed = match ($name) {
        'title', 'description' => TRUE,
        'status', 'published' => $moderator && $idea && !$idea->isNew(),
        default => FALSE,
      };
      return AccessResult::forbiddenIf(!$allowed)->orIf(AccessResult::allowed())->cachePerPermissions();
    }

    if ($name === 'uid' && !$moderator) {
      $result = AccessResult::allowedIf($idea instanceof Idea && $this->isOwner($idea, $account))->cachePerPermissions()->cachePerUser();
      return $idea ? $result->addCacheableDependency($idea) : $result;
    }
    return AccessResult::allowed()->cachePerPermissions();
  }

  /**
   * Whether the idea belongs to the account.
   *
   * Ideas without an author have the user id of anonymous visitors.
   */
  private function isOwner(Idea $idea, AccountInterface $account): bool {
    return $account->isAuthenticated() && (int) $idea->getOwnerId() === (int) $account->id();
  }

}
