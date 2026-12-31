<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests writing, editing, hiding and voting in the browser.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaPagesTest extends IdeasBrowserTestBase {

  /**
   * Tests adding and editing ideas.
   */
  public function testForms(): void {
    $assert = $this->assertSession();
    $this->drupalGet('/ideas/add');
    $assert->statusCodeEquals(403);

    $this->drupalLogin($this->user);
    $this->drupalGet('/ideas/add');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $this->submitForm(['Title' => 'Dark mode'], 'Save');
    $assert->pageTextContains('Description field is required.');
    $this->submitForm(['Title' => 'Dark <b>mode</b>', 'Description' => "Dark\n<script>alert(1)</script>"], 'Save');
    $assert->addressEquals('/ideas/1');
    $assert->pageTextContains('Dark <b>mode</b>');
    $assert->pageTextContains('<script>alert(1)</script>');
    $assert->pageTextContains('Open');

    // The author can edit, but not decide.
    $this->drupalGet('/ideas/1/edit');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $this->submitForm(['Title' => 'Night mode'], 'Save');
    $assert->addressEquals('/ideas/1');
    $assert->pageTextContains('Night mode');

    // Other people cannot.
    $this->drupalLogin($this->drupalCreateUser(['view ideas', 'create ideas']));
    $this->drupalGet('/ideas/1/edit');
    $assert->statusCodeEquals(403);

    $this->drupalLogin($this->moderator);
    $this->drupalGet('/ideas/add');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $this->drupalGet('/ideas/1/edit');
    $assert->checkboxChecked('Published');
    $assert->fieldValueEquals('Status', 'open');
    $this->submitForm(['Status' => 'planned'], 'Save');
    $assert->addressEquals('/ideas/1');
    $assert->pageTextContains('Planned');

    $this->drupalLogin($this->user);
    $this->drupalGet('/ideas/1/edit');
    $assert->statusCodeEquals(403);
  }

  /**
   * A form that was opened before somebody else saved does not undo that.
   */
  public function testSimultaneousEdit(): void {
    $idea = $this->createIdea('Dark mode', ['changed' => 1000]);
    $this->drupalLogin($this->user);
    $this->drupalGet($idea->toUrl('edit-form'));
    $idea->set('title', 'Changed by a moderator')->save();
    $this->submitForm(['Title' => 'Changed by the author'], 'Save');
    $this->assertSession()->pageTextContains('has either been modified by another user');
  }

  /**
   * Tests giving and taking back a vote.
   */
  public function testVoting(): void {
    $assert = $this->assertSession();
    $idea = $this->createIdea('Dark mode', [], 2);

    // Fill the page cache.
    foreach (['/ideas', '/ideas/1'] as $path) {
      $this->drupalGet($path);
      $this->assertVotes(2, $idea);
      $assert->buttonNotExists('Vote');
      $this->drupalGet($path);
      $assert->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    }

    $this->drupalLogin($this->user);
    $this->drupalGet('/ideas/1');
    $vote_form = $this->getSession()->getPage()->find('css', 'form.ideas-vote-form');
    $values = [];
    foreach ($vote_form->findAll('css', 'input') as $input) {
      $values[$input->getAttribute('name')] = $input->getAttribute('value');
    }
    $this->submitForm([], 'Vote');
    $assert->addressEquals('/ideas/1');
    $this->assertVotes(3, $idea);
    $assert->buttonNotExists('Vote');
    $assert->buttonExists('Remove vote');

    // The second request of a double click does not take the vote back.
    $this->getSession()->getDriver()->getClient()->request('POST', $this->buildUrl('/ideas/1'), $values);
    $this->assertVotes(3, $idea);
    $assert->buttonExists('Remove vote');

    // The next user has their own button.
    $this->drupalLogin($this->drupalCreateUser(['view ideas', 'vote on ideas']));
    $this->drupalGet('/ideas/1');
    $assert->buttonExists('Vote');

    // Everybody sees the new number.
    $this->drupalLogout();
    foreach (['/ideas', '/ideas/1'] as $path) {
      $this->drupalGet($path);
      $this->assertVotes(3, $idea);
    }

    $this->drupalLogin($this->user);
    $this->drupalGet('/ideas/1');
    $this->submitForm([], 'Remove vote');
    $this->assertVotes(2, $idea);
    $assert->buttonExists('Vote');
    $this->submitForm([], 'Vote');

    // When it is done the number stays, but the button does not.
    $this->drupalGet('/ideas/1');
    $idea->set('status', 'done')->save();
    $this->submitForm([], 'Remove vote');
    $this->assertVotes(3, $idea);
    $assert->buttonNotExists('Vote');
    $assert->buttonNotExists('Remove vote');

    // The vote goes with the account.
    $this->drupalLogout();
    $this->drupalGet('/ideas/1');
    $this->assertVotes(3, $idea);
    $this->user->delete();
    $this->drupalGet('/ideas');
    $assert->pageTextContains('There are no ideas here yet.');
  }

  /**
   * Who may not vote has no button.
   */
  public function testNoVotingWithoutPermission(): void {
    $this->createIdea('Dark mode');
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermissions(['vote on ideas'])->save();
    $this->drupalGet('/ideas/1');
    $this->assertSession()->buttonNotExists('Vote');
    $this->drupalLogin($this->moderator);
    $this->drupalGet('/ideas/1');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->buttonNotExists('Vote');
  }

  /**
   * A hidden idea exists only for moderators.
   */
  public function testHiding(): void {
    $assert = $this->assertSession();
    $this->createIdea('Dark mode');
    foreach (['/ideas', '/ideas/1'] as $path) {
      $this->drupalGet($path);
      $assert->pageTextContains('Dark mode');
    }

    $this->drupalLogin($this->moderator);
    $this->drupalGet('/ideas/1/edit');
    $this->submitForm(['Published' => FALSE], 'Save');
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('Dark mode');
    // The board has only published ideas, for everybody.
    $this->drupalGet('/ideas');
    $assert->pageTextNotContains('Dark mode');

    $check = function () use ($assert): void {
      $this->drupalGet('/ideas');
      $assert->pageTextNotContains('Dark mode');
      foreach (['/ideas/1', '/ideas/1/edit', '/ideas/1/merge'] as $path) {
        $this->drupalGet($path);
        $assert->statusCodeEquals(403);
        $assert->responseNotContains('Dark mode');
      }
    };
    $this->drupalLogout();
    $check();
    $this->drupalLogin($this->user);
    $check();
  }

}
