<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\ideas\Service\IdeaMergeManager;
use Drupal\ideas\Service\IdeaVoteManager;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests transactional voting, merging, and user deletion cleanup.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
final class IdeaVoteAndMergeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'ideas',
  ];

  /**
   * The idea vote manager service.
   */
  private IdeaVoteManager $voteManager;

  /**
   * The idea merge manager service.
   */
  private IdeaMergeManager $mergeManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('idea');
    $this->installSchema('ideas', ['ideas_vote']);
    $this->installConfig(['user']);

    $this->voteManager = $this->container->get('ideas.vote_manager');
    $this->mergeManager = $this->container->get('ideas.merge_manager');
  }

  /**
   * Tests voting, unvoting, idempotency, permissions, and underflow safety.
   */
  public function testVoteAndUnvoteHappyPathsAndIdempotency(): void {
    $voter1 = $this->createUserWithPermissions(['view ideas', 'vote on ideas'], 'voter1');
    $voter2 = $this->createUserWithPermissions(['view ideas', 'vote on ideas'], 'voter2');
    $viewer_only = $this->createUserWithPermissions(['view ideas'], 'viewer_only');
    $anonymous = new AnonymousUserSession();

    $open_idea = $this->createIdea('Open idea', IdeaInterface::STATUS_OPEN);
    $planned_idea = $this->createIdea('Planned idea', IdeaInterface::STATUS_PLANNED);

    // Anonymous and users without permission cannot vote.
    $this->assertFalse($this->voteManager->canVote($open_idea, $anonymous));
    $this->assertFalse($this->voteManager->vote($open_idea, $anonymous));
    $this->assertFalse($this->voteManager->unvote($open_idea, $anonymous));
    $this->assertFalse($this->voteManager->hasVoted((int) $open_idea->id(), $anonymous));

    $this->assertFalse($this->voteManager->canVote($open_idea, $viewer_only));
    $this->assertFalse($this->voteManager->vote($open_idea, $viewer_only));
    $this->assertFalse($this->voteManager->unvote($open_idea, $viewer_only));

    // Unvoting at 0 returns FALSE and never underflows.
    $this->assertFalse($this->voteManager->unvote($open_idea, $voter1));
    $this->assertSame(0, $this->reloadIdea((int) $open_idea->id())->getVoteCount());

    // Vote on Open idea succeeds and is idempotent on repeat.
    $this->assertTrue($this->voteManager->canVote($open_idea, $voter1));
    $this->assertTrue($this->voteManager->vote($open_idea, $voter1));
    $this->assertTrue($this->voteManager->hasVoted((int) $open_idea->id(), $voter1));
    $this->assertSame(1, $this->reloadIdea((int) $open_idea->id())->getVoteCount());

    $this->assertFalse($this->voteManager->vote($open_idea, $voter1));
    $this->assertSame(1, $this->reloadIdea((int) $open_idea->id())->getVoteCount());

    // Unvoting by a user who did not vote rolls back the decrement cleanly.
    $this->assertFalse($this->voteManager->unvote($open_idea, $voter2));
    $this->assertSame(1, $this->reloadIdea((int) $open_idea->id())->getVoteCount());
    $this->assertTrue($this->voteManager->hasVoted((int) $open_idea->id(), $voter1));

    // Second voter increments count to 2.
    $this->assertTrue($this->voteManager->vote($open_idea, $voter2));
    $this->assertSame(2, $this->reloadIdea((int) $open_idea->id())->getVoteCount());

    // Unvote succeeds and double unvote is idempotent.
    $this->assertTrue($this->voteManager->unvote($open_idea, $voter1));
    $this->assertFalse($this->voteManager->hasVoted((int) $open_idea->id(), $voter1));
    $this->assertSame(1, $this->reloadIdea((int) $open_idea->id())->getVoteCount());

    $this->assertFalse($this->voteManager->unvote($open_idea, $voter1));
    $this->assertSame(1, $this->reloadIdea((int) $open_idea->id())->getVoteCount());

    // Voting and unvoting also work on Planned ideas.
    $this->assertTrue($this->voteManager->vote($planned_idea, $voter1));
    $this->assertSame(1, $this->reloadIdea((int) $planned_idea->id())->getVoteCount());
    $this->assertTrue($this->voteManager->unvote($planned_idea, $voter1));
    $this->assertSame(0, $this->reloadIdea((int) $planned_idea->id())->getVoteCount());
  }

  /**
   * Tests voting/unvoting locks on Done, Declined, unpublished, and merged.
   */
  public function testVotingBlockedOnNonVotableUnpublishedAndMergedIdeas(): void {
    $voter1 = $this->createUserWithPermissions(['vote on ideas'], 'voter_lock1');
    $voter2 = $this->createUserWithPermissions(['vote on ideas'], 'voter_lock2');

    // Cast a vote while Open, then transition to Done.
    $done_idea = $this->createIdea('Done idea', IdeaInterface::STATUS_OPEN);
    $this->assertTrue($this->voteManager->vote($done_idea, $voter1));
    $stale_open_copy = clone $done_idea;

    $done_idea = $this->reloadIdea((int) $done_idea->id());
    $done_idea->setStatus(IdeaInterface::STATUS_DONE)->save();

    $this->assertFalse($this->voteManager->canVote($done_idea, $voter1));
    $this->assertFalse($this->voteManager->unvote($done_idea, $voter1));
    $this->assertFalse($this->voteManager->vote($done_idea, $voter2));
    // Even with a stale in-memory entity that still says Open, the DB row
    // guard prevents both voting and unvoting.
    $this->assertFalse($this->voteManager->unvote($stale_open_copy, $voter1));
    $this->assertFalse($this->voteManager->vote($stale_open_copy, $voter2));
    $this->assertSame(1, $this->reloadIdea((int) $done_idea->id())->getVoteCount());

    // Same lock on Declined ideas.
    $declined_idea = $this->createIdea('Declined idea', IdeaInterface::STATUS_OPEN);
    $this->assertTrue($this->voteManager->vote($declined_idea, $voter1));
    $declined_idea = $this->reloadIdea((int) $declined_idea->id());
    $declined_idea->setStatus(IdeaInterface::STATUS_DECLINED)->save();

    $this->assertFalse($this->voteManager->canVote($declined_idea, $voter1));
    $this->assertFalse($this->voteManager->unvote($declined_idea, $voter1));
    $this->assertFalse($this->voteManager->vote($declined_idea, $voter2));
    $this->assertSame(1, $this->reloadIdea((int) $declined_idea->id())->getVoteCount());

    // Unpublished ideas cannot be voted or unvoted.
    $unpublished = $this->createIdea('Hidden idea', IdeaInterface::STATUS_OPEN, FALSE);
    $this->assertFalse($this->voteManager->canVote($unpublished, $voter1));
    $this->assertFalse($this->voteManager->vote($unpublished, $voter1));
    $this->assertSame(0, $this->reloadIdea((int) $unpublished->id())->getVoteCount());

    // Merged ideas cannot be voted or unvoted.
    $source = $this->createIdea('Source idea', IdeaInterface::STATUS_OPEN);
    $target = $this->createIdea('Target idea', IdeaInterface::STATUS_OPEN);
    $this->mergeManager->merge($source, $target);
    $merged_source = $this->reloadIdea((int) $source->id());

    $this->assertFalse($this->voteManager->canVote($merged_source, $voter1));
    $this->assertFalse($this->voteManager->vote($merged_source, $voter1));
    $this->assertSame(0, $this->reloadIdea((int) $source->id())->getVoteCount());
  }

  /**
   * Tests that cache invalidation happens only after root transaction commit.
   */
  public function testPostCommitCacheInvalidationIncludingNestedTransactions(): void {
    $voter = $this->createUserWithPermissions(['vote on ideas'], 'cache_voter');
    $idea = $this->createIdea('Cached idea', IdeaInterface::STATUS_OPEN);
    $idea_id = (int) $idea->id();
    $database = $this->container->get('database');
    $cache = $this->container->get('cache.default');

    $cache->set('test_idea_item', 'fresh', Cache::PERMANENT, ['idea:' . $idea_id]);
    $cache->set('test_idea_list', 'fresh', Cache::PERMANENT, ['idea_list']);

    // Vote inside an outer root transaction: cache must NOT invalidate yet.
    $outer = $database->startTransaction();
    $this->assertTrue($this->voteManager->vote($idea, $voter));
    $this->assertNotFalse($cache->get('test_idea_item'), 'Entity cache tag must not invalidate before root commit.');
    $this->assertNotFalse($cache->get('test_idea_list'), 'List cache tag must not invalidate before root commit.');

    $outer->commitOrRelease();
    unset($outer);

    $this->assertFalse($cache->get('test_idea_item'), 'Entity cache tag must invalidate after root commit.');
    $this->assertFalse($cache->get('test_idea_list'), 'List cache tag must invalidate after root commit.');
    $this->assertSame(1, $this->reloadIdea($idea_id)->getVoteCount());

    // Now unvote inside an outer transaction that rolls back: cache stays
    // valid.
    $cache->set('test_idea_item', 'fresh2', Cache::PERMANENT, ['idea:' . $idea_id]);
    $cache->set('test_idea_list', 'fresh2', Cache::PERMANENT, ['idea_list']);

    $rolled_back = $database->startTransaction();
    $this->assertTrue($this->voteManager->unvote($this->reloadIdea($idea_id), $voter));
    $rolled_back->rollBack();
    unset($rolled_back);

    $this->assertNotFalse($cache->get('test_idea_item'), 'Rolled-back transaction must not invalidate entity cache.');
    $this->assertNotFalse($cache->get('test_idea_list'), 'Rolled-back transaction must not invalidate list cache.');
    $this->assertSame(1, $this->reloadIdea($idea_id)->getVoteCount());
  }

  /**
   * Tests deduplicated vote transfer on merge, including into Done/Declined.
   */
  public function testMergeDeduplicatesVotesAndWorksIntoDoneOrDeclined(): void {
    $u1 = $this->createUserWithPermissions(['vote on ideas'], 'merge_u1');
    $u2 = $this->createUserWithPermissions(['vote on ideas'], 'merge_u2');
    $u3 = $this->createUserWithPermissions(['vote on ideas'], 'merge_u3');
    $u4 = $this->createUserWithPermissions(['vote on ideas'], 'merge_u4');

    $idea_a = $this->createIdea('Idea A', IdeaInterface::STATUS_OPEN);
    $idea_b = $this->createIdea('Idea B', IdeaInterface::STATUS_OPEN);

    // u1 votes A only; u2 votes both A and B (dual voter); u3 votes B only.
    $this->voteManager->vote($idea_a, $u1);
    $this->voteManager->vote($idea_a, $u2);
    $this->voteManager->vote($idea_b, $u2);
    $this->voteManager->vote($idea_b, $u3);

    // Assign distinct created timestamps to verify preservation during merge.
    $database = $this->container->get('database');
    $database->update('ideas_vote')
      ->fields(['created' => 1700000100])
      ->condition('idea_id', (int) $idea_a->id())
      ->condition('uid', (int) $u1->id())
      ->execute();
    $database->update('ideas_vote')
      ->fields(['created' => 1700000200])
      ->condition('idea_id', (int) $idea_a->id())
      ->condition('uid', (int) $u2->id())
      ->execute();
    $database->update('ideas_vote')
      ->fields(['created' => 1700000300])
      ->condition('idea_id', (int) $idea_b->id())
      ->condition('uid', (int) $u2->id())
      ->execute();

    $this->mergeManager->merge($idea_a, $idea_b);

    $reloaded_a = $this->reloadIdea((int) $idea_a->id());
    $reloaded_b = $this->reloadIdea((int) $idea_b->id());

    $this->assertSame((int) $idea_b->id(), $reloaded_a->getMergedIntoId());
    $this->assertSame(0, $reloaded_a->getVoteCount());
    $this->assertSame(3, $reloaded_b->getVoteCount());

    // Moved voter preserves original created timestamp; dual voter keeps
    // target's existing created timestamp.
    $created_by_uid = array_map(
      'intval',
      $database->select('ideas_vote', 'v')
        ->fields('v', ['uid', 'created'])
        ->condition('v.idea_id', (int) $idea_b->id())
        ->execute()
        ->fetchAllKeyed(),
    );
    $this->assertSame(1700000100, $created_by_uid[(int) $u1->id()]);
    $this->assertSame(1700000300, $created_by_uid[(int) $u2->id()]);

    $this->assertTrue($this->voteManager->hasVoted((int) $idea_b->id(), $u1));
    $this->assertTrue($this->voteManager->hasVoted((int) $idea_b->id(), $u2));
    $this->assertTrue($this->voteManager->hasVoted((int) $idea_b->id(), $u3));
    $this->assertFalse($this->voteManager->hasVoted((int) $idea_a->id(), $u1));
    $this->assertFalse($this->voteManager->hasVoted((int) $idea_a->id(), $u2));

    // Merging into a Done target succeeds and deduplicates votes.
    $done_target = $this->createIdea('Done target', IdeaInterface::STATUS_OPEN);
    $this->voteManager->vote($done_target, $u1);
    $done_target = $this->reloadIdea((int) $done_target->id());
    $done_target->setStatus(IdeaInterface::STATUS_DONE)->save();

    $source_for_done = $this->createIdea('Source for done', IdeaInterface::STATUS_OPEN);
    $this->voteManager->vote($source_for_done, $u1);
    $this->voteManager->vote($source_for_done, $u4);

    $this->mergeManager->merge($source_for_done, $done_target);
    $this->assertSame(2, $this->reloadIdea((int) $done_target->id())->getVoteCount());
    $this->assertSame((int) $done_target->id(), $this->reloadIdea((int) $source_for_done->id())->getMergedIntoId());
    $this->assertSame(0, $this->reloadIdea((int) $source_for_done->id())->getVoteCount());

    // Merging into a Declined target also succeeds.
    $declined_target = $this->createIdea('Declined target', IdeaInterface::STATUS_DECLINED);
    $source_for_declined = $this->createIdea('Source for declined', IdeaInterface::STATUS_OPEN);
    $this->voteManager->vote($source_for_declined, $u4);

    $this->mergeManager->merge($source_for_declined, $declined_target);
    $this->assertSame(1, $this->reloadIdea((int) $declined_target->id())->getVoteCount());
    $this->assertSame((int) $declined_target->id(), $this->reloadIdea((int) $source_for_declined->id())->getMergedIntoId());
  }

  /**
   * Tests chained merge path compression, chain resolution, and cache tags.
   */
  public function testChainedMergePathCompressionAndCacheInvalidation(): void {
    $u1 = $this->createUserWithPermissions(['vote on ideas'], 'chain_u1');
    $u2 = $this->createUserWithPermissions(['vote on ideas'], 'chain_u2');
    $u3 = $this->createUserWithPermissions(['vote on ideas'], 'chain_u3');
    $u4 = $this->createUserWithPermissions(['vote on ideas'], 'chain_u4');

    $idea_a = $this->createIdea('Chain A', IdeaInterface::STATUS_OPEN);
    $idea_b = $this->createIdea('Chain B', IdeaInterface::STATUS_OPEN);
    $idea_c = $this->createIdea('Chain C', IdeaInterface::STATUS_OPEN);

    $this->voteManager->vote($idea_a, $u1);
    $this->voteManager->vote($idea_a, $u2);
    $this->voteManager->vote($idea_b, $u2);
    $this->voteManager->vote($idea_b, $u3);
    $this->voteManager->vote($idea_c, $u3);
    $this->voteManager->vote($idea_c, $u4);

    $this->mergeManager->merge($idea_a, $idea_b);

    $cache = $this->container->get('cache.default');
    $cache->set('tag_a', 'v', Cache::PERMANENT, ['idea:' . $idea_a->id()]);
    $cache->set('tag_b', 'v', Cache::PERMANENT, ['idea:' . $idea_b->id()]);
    $cache->set('tag_c', 'v', Cache::PERMANENT, ['idea:' . $idea_c->id()]);
    $cache->set('tag_list', 'v', Cache::PERMANENT, ['idea_list']);

    $this->mergeManager->merge($this->reloadIdea((int) $idea_b->id()), $this->reloadIdea((int) $idea_c->id()));

    $reloaded_a = $this->reloadIdea((int) $idea_a->id());
    $reloaded_b = $this->reloadIdea((int) $idea_b->id());
    $reloaded_c = $this->reloadIdea((int) $idea_c->id());

    // Path compression: A points directly to C in 1 hop.
    $this->assertSame((int) $idea_c->id(), $reloaded_a->getMergedIntoId());
    $this->assertSame((int) $idea_c->id(), $reloaded_b->getMergedIntoId());
    $this->assertSame(0, $reloaded_a->getVoteCount());
    $this->assertSame(0, $reloaded_b->getVoteCount());
    $this->assertSame(4, $reloaded_c->getVoteCount());

    $resolved_target = $this->mergeManager->resolveTarget($reloaded_a);
    $this->assertNotNull($resolved_target);
    $this->assertSame((int) $idea_c->id(), (int) $resolved_target->id());

    $chain_info = $this->mergeManager->resolveChain($reloaded_a);
    $this->assertNotNull($chain_info['target']);
    $this->assertSame((int) $idea_c->id(), (int) $chain_info['target']->id());
    $this->assertCount(2, $chain_info['chain']);

    // Cache tags for A, B, C, and idea_list must all be invalidated.
    $this->assertFalse($cache->get('tag_a'));
    $this->assertFalse($cache->get('tag_b'));
    $this->assertFalse($cache->get('tag_c'));
    $this->assertFalse($cache->get('tag_list'));

    // Cycle protection in resolveChain() on corrupted DB state.
    $cycle_x = $this->createIdea('Cycle X', IdeaInterface::STATUS_OPEN);
    $cycle_y = $this->createIdea('Cycle Y', IdeaInterface::STATUS_OPEN);
    $database = $this->container->get('database');
    $database->update('idea')
      ->fields(['merged_into' => (int) $cycle_y->id()])
      ->condition('id', (int) $cycle_x->id())
      ->execute();
    $database->update('idea')
      ->fields(['merged_into' => (int) $cycle_x->id()])
      ->condition('id', (int) $cycle_y->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('idea')->resetCache([
      (int) $cycle_x->id(),
      (int) $cycle_y->id(),
    ]);

    $this->assertNull($this->mergeManager->resolveTarget($this->reloadIdea((int) $cycle_x->id())));

    // Broken pointer protection in resolveChain() on dangling target ID.
    $dangling = $this->createIdea('Dangling', IdeaInterface::STATUS_OPEN);
    $database->update('idea')
      ->fields(['merged_into' => 999999])
      ->condition('id', (int) $dangling->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('idea')->resetCache([(int) $dangling->id()]);
    $this->assertNull($this->mergeManager->resolveTarget($this->reloadIdea((int) $dangling->id())));
  }

  /**
   * Tests rejected merges throw InvalidArgumentException and keep DB intact.
   */
  public function testMergeRejectionsRollBackCleanly(): void {
    $voter = $this->createUserWithPermissions(['vote on ideas'], 'reject_voter');
    $idea_a = $this->createIdea('Reject A', IdeaInterface::STATUS_OPEN);
    $idea_b = $this->createIdea('Reject B', IdeaInterface::STATUS_OPEN);
    $idea_c = $this->createIdea('Reject C', IdeaInterface::STATUS_OPEN);
    $unpublished = $this->createIdea('Reject Unpublished', IdeaInterface::STATUS_OPEN, FALSE);

    $this->voteManager->vote($idea_a, $voter);

    // Self-merge rejected.
    try {
      $this->mergeManager->merge($idea_a, $idea_a);
      $this->fail('Self-merge must throw InvalidArgumentException.');
    }
    catch (\InvalidArgumentException) {
      $this->assertNull($this->reloadIdea((int) $idea_a->id())->getMergedIntoId());
      $this->assertSame(1, $this->reloadIdea((int) $idea_a->id())->getVoteCount());
    }

    // Unpublished target rejected.
    try {
      $this->mergeManager->merge($idea_a, $unpublished);
      $this->fail('Unpublished target merge must throw InvalidArgumentException.');
    }
    catch (\InvalidArgumentException) {
      $this->assertNull($this->reloadIdea((int) $idea_a->id())->getMergedIntoId());
      $this->assertSame(1, $this->reloadIdea((int) $idea_a->id())->getVoteCount());
    }

    // Perform valid merge A -> B.
    $this->mergeManager->merge($idea_a, $idea_b);

    // Already-merged source rejected.
    try {
      $this->mergeManager->merge($this->reloadIdea((int) $idea_a->id()), $idea_c);
      $this->fail('Already-merged source must throw InvalidArgumentException.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame((int) $idea_b->id(), $this->reloadIdea((int) $idea_a->id())->getMergedIntoId());
    }

    // Already-merged target rejected.
    try {
      $this->mergeManager->merge($idea_c, $this->reloadIdea((int) $idea_a->id()));
      $this->fail('Already-merged target must throw InvalidArgumentException.');
    }
    catch (\InvalidArgumentException) {
      $this->assertNull($this->reloadIdea((int) $idea_c->id())->getMergedIntoId());
    }

    // Stale published copy of a target that was concurrently unpublished is
    // still rejected by the DB lock guard and rolled back cleanly.
    $stale_target = $this->createIdea('Stale Target', IdeaInterface::STATUS_OPEN);
    $stale_copy = clone $stale_target;
    $this->reloadIdea((int) $stale_target->id())->setUnpublished()->save();
    try {
      $this->mergeManager->merge($idea_c, $stale_copy);
      $this->fail('Stale unpublished target must throw InvalidArgumentException.');
    }
    catch (\InvalidArgumentException) {
      $this->assertNull($this->reloadIdea((int) $idea_c->id())->getMergedIntoId());
    }

    // Unsaved idea rejected.
    $unsaved = Idea::create(['title' => 'Unsaved', 'description' => 'Unsaved body']);
    try {
      $this->mergeManager->merge($unsaved, $idea_c);
      $this->fail('Unsaved source must throw InvalidArgumentException.');
    }
    catch (\InvalidArgumentException) {
      $this->assertNull($this->reloadIdea((int) $idea_c->id())->getMergedIntoId());
    }
  }

  /**
   * Tests user deletion removes all votes, updates counts, and preserves ideas.
   */
  public function testUserDeletionRemovesAllVotesRecalculatesCountsAndReassignsAuthor(): void {
    $author_voter = $this->createUserWithPermissions(['view ideas', 'create ideas', 'vote on ideas'], 'deleted_user');
    $other_voter = $this->createUserWithPermissions(['view ideas', 'vote on ideas'], 'other_user');
    $deleted_uid = (int) $author_voter->id();

    $authored = $this->createIdea('Authored by deleted', IdeaInterface::STATUS_OPEN, TRUE, $deleted_uid);
    $open_idea = $this->createIdea('Voted open', IdeaInterface::STATUS_OPEN);
    $done_idea = $this->createIdea('Voted done', IdeaInterface::STATUS_OPEN);
    $declined_idea = $this->createIdea('Voted declined', IdeaInterface::STATUS_OPEN);
    $merged_source = $this->createIdea('Voted merged source', IdeaInterface::STATUS_OPEN);
    $merged_target = $this->createIdea('Voted merged target', IdeaInterface::STATUS_OPEN);

    // Cast votes across all states.
    $this->voteManager->vote($open_idea, $author_voter);
    $this->voteManager->vote($open_idea, $other_voter);

    $this->voteManager->vote($done_idea, $author_voter);
    $done_idea = $this->reloadIdea((int) $done_idea->id());
    $done_idea->setStatus(IdeaInterface::STATUS_DONE)->save();

    $this->voteManager->vote($declined_idea, $author_voter);
    $declined_idea = $this->reloadIdea((int) $declined_idea->id());
    $declined_idea->setStatus(IdeaInterface::STATUS_DECLINED)->save();

    $this->voteManager->vote($merged_source, $author_voter);
    $this->voteManager->vote($merged_target, $other_voter);
    $this->mergeManager->merge($merged_source, $merged_target);

    // Prime cache entries to verify post-commit invalidation timing.
    $cache = $this->container->get('cache.default');
    $cache->set('c_authored', 'v', Cache::PERMANENT, ['idea:' . $authored->id()]);
    $cache->set('c_open', 'v', Cache::PERMANENT, ['idea:' . $open_idea->id()]);
    $cache->set('c_done', 'v', Cache::PERMANENT, ['idea:' . $done_idea->id()]);
    $cache->set('c_declined', 'v', Cache::PERMANENT, ['idea:' . $declined_idea->id()]);
    $cache->set('c_target', 'v', Cache::PERMANENT, ['idea:' . $merged_target->id()]);
    $cache->set('c_list', 'v', Cache::PERMANENT, ['idea_list']);

    // Wrap user deletion in an outer transaction to prove post-commit timing.
    $database = $this->container->get('database');
    $outer = $database->startTransaction();
    $author_voter->delete();

    $this->assertNotFalse($cache->get('c_open'), 'Caches must stay valid until outer transaction commits.');
    $this->assertNotFalse($cache->get('c_authored'), 'Authored idea cache must stay valid until outer transaction commits.');
    $this->assertNotFalse($cache->get('c_list'), 'List cache must stay valid until outer transaction commits.');

    $outer->commitOrRelease();
    unset($outer);

    // After root commit, every affected tag is invalidated.
    $this->assertFalse($cache->get('c_authored'));
    $this->assertFalse($cache->get('c_open'));
    $this->assertFalse($cache->get('c_done'));
    $this->assertFalse($cache->get('c_declined'));
    $this->assertFalse($cache->get('c_target'));
    $this->assertFalse($cache->get('c_list'));

    // Votes removed everywhere (including Done, Declined, and merged targets).
    $remaining_votes = (int) $database->select('ideas_vote', 'v')
      ->condition('v.uid', $deleted_uid)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, $remaining_votes);

    $this->assertSame(1, $this->reloadIdea((int) $open_idea->id())->getVoteCount());
    $this->assertSame(0, $this->reloadIdea((int) $done_idea->id())->getVoteCount());
    $this->assertSame(0, $this->reloadIdea((int) $declined_idea->id())->getVoteCount());
    $this->assertSame(1, $this->reloadIdea((int) $merged_target->id())->getVoteCount());

    // Authored idea survives with uid = 0 and cannot be edited by anonymous.
    $reloaded_authored = $this->reloadIdea((int) $authored->id());
    $this->assertSame(0, (int) $reloaded_authored->getOwnerId());
    $this->assertTrue($reloaded_authored->isPublished());
    $this->assertFalse($reloaded_authored->access('update', new AnonymousUserSession()));
    $this->assertTrue($reloaded_authored->access('view', $other_voter));
  }

  /**
   * Tests chunked removeVotesForUser() across >200 ideas preserves other votes.
   */
  public function testRemoveVotesForUserAcrossMultipleChunksPreservesOtherVotes(): void {
    $heavy_voter = $this->createUserWithPermissions(['vote on ideas'], 'heavy_voter');
    $other_voter = $this->createUserWithPermissions(['vote on ideas'], 'other_chunk_voter');
    $heavy_uid = (int) $heavy_voter->id();
    $other_uid = (int) $other_voter->id();
    $database = $this->container->get('database');

    // Seed 205 ideas directly so we exercise multiple 200-row chunks quickly.
    $idea_ids = [];
    for ($i = 1; $i <= 205; $i++) {
      $id = (int) $database->insert('idea')
        ->fields([
          'uuid' => sprintf('00000000-0000-4000-8000-%012d', $i),
          'title' => "Chunk idea $i",
          'description' => "Body $i",
          'status' => IdeaInterface::STATUS_OPEN,
          'published' => 1,
          'uid' => 0,
          'vote_count' => $i % 2 === 0 ? 2 : 1,
          'created' => 1700000000,
          'changed' => 1700000000,
        ])
        ->execute();
      $idea_ids[] = $id;
      $database->insert('ideas_vote')
        ->fields([
          'idea_id' => $id,
          'uid' => $heavy_uid,
          'created' => 1700000000,
        ])
        ->execute();
      if ($i % 2 === 0) {
        $database->insert('ideas_vote')
          ->fields([
            'idea_id' => $id,
            'uid' => $other_uid,
            'created' => 1700000000,
          ])
          ->execute();
      }
    }

    $affected = $this->voteManager->removeVotesForUser($heavy_uid);
    $this->assertSame($idea_ids, $affected);

    // Zero votes remain for heavy_voter; all 102 votes for other_voter remain.
    $heavy_remaining = (int) $database->select('ideas_vote', 'v')
      ->condition('v.uid', $heavy_uid)
      ->countQuery()
      ->execute()
      ->fetchField();
    $other_remaining = (int) $database->select('ideas_vote', 'v')
      ->condition('v.uid', $other_uid)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, $heavy_remaining);
    $this->assertSame(102, $other_remaining);

    // Odd ideas drop from 1 -> 0; even ideas drop from 2 -> 1.
    $counts = array_map(
      'intval',
      $database->select('idea', 'i')
        ->fields('i', ['id', 'vote_count'])
        ->condition('i.id', $idea_ids, 'IN')
        ->orderBy('i.id', 'ASC')
        ->execute()
        ->fetchAllKeyed(),
    );
    foreach ($idea_ids as $index => $id) {
      $expected = (($index + 1) % 2 === 0) ? 1 : 0;
      $this->assertSame($expected, $counts[$id], "Idea $id vote_count mismatch after chunked removal.");
    }
  }

  /**
   * Creates and saves an Idea entity.
   */
  private function createIdea(string $title, string $status, bool $published = TRUE, int $uid = 0): IdeaInterface {
    $idea = Idea::create([
      'title' => $title,
      'description' => "Description for $title",
      'status' => $status,
      'published' => $published,
      'uid' => $uid,
    ]);
    $idea->save();
    return $idea;
  }

  /**
   * Reloads an Idea entity freshly from storage.
   */
  private function reloadIdea(int $id): IdeaInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('idea');
    $idea = $storage->load($id);
    $this->assertInstanceOf(IdeaInterface::class, $idea);
    return $idea;
  }

  /**
   * Creates a user with a dedicated role carrying the given permissions.
   *
   * @param string[] $permissions
   *   Permission names to grant.
   * @param string $name
   *   Unique username and role suffix.
   */
  private function createUserWithPermissions(array $permissions, string $name): User {
    $role_id = 'role_' . $name;
    $role = Role::create([
      'id' => $role_id,
      'label' => $role_id,
    ]);
    foreach ($permissions as $permission) {
      $role->grantPermission($permission);
    }
    $role->save();

    $user = User::create([
      'name' => $name,
      'mail' => "$name@example.com",
      'status' => 1,
      'roles' => [$role_id],
    ]);
    $user->save();
    return $user;
  }

}
