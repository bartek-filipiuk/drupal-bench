<?php

declare(strict_types=1);

namespace Drupal\ideas\Cache\Context;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextInterface;
use Drupal\Core\Cache\Context\UserCacheContextBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\PermissionsHashGeneratorInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the user.idea_list_access cache context service.
 *
 * Varies cached idea listings by effective visibility scope: all (moderators),
 * published (viewers), own:<uid> (create-only authors), or none.
 */
final class IdeaListAccessCacheContext extends UserCacheContextBase implements CacheContextInterface {

  public function __construct(
    AccountInterface $user,
    private readonly PermissionsHashGeneratorInterface $permissionsHashGenerator,
  ) {
    parent::__construct($user);
  }

  /**
   * {@inheritdoc}
   */
  public static function getLabel(): TranslatableMarkup {
    return new TranslatableMarkup('Idea list access');
  }

  /**
   * {@inheritdoc}
   */
  public function getContext(): string {
    if ($this->user->hasPermission('administer ideas')) {
      return 'all';
    }

    if ($this->user->hasPermission('view ideas')) {
      return 'published';
    }

    if ($this->user->isAuthenticated() && $this->user->hasPermission('create ideas')) {
      return 'own:' . (int) $this->user->id();
    }

    return 'none';
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata(): CacheableMetadata {
    return $this->permissionsHashGenerator->getCacheableMetadata($this->user);
  }

}
