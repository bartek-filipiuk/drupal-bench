<?php

declare(strict_types=1);

namespace Drupal\ideas\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\ideas\Entity\IdeaInterface;

/**
 * Manages merge chain resolution and atomic deduplicated merging of ideas.
 */
class IdeaMergeManager {

  /**
   * Maximum hops allowed when walking merge chains to guard against cycles.
   */
  private const int MAX_MERGE_DEPTH = 50;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Walks merged_into pointers with visited-set and max-depth cycle guards.
   *
   * @return array{target: ?\Drupal\ideas\Entity\IdeaInterface, chain: \Drupal\ideas\Entity\IdeaInterface[]}
   *   The final non-merged target (or NULL if broken/cyclic) and visited ideas.
   */
  public function resolveChain(IdeaInterface $idea): array {
    $chain = [$idea];
    $visited = [];
    if ($idea->id() !== NULL) {
      $visited[(int) $idea->id()] = TRUE;
    }

    $storage = $this->entityTypeManager->getStorage('idea');
    $current = $idea;
    $steps = 0;

    while ($current->isMerged()) {
      $steps++;
      if ($steps > self::MAX_MERGE_DEPTH) {
        return ['target' => NULL, 'chain' => $chain];
      }

      $target_id = $current->getMergedIntoId();
      if ($target_id === NULL || isset($visited[$target_id])) {
        return ['target' => NULL, 'chain' => $chain];
      }
      $visited[$target_id] = TRUE;

      $next = $storage->load($target_id);
      if (!$next instanceof IdeaInterface) {
        return ['target' => NULL, 'chain' => $chain];
      }

      $chain[] = $next;
      $current = $next;
    }

    return ['target' => $current, 'chain' => $chain];
  }

  /**
   * Resolves the final non-merged target idea for the given idea.
   */
  public function resolveTarget(IdeaInterface $idea): ?IdeaInterface {
    return $this->resolveChain($idea)['target'];
  }

  /**
   * Merges a source idea into a published, non-merged target idea.
   *
   * Transfers votes with deduplication, zeroes and hides the source idea,
   * path-compresses any ideas previously merged into source directly to target,
   * recounts target's exact votes, and invalidates caches post-commit.
   *
   * @throws \InvalidArgumentException
   *   When source/target are unsaved, identical, already merged, or target is
   *   unpublished.
   */
  public function merge(IdeaInterface $source, IdeaInterface $target): void {
    $source_id = $source->id() !== NULL ? (int) $source->id() : 0;
    $target_id = $target->id() !== NULL ? (int) $target->id() : 0;

    if ($source_id <= 0 || $target_id <= 0) {
      throw new \InvalidArgumentException('Both source and target ideas must be saved before merging.');
    }

    if ($source_id === $target_id) {
      throw new \InvalidArgumentException('An idea cannot be merged into itself.');
    }

    $now = $this->time->getRequestTime();
    $transaction = $this->database->startTransaction();
    try {
      // Lock both rows in deterministic ascending ID order to prevent
      // deadlocks and reject concurrent races on MariaDB.
      $lock_ids = [$source_id, $target_id];
      sort($lock_ids, SORT_NUMERIC);

      foreach ($lock_ids as $lock_id) {
        if ($lock_id === $source_id) {
          $locked = $this->database->update('idea')
            ->fields(['changed' => $now])
            ->condition('id', $source_id)
            ->isNull('merged_into')
            ->execute();
          if ((int) $locked === 0) {
            throw new \InvalidArgumentException('The source idea does not exist or has already been merged.');
          }
        }
        else {
          $locked = $this->database->update('idea')
            ->fields(['changed' => $now])
            ->condition('id', $target_id)
            ->isNull('merged_into')
            ->condition('published', 1)
            ->execute();
          if ((int) $locked === 0) {
            throw new \InvalidArgumentException('The target idea must exist, be published, and not be merged.');
          }
        }
      }

      $previously_merged_ids = array_map(
        'intval',
        $this->database->select('idea', 'i')
          ->fields('i', ['id'])
          ->condition('i.merged_into', $source_id)
          ->orderBy('i.id', 'ASC')
          ->execute()
          ->fetchCol(),
      );

      // Transfer deduplicated votes in one portable SQL statement (O(1) PHP
      // memory) while preserving each voter's original created timestamp.
      $this->database->query(
        'INSERT INTO {ideas_vote} ([idea_id], [uid], [created]) SELECT :target_id, [s].[uid], [s].[created] FROM {ideas_vote} [s] LEFT JOIN {ideas_vote} [t] ON [t].[idea_id] = :target_join_id AND [t].[uid] = [s].[uid] WHERE [s].[idea_id] = :source_id AND [t].[uid] IS NULL',
        [
          ':target_id' => $target_id,
          ':target_join_id' => $target_id,
          ':source_id' => $source_id,
        ],
      );

      $this->database->delete('ideas_vote')
        ->condition('idea_id', $source_id)
        ->execute();

      $this->database->update('idea')
        ->fields([
          'merged_into' => $target_id,
          'vote_count' => 0,
          'changed' => $now,
        ])
        ->condition('id', $source_id)
        ->execute();

      if ($previously_merged_ids !== []) {
        $this->database->update('idea')
          ->fields([
            'merged_into' => $target_id,
            'changed' => $now,
          ])
          ->condition('merged_into', $source_id)
          ->execute();
      }

      // Use distinct named placeholders for MariaDB native prepare safety.
      $this->database->query(
        'UPDATE {idea} SET [vote_count] = (SELECT COUNT(*) FROM {ideas_vote} WHERE [idea_id] = :vote_target_id), [changed] = :now WHERE [id] = :idea_target_id',
        [
          ':vote_target_id' => $target_id,
          ':now' => $now,
          ':idea_target_id' => $target_id,
        ],
      );

      $affected_ids = array_values(array_unique(array_merge(
        [$source_id, $target_id],
        $previously_merged_ids,
      )));
      $this->registerPostCommitInvalidation($affected_ids);

      $transaction->commitOrRelease();
      unset($transaction);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      unset($transaction);
      throw $e;
    }
  }

  /**
   * Schedules entity cache reset and tag invalidation after root DB commit.
   *
   * @param int[] $idea_ids
   *   Affected idea entity IDs.
   */
  private function registerPostCommitInvalidation(array $idea_ids): void {
    $this->database->transactionManager()->addPostTransactionCallback(
      function (bool $success) use ($idea_ids): void {
        if (!$success) {
          return;
        }
        $this->entityTypeManager->getStorage('idea')->resetCache($idea_ids);
        $tags = ['idea_list'];
        foreach ($idea_ids as $idea_id) {
          $tags[] = 'idea:' . $idea_id;
        }
        $this->cacheTagsInvalidator->invalidateTags($tags);
      }
    );
  }

}
