<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Session\AccountInterface;

/**
 * An idea and the operations available in its current state.
 */
final readonly class Idea {

  public function __construct(
    public int $id,
    public int $uid,
    public string $title,
    public string $description,
    public Status $status,
    public bool $published,
    public ?int $mergedInto,
  ) {}

  /**
   * Checks visibility, including for the source of a redirect.
   */
  public function canView(AccountInterface $account): bool {
    return $account->hasPermission('administer ideas')
      || ($this->published && $account->hasPermission('view ideas'));
  }

  /**
   * Checks whether this account can edit the idea.
   */
  public function canEdit(AccountInterface $account): bool {
    return $this->mergedInto === NULL && (
      $account->hasPermission('administer ideas')
      || ($this->published && $this->status === Status::Open
        && $account->isAuthenticated() && $this->uid === (int) $account->id()
        && $account->hasPermission('create ideas'))
    );
  }

  /**
   * Checks whether the account can cast or withdraw a vote.
   */
  public function canVote(AccountInterface $account): bool {
    return $this->mergedInto === NULL && $this->published
      && in_array($this->status, [Status::Open, Status::Planned], TRUE)
      && $account->isAuthenticated() && $account->hasPermission('vote on ideas')
      && $this->canView($account);
  }

}
