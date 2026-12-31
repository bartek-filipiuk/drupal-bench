<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Drupal\ideas\IdeaVotes;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the board and merging in the browser.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class BoardAndMergeTest extends IdeasBrowserTestBase {

  /**
   * Tests the order, the filter and the pages of the board.
   */
  public function testBoard(): void {
    $assert = $this->assertSession();
    $this->drupalGet('/ideas');
    $assert->pageTextContains('There are no ideas here yet.');

    $this->createIdea('Old', ['created' => 1000], 1);
    $this->createIdea('Popular', ['created' => 500, 'status' => 'planned'], 2);
    $this->createIdea('New', ['created' => 2000], 1);
    $this->createIdea('New too', ['created' => 2000], 1);
    $this->createIdea('Hidden', ['published' => FALSE], 5);
    $this->drupalGet('/ideas');
    $this->assertBoard(['Popular', 'New too', 'New', 'Old']);
    $assert->elementTextContains('css', 'tbody tr:first-child', 'Planned');

    $this->drupalGet('/ideas', ['query' => ['status' => 'planned']]);
    $this->assertBoard(['Popular']);
    $this->drupalGet('/ideas', ['query' => ['status' => 'open']]);
    $this->assertBoard(['New too', 'New', 'Old']);
    $this->drupalGet('/ideas', ['query' => ['status' => 'declined']]);
    $this->assertBoard([]);
    $this->drupalGet('/ideas', ['query' => ['status' => 'nonsense']]);
    $this->assertBoard(['Popular', 'New too', 'New', 'Old']);
    $this->drupalGet('/ideas', ['query' => ['status' => ['planned']]]);
    $assert->statusCodeEquals(200);

    for ($i = 1; $i <= 18; $i++) {
      $this->createIdea("Idea $i", ['created' => 3000 + $i]);
    }
    $this->drupalGet('/ideas');
    $assert->elementsCount('css', 'tbody tr', 20);
    $this->drupalGet('/ideas', ['query' => ['page' => 1]]);
    $this->assertBoard(['Idea 2', 'Idea 1']);
    // The pager keeps the filter: 3 and 18 open ones.
    $this->drupalGet('/ideas', ['query' => ['status' => 'open']]);
    $this->clickLink('Next page');
    $this->assertBoard(['Idea 1']);

    Role::load(RoleInterface::ANONYMOUS_ID)->revokePermissions(['view ideas'])->save();
    $this->drupalGet('/ideas');
    $assert->statusCodeEquals(403);
  }

  /**
   * Tests merging, and merging the target again.
   */
  public function testMerge(): void {
    $assert = $this->assertSession();
    $a = $this->createIdea('Dark mode', [], 2);
    $b = $this->createIdea('Night mode', [], 1);
    $c = $this->createIdea('Night mode');
    $votes = \Drupal::service(IdeaVotes::class);
    $votes->add((int) $a->id(), (int) $this->user->id());
    // Fill the page cache.
    foreach (['/ideas', '/ideas/1', '/ideas/2'] as $path) {
      $this->drupalGet($path);
    }
    $this->drupalGet('/ideas/1/merge');
    $assert->statusCodeEquals(403);

    $this->drupalLogin($this->moderator);
    $this->drupalGet('/ideas/1/merge');
    $assert->optionNotExists('Merge into', 'Dark mode');
    $this->submitForm([], 'Merge');
    $assert->pageTextContains('Merge into field is required.');
    // Two ideas with the same title can be told apart.
    $assert->optionExists('Merge into', 'Night mode (2)');
    $assert->optionExists('Merge into', 'Night mode (3)');
    $this->submitForm(['Merge into' => 2], 'Merge');
    $assert->addressEquals('/ideas/2');
    $this->assertVotes(3, $b);
    $this->drupalGet('/ideas/1/merge');
    $assert->statusCodeEquals(403);

    $this->drupalLogout();
    $this->drupalGet('/ideas');
    $this->assertBoard(['Night mode', 'Night mode']);
    $this->assertVotes(3, $b);
    $this->drupalGet('/ideas/1');
    $assert->addressEquals('/ideas/2');
    $this->assertVotes(3, $b);

    // A merged idea cannot be chosen.
    $this->drupalLogin($this->moderator);
    $this->drupalGet('/ideas/2/merge');
    $assert->optionNotExists('Merge into', 'Dark mode');
    $assert->optionExists('Merge into', 'Night mode');
    $this->submitForm(['Merge into' => 3], 'Merge');
    $assert->addressEquals('/ideas/3');

    $this->drupalLogout();
    foreach (['/ideas/1', '/ideas/2'] as $path) {
      $this->drupalGet($path);
      $assert->addressEquals('/ideas/3');
      $this->assertVotes(3, $c);
    }

    // A hidden target stays hidden, a deleted one is gone.
    $c->setUnpublished()->save();
    $this->drupalGet('/ideas/1');
    $assert->statusCodeEquals(403);
    $assert->responseNotContains('Night mode');
    $c->delete();
    $this->drupalGet('/ideas/1');
    $assert->statusCodeEquals(404);
    $this->drupalGet('/ideas');
    $this->assertBoard([]);
  }

}
