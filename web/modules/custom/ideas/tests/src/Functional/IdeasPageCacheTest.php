<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVoting;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that pages come from the cache and still show the current number.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeasPageCacheTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ideas'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Anonymous visitors see every new number, and only the first one waits.
   */
  public function testNumberForAnonymousVisitors(): void {
    Role::load('anonymous')->grantPermissions(['view ideas', 'vote on ideas'])->save();
    $idea = Idea::create(['title' => 'Dark mode', 'description' => 'Some text', 'uid' => 0]);
    $idea->save();
    $id = (int) $idea->id();
    $voter = $this->drupalCreateUser();
    $uid = (int) $voter->id();
    $voting = $this->container->get(IdeaVoting::class);

    $this->assertCachedPage($id, 0);
    $voting->vote($id, $uid);
    $this->assertCachedPage($id, 1);
    $voting->unvote($id, $uid);
    $this->assertCachedPage($id, 0);
    $voting->vote($id, $uid);
    $this->assertCachedPage($id, 1);
    $voter->delete();
    $this->assertCachedPage($id, 0);
  }

  /**
   * Asserts a fresh number first and the same page from the cache after it.
   */
  protected function assertCachedPage(int $id, int $votes): void {
    foreach (['MISS', 'HIT'] as $cache) {
      $this->drupalGet("ideas/$id");
      $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', $cache);
      $this->assertSame((string) $votes, $this->assertSession()->elementExists('css', "[data-idea-votes='$id']")->getHtml());
      // Not even when the role of anonymous visitors has the permission.
      $this->assertSession()->elementNotExists('css', 'form');
    }
  }

  /**
   * The board shows every change at once and comes from the cache otherwise.
   */
  public function testBoardForAnonymousVisitors(): void {
    Role::load('anonymous')->grantPermissions(['view ideas'])->save();
    $voting = $this->container->get(IdeaVoting::class);
    $voter = $this->drupalCreateUser();
    $this->assertCachedBoard([]);

    $old = Idea::create(['title' => 'Old', 'description' => 'Some text', 'uid' => 0, 'created' => 1000]);
    $old->save();
    $this->assertCachedBoard([$old->id() => '0']);
    $new = Idea::create(['title' => 'New', 'description' => 'Some text', 'uid' => $voter->id()]);
    $new->save();
    $this->assertCachedBoard([$new->id() => '0', $old->id() => '0']);

    $voting->vote((int) $old->id(), (int) $voter->id());
    $this->assertCachedBoard([$old->id() => '1', $new->id() => '0']);
    $voting->unvote((int) $old->id(), (int) $voter->id());
    $this->assertCachedBoard([$new->id() => '0', $old->id() => '0']);
    $voting->vote((int) $old->id(), (int) $voter->id());

    // Every filter is a page of its own, also one without any idea yet.
    $this->assertCachedBoard([], 'planned');
    $this->assertCachedBoard([$old->id() => '1', $new->id() => '0'], 'open');
    $old->set('status', 'planned')->save();
    $this->assertCachedBoard([$old->id() => '1'], 'planned');
    $this->assertCachedBoard([$new->id() => '0'], 'open');

    $old->setUnpublished()->save();
    $this->assertCachedBoard([$new->id() => '0']);
    $old->setPublished()->save();
    $this->assertCachedBoard([$old->id() => '1', $new->id() => '0']);

    // The vote and the idea of the account go with it.
    $voter->delete();
    $this->assertCachedBoard([$old->id() => '0']);
  }

  /**
   * Asserts a fresh board first and the same one from the cache after it.
   *
   * @param array<int|string, string> $votes
   *   The expected numbers of votes keyed by idea, in the order of the board.
   * @param string|null $status
   *   The status to filter by.
   */
  protected function assertCachedBoard(array $votes, ?string $status = NULL): void {
    foreach (['MISS', 'HIT'] as $cache) {
      $this->drupalGet('ideas', ['query' => array_filter(['status' => $status])]);
      $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', $cache);
      $shown = [];
      foreach ($this->getSession()->getPage()->findAll('css', '[data-idea-votes]') as $element) {
        $shown[$element->getAttribute('data-idea-votes')] = $element->getHtml();
      }
      $this->assertSame($votes, $shown);
    }
  }

  /**
   * The button of one person is not shown to the next one.
   */
  public function testButtonIsPersonal(): void {
    $assert = $this->assertSession();
    $permissions = ['view ideas', 'vote on ideas'];
    $role = $this->drupalCreateRole($permissions);
    [$ann, $bob] = [$this->drupalCreateUser(), $this->drupalCreateUser()];
    foreach ([$ann, $bob] as $account) {
      $account->addRole($role)->save();
    }
    $idea = Idea::create(['title' => 'Dark mode', 'description' => 'Some text', 'uid' => $ann->id()]);
    $idea->save();
    $this->container->get(IdeaVoting::class)->vote((int) $idea->id(), (int) $ann->id());

    foreach ([[$ann, 'Remove vote', 'Vote'], [$bob, 'Vote', 'Remove vote']] as [$account, $shown, $missing]) {
      $this->drupalLogin($account);
      // The second request would be the one from a cache.
      for ($i = 0; $i < 2; $i++) {
        $this->drupalGet($idea->toUrl());
        $assert->buttonExists($shown);
        $this->assertNull($this->getSession()->getPage()->find('css', "input[value='$missing']"));
        $assert->linkNotExists('Edit');
      }
      // The board is the same for everybody, so it says nothing about a person.
      $this->drupalGet('ideas');
      $assert->elementTextEquals('css', "[data-idea-votes='{$idea->id()}']", '1');
      $assert->elementNotExists('css', 'form');
      $assert->pageTextNotContains($ann->getAccountName());
    }
  }

}
