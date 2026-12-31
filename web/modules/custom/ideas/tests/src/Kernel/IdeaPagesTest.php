<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\ideas\Entity\Idea;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests posting, editing, hiding and listing ideas.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaPagesTest extends IdeasKernelTestBase {

  /**
   * Tests that the module gives no permissions to anybody.
   */
  public function testInstallGrantsNothing(): void {
    $this->container->get('module_installer')->uninstall(['ideas']);
    $this->container->get('module_installer')->install(['ideas']);
    foreach (Role::loadMultiple(['anonymous', 'authenticated']) as $role) {
      $this->assertSame([], preg_grep('/ ideas$/', $role->getPermissions()));
    }
  }

  /**
   * Tests posting an idea and editing it as its author.
   */
  public function testAuthor(): void {
    $this->visitAs(NULL, '/ideas/add', 403);
    $this->visitAs($this->author, '/ideas/add');
    $this->assertSession()->fieldNotExists('Status');
    $this->assertSession()->fieldNotExists('Published');

    // Both fields are required.
    $this->submitForm([], 'Save');
    $this->assertSession()->pageTextContains('Title field is required.');
    $this->assertSession()->pageTextContains('Description field is required.');
    $this->assertEmpty(Idea::loadMultiple());

    $this->submitForm(['Title' => 'Dark <b>mode</b>', 'Description' => "First line\n<em>Second</em> line"], 'Save');
    $ideas = Idea::loadMultiple();
    $this->assertCount(1, $ideas);
    $idea = reset($ideas);
    $this->assertTrue($idea->isPublished());
    $this->assertSame('open', $idea->getStatus()->value);
    $this->assertSame($this->author->id(), $idea->getOwnerId());
    $this->assertStringEndsWith('/ideas/' . $idea->id(), $this->getUrl());
    $this->assertSession()->elementTextEquals('css', 'h1', 'Dark <b>mode</b>');
    $this->assertSession()->pageTextContains('<em>Second</em> line');
    $this->assertSession()->pageTextContains('Open');
    $this->assertVotesShown(0, $idea);

    $edit_path = '/ideas/' . $idea->id() . '/edit';
    $this->visitAs(NULL, $edit_path, 403);
    $this->visitAs($this->member, $edit_path, 403);
    $this->visitAs($this->author, $edit_path);
    $this->assertSession()->fieldNotExists('Status');
    $this->assertSession()->fieldNotExists('Published');
    $this->submitForm(['Title' => 'Light mode'], 'Save');
    $this->assertStringEndsWith('/ideas/' . $idea->id(), $this->getUrl());
    $this->assertSame('Light mode', $this->reload($idea)->label());

    foreach (['planned', 'done', 'declined'] as $state) {
      $this->reload($idea)->set('state', $state)->save();
      $this->visitAs($this->author, $edit_path, 403);
    }
  }

  /**
   * Tests that nobody owns the ideas of anonymous visitors.
   */
  public function testAnonymousAuthor(): void {
    Role::load('anonymous')->grantPermission('create ideas')->save();
    $idea = $this->createIdea('Anonymous idea', ['uid' => 0]);
    $this->visitAs(NULL, '/ideas/add');
    $this->visitAs(NULL, '/ideas/' . $idea->id() . '/edit', 403);
  }

  /**
   * Tests editing as a moderator, and hiding an idea.
   */
  public function testModerator(): void {
    $idea = $this->createIdea('Secret plan');
    $path = '/ideas/' . $idea->id();

    $this->visitAs($this->moderator, '/ideas/add');
    $this->assertSession()->fieldNotExists('Status');
    $this->assertSession()->fieldNotExists('Published');

    $this->visitAs($this->moderator, $path . '/edit');
    $options = $this->assertSession()->selectExists('Status')->findAll('css', 'option');
    $this->assertSame(['Open', 'Planned', 'Done', 'Declined'], array_map(static fn ($option): string => $option->getText(), $options));
    $this->submitForm(['Status' => 'planned', 'Published' => FALSE], 'Save');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Planned');
    $this->assertFalse($this->reload($idea)->isPublished());

    // Also not for the author of an idea that is open.
    $this->reload($idea)->set('state', 'open')->save();
    foreach ([NULL, $this->member, $this->author] as $account) {
      foreach (['', '/edit', '/merge'] as $suffix) {
        $this->visitAs($account, $path . $suffix, 403);
        $this->assertSession()->responseNotContains('Secret plan');
      }
      $this->visitAs($account, '/ideas');
      $this->assertSession()->responseNotContains('Secret plan');
    }
    // The board is the public one for moderators too.
    $this->visitAs($this->moderator, '/ideas');
    $this->assertSession()->responseNotContains('Secret plan');
  }

  /**
   * Tests that an outdated form does not overwrite newer changes.
   */
  public function testOutdatedForm(): void {
    $idea = $this->createIdea('Idea', ['changed' => 1000]);
    $this->visitAs($this->author, '/ideas/' . $idea->id() . '/edit');
    $this->reload($idea)->set('title', 'Changed by a moderator')->save();
    $this->submitForm(['Title' => 'Changed by the author'], 'Save');
    $this->assertSession()->pageTextContains('modified by another user');
    $this->assertSame('Changed by a moderator', $this->reload($idea)->label());
  }

  /**
   * Tests who may view the board and the ideas.
   */
  public function testViewPermission(): void {
    $idea = $this->createIdea('Idea');
    Role::load('anonymous')->revokePermission('view ideas')->save();
    $this->visitAs(NULL, '/ideas', 403);
    $this->visitAs(NULL, '/ideas/' . $idea->id(), 403);
    $this->visitAs(NULL, '/ideas/999', 404);
  }

  /**
   * Tests the order, the filter and the pager of the board.
   */
  public function testBoard(): void {
    $this->visitAs(NULL, '/ideas');
    $this->assertSame([], $this->getBoardTitles());

    $old = $this->createIdea('Old', ['created' => 100]);
    $new = $this->createIdea('New', ['created' => 200]);
    $this->createIdea('Same second', ['created' => 200]);
    $popular = $this->createIdea('Popular', ['created' => 50, 'state' => 'planned']);
    $done = $this->createIdea('Done one', ['created' => 10]);
    $this->vote($popular, $this->author, $this->member);
    $this->vote($done, $this->author);
    $done->set('state', 'done')->save();

    $this->visitAs(NULL, '/ideas');
    $this->assertSame(['Popular', 'Done one', 'Same second', 'New', 'Old'], $this->getBoardTitles());
    $this->assertVotesShown(2, $popular);
    $this->assertVotesShown(1, $done);
    $this->assertVotesShown(0, $old);
    $row = $this->getSession()->getPage()->find('css', 'table tbody tr');
    $this->assertSame('Popular Planned 2', $row->getText());
    $this->clickLink('New');
    $this->assertStringEndsWith('/ideas/' . $new->id(), $this->getUrl());

    $expected = [
      'open' => ['Same second', 'New', 'Old'],
      'planned' => ['Popular'],
      'done' => ['Done one'],
      'declined' => [],
    ];
    foreach ($expected as $status => $titles) {
      $this->visitAs(NULL, '/ideas?status=' . $status);
      $this->assertSame($titles, $this->getBoardTitles());
    }
    $this->visitAs(NULL, '/ideas?status=nonsense', 404);

    for ($i = 1; $i <= 21; $i++) {
      $this->createIdea('Declined ' . $i, ['created' => 1000 + $i, 'state' => 'declined']);
    }
    $this->visitAs(NULL, '/ideas?status=declined');
    $this->assertCount(20, $this->getBoardTitles());
    $this->assertSame('Declined 21', $this->getBoardTitles()[0]);
    $this->visitAs(NULL, '/ideas?status=declined&page=1');
    $this->assertSame(['Declined 1'], $this->getBoardTitles());
    $this->visitAs(NULL, '/ideas?page=1');
    $this->assertCount(6, $this->getBoardTitles());
  }

}
