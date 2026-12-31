<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheTagsChecksumInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Http\Exception\CacheableAccessDeniedHttpException;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Stores ideas and private votes for the current account.
 */
final class IdeaBoard {

  use StringTranslationTrait;

  public function __construct(
    private Connection $database,
    private AccountProxyInterface $account,
    private TimeInterface $time,
    private CacheTagsChecksumInterface $checksum,
  ) {}

  /**
   * Returns status labels for filters, forms and published ideas.
   */
  public function statuses(): array {
    return [
      'open' => $this->t('Open'),
      'planned' => $this->t('Planned'),
      'done' => $this->t('Done'),
      'declined' => $this->t('Declined'),
    ];
  }

  /**
   * Checks whether this account can moderate ideas.
   */
  public function canModerate(): bool {
    return $this->account->isAuthenticated() && $this->account->hasPermission('administer ideas');
  }

  /**
   * Checks whether the author will be able to read their new submission.
   */
  public function canCreate(): bool {
    return $this->account->isAuthenticated() && $this->account->hasPermission('create ideas')
      && ($this->account->hasPermission('view ideas') || $this->canModerate());
  }

  /**
   * Checks edit access to a visible idea.
   */
  public function canEdit(object $idea): bool {
    return $this->canModerate() || ($this->account->isAuthenticated()
      && $this->account->id() == $idea->uid && $idea->status === 'open');
  }

  /**
   * Checks voting access to a visible idea.
   */
  public function canVote(object $idea): bool {
    return $this->account->isAuthenticated() && $this->account->hasPermission('vote on ideas')
      && in_array($idea->status, ['open', 'planned'], TRUE);
  }

  /**
   * Checks every hop before revealing a destination, even on cached denials.
   */
  public function load(int $id, string $operation = 'view', ?CacheableMetadata $cache = NULL): object {
    $cache ??= new CacheableMetadata();
    $cache->addCacheContexts(['user', 'user.permissions']);
    do {
      $tags = ["idea:$id"];
      $cache->addCacheTags($tags);
      // Read tags first so concurrent changes invalidate late cache writes.
      if (!$this->database->inTransaction()) {
        $this->checksum->getCurrentChecksum($tags);
      }
      $idea = $this->database->select('ideas', 'i')->fields('i')
        ->condition('id', $id)->execute()->fetchObject();
      $visible = $idea && ($this->canModerate() || ($idea->published && $this->account->hasPermission('view ideas')));
      if (!$visible) {
        throw new CacheableNotFoundHttpException($cache);
      }
      if ($operation !== 'view' && $idea->merged_into) {
        throw new CacheableAccessDeniedHttpException($cache);
      }
      $id = (int) $idea->merged_into;
    } while ($id);

    $allowed = match ($operation) {
      'view' => TRUE,
      'edit' => $this->canEdit($idea),
      'vote' => $this->canVote($idea),
      'merge' => $this->canModerate(),
    };
    if (!$allowed) {
      throw new CacheableAccessDeniedHttpException($cache);
    }
    return $idea;
  }

  /**
   * Returns a ranked page without voter or author information.
   */
  public function listing(?string $status = NULL): array {
    $this->checksum->getCurrentChecksum(['ideas_list']);
    $query = $this->database->select('ideas', 'i')
      ->condition('i.published', 1)->condition('i.merged_into', 0);
    if ($status !== NULL) {
      if (!isset($this->statuses()[$status])) {
        return [];
      }
      $query->condition('i.status', $status);
    }
    $count = $query->countQuery();
    $query->leftJoin('ideas_vote', 'v', 'v.idea_id = i.id');
    $query->fields('i', ['id', 'title', 'status']);
    $query->addExpression('COUNT(v.uid)', 'votes');
    $query->groupBy('i.id')->groupBy('i.title')->groupBy('i.status')->groupBy('i.created');
    $query->orderBy('votes', 'DESC')->orderBy('i.created', 'DESC')->orderBy('i.id', 'DESC');
    $pager = $query->extend(PagerSelectExtender::class);
    $pager->setCountQuery($count);
    return $pager->limit(20)->execute()->fetchAll();
  }

  /**
   * Saves only the fields this account is allowed to supply.
   */
  public function save(array $values, ?int $id = NULL): int {
    $fields = ['title' => $values['title'], 'description' => $values['description']];
    if ($id === NULL) {
      if (!$this->canCreate()) {
        throw new AccessDeniedHttpException();
      }
      $fields['uid'] = (int) $this->account->id();
      if (isset($values['form_build_id'])) {
        $fields['submission'] = hash('sha256', serialize([$values['form_build_id'], $fields]));
      }
      $fields['created'] = $this->time->getRequestTime();
      try {
        $id = (int) $this->database->insert('ideas')->fields($fields)->execute();
      }
      catch (IntegrityConstraintViolationException $e) {
        if (!isset($fields['submission'])) {
          throw $e;
        }
        $id = $this->database->select('ideas', 'i')->fields('i', ['id'])
          ->condition('uid', $fields['uid'])->condition('submission', $fields['submission'])
          ->execute()->fetchField();
        if (!$id) {
          throw $e;
        }
        return (int) $this->load((int) $id)->id;
      }
      $this->invalidate([$id]);
      return $id;
    }
    if ($this->canModerate()) {
      $fields['status'] = $values['status'];
      $fields['published'] = (int) $values['published'];
    }
    $this->change([$id], 'edit', function () use ($id, $fields, $values) {
      $updated = $this->database->update('ideas')->fields($fields)
        ->expression('version', 'version + 1')
        ->condition('id', $id)->condition('version', $values['version'] ?? 0)->execute();
      if (!$updated) {
        throw new ConflictHttpException('This idea has changed. Reload the page before saving.');
      }
    });
    return $id;
  }

  /**
   * Returns the public total.
   */
  public function countVotes(int $id): int {
    return (int) $this->database->select('ideas_vote', 'v')->condition('idea_id', $id)
      ->countQuery()->execute()->fetchField();
  }

  /**
   * Checks only the current account's vote.
   */
  public function voted(int $id): bool {
    return (bool) $this->database->select('ideas_vote', 'v')->fields('v', ['uid'])
      ->condition('idea_id', $id)->condition('uid', $this->account->id())
      ->execute()->fetchField();
  }

  /**
   * Sets an explicit vote state so a repeated POST cannot invert it.
   */
  public function vote(int $id, bool $add): void {
    $this->change([$id], 'vote', function () use ($id, $add) {
      $uid = $this->account->id();
      if ($add) {
        // Serialize with account deletion even if this session is stale.
        $exists = $this->database->select('users', 'u')->fields('u', ['uid'])
          ->condition('uid', $uid)->forUpdate()->execute()->fetchField();
        if (!$exists) {
          throw new AccessDeniedHttpException();
        }
        $this->database->upsert('ideas_vote')->key(['idea_id', 'uid'])
          ->fields(['idea_id' => $id, 'uid' => $uid])->execute();
      }
      else {
        $this->database->delete('ideas_vote')->condition('idea_id', $id)
          ->condition('uid', $uid)->execute();
      }
    });
  }

  /**
   * Returns moderator-only choices, including unpublished destinations.
   */
  public function targets(int $id): array {
    $this->load($id, 'merge');
    $this->checksum->getCurrentChecksum(['ideas_list']);
    return $this->database->select('ideas', 'i')->fields('i', ['id', 'title'])
      ->condition('merged_into', 0)->condition('id', $id, '<>')
      ->orderBy('title')->execute()->fetchAllKeyed();
  }

  /**
   * Moves only votes missing at the destination and retires the source.
   */
  public function merge(int $id, int $target): void {
    if ($id === $target) {
      throw new AccessDeniedHttpException();
    }
    $this->change([$id, $target], 'merge', function () use ($id, $target) {
      $votes = $this->database->select('ideas_vote', 's');
      $votes->leftJoin('ideas_vote', 'd', 'd.uid = s.uid AND d.idea_id = :target', [':target' => $target]);
      $votes->fields('s', ['uid'])->condition('s.idea_id', $id)->isNull('d.uid')->forUpdate();
      $votes->addExpression(':destination', 'idea_id', [':destination' => $target]);
      $this->database->insert('ideas_vote')->from($votes)->execute();
      $this->database->delete('ideas_vote')->condition('idea_id', $id)->execute();
      $this->database->update('ideas')->fields(['merged_into' => $target])->condition('id', $id)->execute();
    });
  }

  /**
   * Locks existing rows inside the account deletion transaction.
   */
  public function deleteVotes(int $uid): void {
    $ids = $this->database->select('ideas_vote', 'v')->fields('v', ['idea_id'])
      ->condition('uid', $uid)->forUpdate()->execute()->fetchCol();
    if ($ids) {
      $this->database->delete('ideas_vote')->condition('uid', $uid)->execute();
      $this->invalidate($ids);
    }
  }

  /**
   * Locks ideas in a consistent order, then rechecks access and current state.
   */
  private function change(array $ids, string $operation, callable $write): void {
    sort($ids);
    $transaction = $this->database->startTransaction();
    try {
      foreach ($ids as $id) {
        // SQLite ignores FOR UPDATE, so acquire the write lock before reading.
        $this->database->update('ideas')->expression('id', 'id')->condition('id', $id)->execute();
      }
      foreach ($ids as $id) {
        $this->load($id, $operation);
      }
      $write();
      $transaction->commitOrRelease();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $this->invalidate($ids);
  }

  /**
   * Invalidates individual pages and all ranked and filtered lists.
   */
  private function invalidate(array $ids): void {
    $tags = ['ideas_list'];
    foreach ($ids as $id) {
      $tags[] = "idea:$id";
    }
    Cache::invalidateTags($tags);
  }

}
