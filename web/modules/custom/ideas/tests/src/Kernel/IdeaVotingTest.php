<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests voting, and what happens when accounts are cancelled.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaVotingTest extends IdeasKernelTestBase {

  /**
   * Tests giving a vote and taking it back.
   */
  public function testVoting(): void {
    $idea = $this->createIdea('Idea');
    $path = '/ideas/' . $idea->id();
    $this->vote($idea, $this->author);

    $this->visitAs($this->member, $path);
    $this->assertVotesShown(1, $idea);
    $this->assertSession()->buttonNotExists('Remove vote');
    $this->submitForm([], 'Vote');
    $this->assertStringEndsWith($path, $this->getUrl());
    $this->assertVotesShown(2, $idea);
    $this->assertSession()->buttonNotExists('Vote');

    // The names of the voters are nowhere, not even for moderators.
    $this->visitAs($this->moderator, $path);
    $this->assertSession()->pageTextNotContains('member');

    $this->visitAs($this->member, $path);
    $this->submitForm([], 'Remove vote');
    $this->assertVotesShown(1, $idea);
    $this->assertSession()->buttonExists('Vote');
  }

  /**
   * Tests that a button on an outdated page does not do the opposite.
   */
  public function testOutdatedPage(): void {
    $idea = $this->createIdea('Idea');
    $this->visitAs($this->member, '/ideas/' . $idea->id());
    $this->vote($idea, $this->member);
    $this->submitForm([], 'Vote');
    $this->assertVotesShown(1, $idea);

    // A person has one vote, however often it is given.
    $this->vote($idea, $this->member, $this->member);
    $this->assertSame(1, $this->votes()->count((int) $idea->id()));
  }

  /**
   * Tests who may vote, and when.
   */
  public function testVoteAccess(): void {
    $idea = $this->createIdea('Idea');
    $path = '/ideas/' . $idea->id();
    $this->vote($idea, $this->member);

    Role::load('anonymous')->grantPermission('vote on ideas')->save();
    $only_view = $this->createUser(['view ideas']);
    foreach ([NULL, $only_view, $this->moderator] as $account) {
      $this->visitAs($account, $path);
      $this->assertSession()->buttonNotExists('Vote');
      $this->assertSession()->buttonNotExists('Remove vote');
    }

    $this->reload($idea)->set('state', 'planned')->save();
    $this->visitAs($this->member, $path);
    $this->assertSession()->buttonExists('Remove vote');
    $this->visitAs($this->author, $path);
    $this->assertSession()->buttonExists('Vote');

    foreach (['done', 'declined'] as $state) {
      $this->reload($idea)->set('state', $state)->save();
      foreach ([$this->member, $this->author] as $account) {
        $this->visitAs($account, $path);
        $this->assertVotesShown(1, $idea);
        $this->assertSession()->buttonNotExists('Vote');
        $this->assertSession()->buttonNotExists('Remove vote');
      }
      $this->assertFalse($this->votes()->add((int) $idea->id(), (int) $this->author->id()));
      $this->assertFalse($this->votes()->remove((int) $idea->id(), (int) $this->member->id()));
      $this->assertSame(1, $this->votes()->count((int) $idea->id()));
    }
  }

  /**
   * Tests that the votes of a deleted account no longer count.
   */
  public function testDeletedVoter(): void {
    $idea = $this->createIdea('Idea');
    $closed = $this->createIdea('Closed');
    $this->vote($idea, $this->author, $this->member);
    $this->vote($closed, $this->member);
    $closed->set('state', 'done')->save();

    $this->member->delete();
    $this->visitAs(NULL, '/ideas');
    $this->assertVotesShown(1, $idea);
    $this->assertVotesShown(0, $closed);
  }

  /**
   * Tests what happens with the ideas of cancelled accounts.
   */
  public function testCancelledAuthor(): void {
    $idea = $this->createIdea('Idea');
    $this->vote($idea, $this->member);
    $hooks = $this->container->get('module_handler');

    $hooks->invokeAll('user_cancel', [[], $this->author, 'user_cancel_block']);
    $this->assertTrue($this->reload($idea)->isPublished());
    $hooks->invokeAll('user_cancel', [[], $this->author, 'user_cancel_block_unpublish']);
    $this->assertFalse($this->reload($idea)->isPublished());

    $hooks->invokeAll('user_cancel', [[], $this->author, 'user_cancel_reassign']);
    $this->author->delete();
    $this->assertSame(0, (int) $this->reload($idea)->getOwnerId());
    $this->assertSame(1, $this->votes()->count((int) $idea->id()));

    $other = $this->createIdea('Other', ['uid' => $this->member->id()]);
    $this->vote($other, $this->moderator);
    $this->member->delete();
    $this->assertNull($this->reload($other));
    $this->assertSame(0, $this->votes()->count((int) $other->id()));
  }

}
