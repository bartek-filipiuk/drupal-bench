<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the board, the forms and voting in the browser.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaPagesTest extends IdeasKernelTestBase {

  /**
   * Tests adding and editing an idea.
   */
  public function testAddAndEdit(): void {
    $this->setCurrentUser($this->author);
    $this->assertStatus(200, '/ideas/add');
    $assert = $this->assertSession();
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $page = $this->getSession()->getPage();
    $page->fillField('Title', 'Dark <mode>');
    $this->press('Save');
    $assert->pageTextContains('Description field is required.');
    $page->fillField('Description', '<b>Please</b>');
    $this->press('Save');

    $idea = Idea::load(1);
    $this->assertOnIdea($idea);
    $assert->responseContains('&lt;b&gt;Please&lt;/b&gt;');
    $assert->pageTextContains('Open');
    $this->assertVotesShown($idea, 0);
    $this->assertTrue($idea->isPublished());
    $this->assertSame(IdeaStatus::Open, $idea->getStatus());
    $this->assertEquals($this->author->id(), $idea->getOwnerId());

    // The author edits title and description only.
    $this->assertStatus(200, '/ideas/1/edit');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $page->fillField('Title', 'Dark mode');
    $this->press('Save');
    $this->assertOnIdea($idea);
    $this->assertSame('Dark mode', $this->reload($idea)->label());

    // Nobody else does, except for moderators, who see more fields.
    $this->setCurrentUser($this->member);
    $this->assertStatus(403, '/ideas/1/edit');
    $this->setCurrentUser($this->moderator);
    $this->assertStatus(200, '/ideas/1/edit');
    $assert->checkboxChecked('Published');
    $page->selectFieldOption('Status', 'Planned');
    $this->press('Save');
    $this->assertOnIdea($idea);
    $assert->pageTextContains('Planned');

    $this->setCurrentUser($this->author);
    $this->assertStatus(403, '/ideas/1/edit');

    // A moderator hides it, and still gets to its page.
    $this->setCurrentUser($this->moderator);
    $this->drupalGet('/ideas/1/edit');
    $page->uncheckField('Published');
    $this->press('Save');
    $this->assertOnIdea($idea);
    $this->assertFalse($this->reload($idea)->isPublished());
  }

  /**
   * Tests that the edit form does not overwrite what was saved meanwhile.
   */
  public function testConcurrentEdit(): void {
    $idea = $this->createIdea('First', ['changed' => 1000]);
    $this->setCurrentUser($this->moderator);
    $this->drupalGet('/ideas/1/edit');
    $this->reload($idea)->set('title', 'Second')->save();
    $this->press('Save');
    $this->assertSession()->pageTextContains('has either been modified by another user');
    $this->assertSame('Second', $this->reload($idea)->label());
  }

  /**
   * Tests order, status filter and pager of the board.
   */
  public function testBoard(): void {
    $this->setCurrentUser($this->createUser(['view ideas']));
    $this->assertSame([], $this->getBoard());

    $old = $this->createIdea('Old', ['created' => 1000]);
    $new = $this->createIdea('New', ['created' => 3000]);
    // The same second as the one before.
    $this->createIdea('Newer', ['created' => 3000]);
    $popular = $this->createIdea('Popular', ['created' => 2000, 'status' => 'planned']);
    $this->createIdea('Secret', ['created' => 4000])->setUnpublished()->save();
    $this->addVotes($popular, 2);
    $this->addVotes($old, 1);

    $this->assertSame(['Popular', 'Old', 'Newer', 'New'], $this->getBoard());
    $this->assertVotesShown($popular, 2);
    $this->assertVotesShown($new, 0);
    $this->assertSession()->linkByHrefExists($popular->toUrl()->toString());

    // The order changes at once.
    $this->addVotes($new, 3);
    $this->assertSame(['New', 'Popular', 'Old', 'Newer'], $this->getBoard());

    $this->assertSame(['Popular'], $this->getBoard(['status' => 'planned']));
    $this->assertSame(['New', 'Old', 'Newer'], $this->getBoard(['status' => 'open']));
    $this->assertSame([], $this->getBoard(['status' => 'done']));
    $this->assertSame([], $this->getBoard(['status' => 'nonsense']));
    $this->assertSame([], $this->getBoard(['status' => ['planned']]));

    for ($i = 0; $i < 18; $i++) {
      $this->createIdea("More $i", ['created' => 10]);
    }
    $this->assertCount(20, $this->getBoard());
    $this->assertCount(2, $this->getBoard(['page' => 1]));
    $this->assertCount(1, $this->getBoard(['page' => 1, 'status' => 'open']));

    // The board is the same for moderators.
    $this->setCurrentUser($this->moderator);
    $this->assertNotContains('Secret', $this->getBoard());

    $this->setCurrentUser($this->createUser());
    $this->assertStatus(403, '/ideas');
  }

  /**
   * Tests the vote buttons.
   */
  public function testVoting(): void {
    $idea = $this->createIdea('Idea');
    $this->setCurrentUser($this->member);
    $this->drupalGet('/ideas/1');
    $this->assertVoteButton('Vote');
    $this->press('Vote');
    $this->assertOnIdea($idea);
    $this->assertVotesShown($idea, 1);
    $this->assertVoteButton('Remove vote');

    // The same page for others.
    $this->setCurrentUser($this->author);
    $this->drupalGet('/ideas/1');
    $this->assertVotesShown($idea, 1);
    $this->assertVoteButton('Vote');

    // The button of an outdated page does what it says, not the opposite.
    $this->votes()->add($idea, $this->author);
    $this->press('Vote');
    $this->assertVotesShown($idea, 2);
    $this->assertTrue($this->votes()->hasVoted($idea, $this->author));

    $this->setStatus($idea, IdeaStatus::Planned);
    $this->drupalGet('/ideas/1');
    $this->press('Remove vote');
    $this->assertVotesShown($idea, 1);
    $this->assertVoteButton('Vote');

    foreach ([IdeaStatus::Done, IdeaStatus::Declined] as $status) {
      $this->setStatus($idea, $status);
      $this->drupalGet('/ideas/1');
      $this->assertVotesShown($idea, 1);
      $this->assertVoteButton(NULL);
      $this->assertStatus(403, '/ideas/1/vote');
      $this->assertStatus(403, '/ideas/1/remove-vote');
      // Also when the status changed after the access check.
      $this->assertFalse($this->votes()->add($idea, $this->author));
      $this->assertFalse($this->votes()->remove($idea, $this->member));
    }
    $this->assertSame(1, $this->countVotes($idea));
  }

  /**
   * Tests who gets no vote button.
   */
  public function testVotingAccess(): void {
    $idea = $this->createIdea('Idea');
    // An anonymous visitor is not a person who can be recognized.
    $this->config('user.role.anonymous')->set('permissions', ['view ideas', 'vote on ideas', 'create ideas'])->save();
    $this->setCurrentUser($this->createUser(['view ideas']));
    $this->drupalGet('/ideas/1');
    $this->assertVotesShown($idea, 0);
    $this->assertVoteButton(NULL);
    $this->assertStatus(403, '/ideas/1/vote');

    $this->setUpCurrentUser(['uid' => 0]);
    $this->drupalGet('/ideas/1');
    $this->assertVotesShown($idea, 0);
    $this->assertVoteButton(NULL);
    $this->assertStatus(403, '/ideas/1/vote');

    // Ideas of anonymous visitors belong to none of them.
    $this->createIdea('Anonymous', ['uid' => 0]);
    $this->assertStatus(200, '/ideas/2');
    $this->assertStatus(403, '/ideas/2/edit');
  }

  /**
   * Tests that a hidden idea looks like one that does not exist.
   */
  public function testHiddenIdea(): void {
    $idea = $this->createIdea('Secret');
    $this->createIdea('Merged', ['merged_into' => $idea->id()]);
    $this->setCurrentUser($this->author);
    $this->assertStatus(200, '/ideas/1');
    $this->assertStatus(200, '/ideas/2');

    $this->reload($idea)->setUnpublished()->save();
    foreach ([$this->author, $this->member] as $account) {
      $this->setCurrentUser($account);
      foreach (['', '/edit', '/merge', '/vote', '/remove-vote'] as $page) {
        $this->assertStatus(404, "/ideas/1$page");
        $this->assertSession()->pageTextNotContains('Secret');
        $this->assertStatus(404, "/ideas/2$page");
      }
    }
    $this->setCurrentUser($this->moderator);
    $this->assertStatus(200, '/ideas/1');
    $this->assertStatus(200, '/ideas/1/edit');

    $this->reload($idea)->setPublished()->save();
    $this->setCurrentUser($this->author);
    $this->assertStatus(200, '/ideas/1');
    $this->assertStatus(200, '/ideas/2');
  }

  /**
   * Tests the merge form and the addresses of merged ideas.
   */
  public function testMerge(): void {
    $first = $this->createIdea('First');
    $second = $this->createIdea('Same');
    $third = $this->createIdea('Same');
    $this->createIdea('Secret')->setUnpublished()->save();
    foreach ([$first, $second] as $idea) {
      $this->votes()->add($idea, $this->member);
      $this->addVotes($idea, 1);
    }

    $this->setCurrentUser($this->author);
    $this->assertStatus(403, '/ideas/1/merge');

    $this->setCurrentUser($this->moderator);
    $this->assertStatus(200, '/ideas/1/merge');
    $options = $this->assertSession()->selectExists('Merge into')->findAll('css', 'option');
    $this->assertSame(
      ['- Select -', 'Same (2)', 'Same (3)', 'Secret'],
      array_map(fn ($option) => $option->getText(), $options),
    );
    $this->getSession()->getPage()->selectFieldOption('Merge into', '2');
    $this->press('Merge');
    $this->assertOnIdea($second);
    $this->assertVotesShown($second, 3);

    // A merged idea cannot be merged again, and nothing into it.
    $this->assertStatus(403, '/ideas/1/merge');
    $this->assertStatus(200, '/ideas/2/merge');
    $this->assertSession()->optionNotExists('Merge into', 'First');
    $this->getSession()->getPage()->selectFieldOption('Merge into', '3');
    $this->press('Merge');
    $this->assertOnIdea($third);
    $this->assertVotesShown($third, 3);

    $this->setCurrentUser($this->author);
    $this->assertSame(['Same'], $this->getBoard());
    foreach (['/ideas/1', '/ideas/2'] as $path) {
      $this->drupalGet($path);
      $this->assertOnIdea($third);
    }
    $this->assertStatus(403, '/ideas/1/edit');
    $this->assertStatus(403, '/ideas/1/vote');
  }

}
