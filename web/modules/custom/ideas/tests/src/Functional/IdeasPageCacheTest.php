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
    }
  }

}
