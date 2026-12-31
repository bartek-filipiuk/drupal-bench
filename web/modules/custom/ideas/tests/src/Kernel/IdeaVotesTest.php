<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\ideas\IdeaVotes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Tests counting, moving and deleting votes.
 */
#[CoversClass(IdeaVotes::class)]
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaVotesTest extends IdeasKernelTestBase {

  /**
   * One person has one vote per idea.
   */
  public function testOneVotePerPerson(): void {
    $idea = $this->createIdea();
    $id = (int) $idea->id();

    $this->assertTrue($this->votes->add($id, 7));
    $this->assertTrue($this->votes->add($id, 7));
    $this->assertTrue($this->votes->add($id, 8));
    $this->assertSame(2, $this->votes->count($id));
    $this->assertEquals(2, $this->reload($idea)->get('votes')->value);
    $this->assertTrue($this->votes->hasVoted($id, 7));

    $this->assertTrue($this->votes->remove($id, 7));
    $this->assertTrue($this->votes->remove($id, 7));
    $this->assertSame(1, $this->votes->count($id));
    $this->assertFalse($this->votes->hasVoted($id, 7));
  }

  /**
   * The status decides whether votes can change.
   */
  #[TestWith(['open', TRUE])]
  #[TestWith(['planned', TRUE])]
  #[TestWith(['done', FALSE])]
  #[TestWith(['declined', FALSE])]
  public function testStatus(string $status, bool $votable): void {
    $idea = $this->createIdea();
    $id = (int) $idea->id();
    $this->votes->add($id, 7);
    $idea->set('status', $status)->save();

    $this->assertSame($votable, $this->votes->add($id, 8));
    $this->assertSame($votable ? 2 : 1, $this->votes->count($id));
    $this->assertSame($votable, $this->votes->remove($id, 7));
    $this->assertSame(1, $this->votes->count($id));
  }

  /**
   * An idea that does not exist takes no votes.
   */
  public function testUnknownIdea(): void {
    $this->assertFalse($this->votes->add(99, 7));
    $this->assertSame(0, $this->votes->count(99));
  }

  /**
   * Merging moves the votes, and who voted for both counts once.
   */
  public function testMerge(): void {
    $a = $this->createIdea();
    $b = $this->createIdea();
    $c = $this->createIdea();
    foreach ([[$a, 7], [$a, 8], [$b, 8], [$b, 9], [$c, 9]] as [$idea, $uid]) {
      $this->votes->add((int) $idea->id(), $uid);
    }

    $this->assertTrue($this->votes->merge($a, $b));
    $this->assertSame(0, $this->votes->count((int) $a->id()));
    $this->assertSame(3, $this->votes->count((int) $b->id()));
    $this->assertTrue($this->votes->hasVoted((int) $b->id(), 7));
    $this->assertEquals($b->id(), $this->reload($a)->getMergeTarget()->id());
    // The merged idea is out of the game, also with an outdated object.
    $this->assertFalse($this->votes->add((int) $a->id(), 7));
    $this->assertFalse($this->votes->merge($a, $c));
    $this->assertFalse($this->votes->merge($b, $a));
    $this->assertFalse($this->votes->merge($b, $b));
    $this->assertFalse($this->reload($b)->isMerged());

    $this->assertTrue($this->votes->merge($b, $c));
    $this->assertSame(3, $this->votes->count((int) $c->id()));
  }

  /**
   * Merging keeps what was saved after the idea was loaded.
   */
  public function testMergeKeepsNewerValues(): void {
    $a = $this->createIdea();
    $b = $this->createIdea();
    $this->reload($a)->set('title', 'Newer title')->save();
    $this->assertTrue($this->votes->merge($a, $b));
    $this->assertSame('Newer title', $this->reload($a)->label());
  }

  /**
   * The votes of a deleted account do not count, those of a blocked one do.
   */
  public function testDeletedAccount(): void {
    $idea = $this->createIdea();
    $id = (int) $idea->id();
    $user = $this->createUser();
    $this->votes->add($id, (int) $user->id());
    $this->votes->add($id, 99);
    $checksum = $this->container->get('cache_tags.invalidator.checksum');
    $before = $checksum->getCurrentChecksum(['idea:' . $id]);

    $user->block()->save();
    $this->assertSame(2, $this->votes->count($id));
    $user->delete();
    $this->assertSame(1, $this->votes->count($id));
    $this->assertFalse($checksum->isValid($before, ['idea:' . $id]));
  }

  /**
   * The ways to cancel an account do to ideas what they do to all content.
   */
  public function testCancelledAuthor(): void {
    $author = $this->createUser();
    $idea = $this->createIdea(['uid' => $author->id()]);
    $this->votes->add((int) $idea->id(), 7);
    $module_handler = $this->container->get('module_handler');

    $module_handler->invokeAll('user_cancel', [[], $author, 'user_cancel_block']);
    $this->assertTrue($this->reload($idea)->isPublished());

    $module_handler->invokeAll('user_cancel', [[], $author, 'user_cancel_block_unpublish']);
    $this->assertFalse($this->reload($idea)->isPublished());

    $module_handler->invokeAll('user_cancel', [[], $author, 'user_cancel_reassign']);
    $this->assertEquals(0, $this->reload($idea)->getOwnerId());

    $this->reload($idea)->setOwner($author)->save();
    $author->delete();
    $this->assertNull($this->reload($idea));
    $this->assertSame(0, $this->votes->count((int) $idea->id()));
  }

}
