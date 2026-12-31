<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * An idea and the actions available in its current state.
 */
final readonly class Idea {

  public function __construct(
    public int $id,
    public int $uid,
    public string $title,
    public string $description,
    public string $status,
    public bool $published,
    public ?int $mergedInto,
  ) {}

  /**
   * Returns the available statuses keyed by their stored values.
   */
  public static function statuses(): array {
    return [
      'open' => new TranslatableMarkup('Open'),
      'planned' => new TranslatableMarkup('Planned'),
      'done' => new TranslatableMarkup('Done'),
      'declined' => new TranslatableMarkup('Declined'),
    ];
  }

  /**
   * Checks visibility, including for each step of a redirect.
   */
  public function canView(AccountInterface $account): bool {
    return $account->hasPermission('administer ideas')
      || ($this->published && $account->hasPermission('view ideas'));
  }

  /**
   * Checks whether the account can edit this idea.
   */
  public function canEdit(AccountInterface $account): bool {
    return $this->mergedInto === NULL && (
      $account->hasPermission('administer ideas')
      || ($this->published && $this->status === 'open'
        && $account->isAuthenticated() && $this->uid === (int) $account->id()
        && $account->hasPermission('create ideas'))
    );
  }

  /**
   * Checks whether the account can cast or withdraw a vote.
   */
  public function canVote(AccountInterface $account): bool {
    return $this->mergedInto === NULL && $this->canView($account)
      && $account->isAuthenticated() && $account->hasPermission('vote on ideas')
      && in_array($this->status, ['open', 'planned'], TRUE);
  }

}
