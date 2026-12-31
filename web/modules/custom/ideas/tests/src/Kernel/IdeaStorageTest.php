<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\ideas\IdeaMerger;
use Drupal\user\AccountCancellation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests votes, merging and deleted accounts.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaStorageTest extends IdeasKernelTestBase {

  /**
   * Tests that installing gives the permissions to no role.
   */
  public function testPermissions(): void {
    $permissions = array_keys($this->container->get('user.permissions')->getPermissions());
    foreach (['view ideas', 'create ideas', 'vote on ideas', 'administer ideas'] as $permission) {
      $this->assertContains($permission, $permissions);
    }
    $this->assertDirectoryDoesNotExist($this->container->get('extension.list.module')->getPath('ideas') . '/config');
  }

  /**
   * Tests that one person has one vote.
   */
  public function testVotes(): void {
    $idea = $this->createIdea('Idea');
    $this->assertTrue($this->votes()->add($idea, $this->member));
    $this->assertTrue($this->votes()->add($idea, $this->member));
    $this->assertSame(1, $this->countVotes($idea));
    $this->assertTrue($this->votes()->remove($idea, $this->member));
    $this->assertTrue($this->votes()->remove($idea, $this->member));
    $this->assertSame(0, $this->countVotes($idea));

    $this->votes()->add($idea, $this->member);
    $idea->delete();
    $this->assertSame(0, $this->countVotes($idea));
    $this->assertFalse($this->votes()->add($idea, $this->member));

    $this->expectException(\InvalidArgumentException::class);
    $this->votes()->add($idea, $this->setUpCurrentUser(['uid' => 0]));
  }

  /**
   * Tests merging, also with ideas that were loaded before another merge.
   */
  public function testMerge(): void {
    $merger = $this->container->get(IdeaMerger::class);
    [$a, $b, $c] = [$this->createIdea('A'), $this->createIdea('B'), $this->createIdea('C')];
    $this->votes()->add($a, $this->member);
    $this->votes()->add($b, $this->member);
    $this->votes()->add($a, $this->author);

    $this->assertFalse($merger->merge($a, $a));
    $this->assertTrue($merger->merge($a, $b));
    $this->assertSame(0, $this->countVotes($a));
    $this->assertSame(2, $this->countVotes($b));

    // These objects do not know about the merge.
    $this->assertFalse($merger->merge($b, $a));
    $this->assertFalse($merger->merge($a, $c));
    $this->assertFalse($merger->merge($c, $a));
    $this->assertFalse($this->votes()->add($a, $this->moderator));

    // The first idea follows, so it does not depend on the second one.
    $this->assertTrue($merger->merge($b, $c));
    $this->reload($b)->delete();
    $this->assertEquals($c->id(), $this->reload($a)->getMergedInto()->id());
    $this->assertSame(2, $this->countVotes($c));

    // Without a target there is nothing left to show to the public.
    $this->reload($c)->delete();
    $a = $this->reload($a);
    $this->assertFalse($a->access('view', $this->author));
    $this->setCurrentUser($this->moderator);
    $this->drupalGet('/ideas/' . $a->id());
    $this->assertOnIdea($a);
  }

  /**
   * Tests what happens to votes and ideas of a cancelled account.
   */
  public function testCancelledAccount(): void {
    $idea = $this->createIdea('Idea');
    $by_member = $this->createIdea('By member', ['uid' => $this->member->id()]);
    $by_moderator = $this->createIdea('By moderator', ['uid' => $this->moderator->id()]);
    foreach ([$this->author, $this->member] as $account) {
      $this->votes()->add($idea, $account);
      $this->votes()->add($by_member, $account);
    }

    $this->cancel($this->moderator->id(), 'user_cancel_block_unpublish');
    $this->assertFalse($this->reload($by_moderator)->isPublished());

    $this->cancel($this->member->id(), 'user_cancel_reassign');
    $this->assertSame(1, $this->countVotes($idea));
    $this->assertSame(1, $this->countVotes($by_member));
    $this->assertEquals(0, $this->reload($by_member)->getOwnerId());

    $this->cancel($this->author->id(), 'user_cancel_delete');
    $this->assertNull($this->reload($idea));
    $this->assertSame(0, $this->countVotes($by_member));
  }

  /**
   * Cancels an account.
   */
  protected function cancel(int|string $uid, string $method): void {
    $this->container->get(AccountCancellation::class)->cancel([], (int) $uid, $method);
    $batch = &batch_get();
    $batch['progressive'] = FALSE;
    batch_process();
    $batch = [];
  }

}
