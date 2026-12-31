<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Drupal\Core\Url;
use Drupal\ideas\IdeaStorage;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Process\Process;

/**
 * Exercises the board through Drupal's non-JavaScript browser.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
final class IdeasTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ideas', 'page_cache', 'dynamic_page_cache', 'jsonapi'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Local server used when running PHPUnit with just SIMPLETEST_DB.
   */
  private Process $server;

  /**
   * {@inheritdoc}
   */
  protected function setupBaseUrl(): void {
    if (!getenv('SIMPLETEST_BASE_URL')) {
      $this->server = new Process([PHP_BINARY, '-S', '127.0.0.1:0', '.ht.router.php'], $this->root);
      $this->server->start();
      $this->server->waitUntil(static function ($type, $output) {
        if (preg_match('@http://127\.0\.0\.1:\d+@', $output, $matches)) {
          putenv('SIMPLETEST_BASE_URL=' . $matches[0]);
          return TRUE;
        }
        return FALSE;
      });
    }
    parent::setupBaseUrl();
  }

  /**
   * Tests per-user vote actions and cache invalidation for anonymous visitors.
   */
  public function testVoting(): void {
    $assert = $this->assertSession();
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['view ideas', 'vote on ideas']);
    $storage = $this->container->get(IdeaStorage::class);
    $voter = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $moderator = $this->drupalCreateUser(['administer ideas']);
    $id = $storage->create((int) $moderator->id(), 'Search', 'Improve results');
    $storage->edit($id, $moderator, 'Search', 'Improve results', 'planned', TRUE);
    $paths = ['ideas', Url::fromRoute('ideas.board', [], ['query' => ['status' => 'planned']]), "ideas/$id"];
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $this->drupalGet($path);
      $assert->statusCodeEquals(200);
      $assert->responseHeaderEquals('X-Drupal-Cache', 'HIT');
      $this->assertVotes($id, 0);
      $assert->buttonNotExists('Vote');
    }

    $this->drupalLogin($voter);
    $this->drupalGet("ideas/$id");
    $this->submitForm([], 'Vote');
    $this->assertVotes($id, 1);
    $this->submitForm([], 'Remove vote');
    $this->assertVotes($id, 0);
    $this->submitForm([], 'Vote');
    $assert->buttonExists('Remove vote');
    $this->drupalLogout();
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $this->assertVotes($id, 1);
      $assert->responseNotContains($voter->getAccountName());
    }

    $other = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $this->drupalLogin($other);
    $this->drupalGet("ideas/$id");
    $assert->buttonExists('Vote');
    $assert->buttonNotExists('Remove vote');
    $this->submitForm([], 'Vote');
    $this->assertVotes($id, 2);
    foreach (['done', 'declined'] as $status) {
      $storage->edit($id, $moderator, 'Search', 'Improve results', $status, TRUE);
      $this->drupalGet("ideas/$id");
      $assert->buttonNotExists('Vote');
      $assert->buttonNotExists('Remove vote');
      $this->assertVotes($id, 2);
    }
    $this->drupalLogout();
    $this->drupalGet('ideas');
    $this->assertVotes($id, 2);
    $this->drupalGet("ideas/$id");
    $this->assertVotes($id, 2);
    $voter->delete();
    $this->drupalGet("ideas/$id");
    $this->assertVotes($id, 1);
    $this->drupalGet('ideas');
    $this->assertVotes($id, 1);

    // Neither raw votes nor idea records should be exposed as API resources.
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->drupalGet(Url::fromRoute('jsonapi.resource_list'), [], ['Accept' => 'application/vnd.api+json']);
    $assert->statusCodeEquals(200);
    $assert->responseContains('user--user');
    $assert->responseNotContains('idea');
    $assert->responseNotContains('vote');
  }

  /**
   * Tests ordering, filters, and paging, including changes to the first page.
   */
  public function testBoard(): void {
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['view ideas']);
    $storage = $this->container->get(IdeaStorage::class);
    $user = $this->drupalCreateUser(['administer ideas', 'vote on ideas']);
    $uid = (int) $user->id();
    for ($i = 1; $i <= 22; $i++) {
      $storage->create($uid, "Feature $i", 'Details');
    }
    $this->drupalGet('ideas');
    $this->assertBoard(range(22, 3));
    $this->drupalGet('ideas', ['query' => ['page' => 1]]);
    $this->assertBoard([2, 1]);
    $storage->setVote(1, $user, TRUE);
    $storage->setVote(2, $user, TRUE);
    $this->drupalGet('ideas');
    $this->assertBoard([2, 1, ...range(22, 5)]);
    $this->drupalGet('ideas', ['query' => ['page' => 1]]);
    $this->assertBoard([4, 3]);
    foreach (['planned', 'done', 'declined'] as $i => $status) {
      $id = $i + 1;
      $storage->edit($id, $user, "Feature $id", 'Details', $status, TRUE);
      $this->drupalGet('ideas', ['query' => ['status' => $status]]);
      $this->assertBoard([$id]);
      $this->assertSession()->linkExists("Feature $id");
      $this->assertSession()->pageTextContains(ucfirst($status));
    }
    $this->drupalGet('ideas', ['query' => ['status' => 'open']]);
    $this->assertBoard(range(22, 4));
  }

  /**
   * Checks the exact order of ideas on the current page.
   */
  private function assertBoard(array $expected): void {
    $elements = $this->getSession()->getPage()->findAll('css', '[data-idea-votes]');
    $this->assertSame($expected, array_map(static fn($element) => (int) $element->getAttribute('data-idea-votes'), $elements));
  }

  /**
   * Tests merging, chained redirects and visibility changes with cached pages.
   */
  public function testMerge(): void {
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['view ideas']);
    $assert = $this->assertSession();
    $storage = $this->container->get(IdeaStorage::class);
    $moderator = $this->drupalCreateUser(['administer ideas']);
    $uid = (int) $moderator->id();
    $source = $storage->create($uid, 'First', 'Description');
    $target = $storage->create($uid, 'Second', 'Description');
    $final = $storage->create($uid, 'Third', 'Description');
    $both = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $first = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $storage->setVote($source, $both, TRUE);
    $storage->setVote($target, $both, TRUE);
    $storage->setVote($source, $first, TRUE);
    $this->drupalGet('ideas');
    $this->assertBoard([$source, $target, $final]);
    $this->drupalGet("ideas/$source");
    $this->assertVotes($source, 2);
    $this->drupalGet("ideas/$target");
    $this->assertVotes($target, 1);

    $this->drupalLogin($moderator);
    $this->drupalGet("ideas/$source/merge");
    $assert->optionNotExists('Merge into', (string) $source);
    $this->submitForm(['Merge into' => (string) $target], 'Merge');
    $assert->addressEquals("ideas/$target");
    $this->assertVotes($target, 2);
    $this->drupalLogout();
    $this->drupalGet('ideas');
    $this->assertBoard([$target, $final]);
    $this->drupalGet("ideas/$source");
    $assert->addressEquals("ideas/$target");
    $this->assertVotes($target, 2);

    $this->assertTrue($storage->merge($target, $final));
    $this->drupalGet("ideas/$source");
    $assert->addressEquals("ideas/$final");
    $this->assertVotes($final, 2);
    $storage->edit($final, $moderator, 'Third', 'Description', 'open', FALSE);
    foreach ([$source, $target, $final] as $id) {
      $this->drupalGet("ideas/$id");
      $assert->statusCodeEquals(404);
      $assert->responseNotContains('Third');
    }
    $this->drupalGet('ideas');
    $this->assertBoard([]);
    $storage->edit($final, $moderator, 'Third', 'Description', 'open', TRUE);
    $this->drupalGet("ideas/$source");
    $assert->addressEquals("ideas/$final");
    $this->assertVotes($final, 2);
    $this->drupalLogin($first);
    $this->drupalGet("ideas/$source");
    $this->submitForm([], 'Remove vote');
    $this->assertVotes($final, 1);
  }

  /**
   * Tests permissions, plain text, authorship, and moderator-only fields.
   */
  public function testAuthorAndModerator(): void {
    $assert = $this->assertSession();
    foreach (Role::loadMultiple() as $role) {
      $this->assertEmpty(array_intersect($role->getPermissions(), [
        'view ideas', 'create ideas', 'vote on ideas', 'administer ideas',
      ]));
    }
    $this->drupalGet('ideas');
    $assert->statusCodeEquals(403);
    $this->drupalGet('ideas/add');
    $assert->statusCodeEquals(403);

    $author = $this->drupalCreateUser(['view ideas', 'create ideas']);
    $this->drupalLogin($author);
    $this->drupalGet('ideas/add');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $this->submitForm([], 'Save');
    $assert->pageTextContains('Title field is required.');
    $assert->pageTextContains('Description field is required.');
    $this->submitForm(['Title' => '<b>Board</b>', 'Description' => '<em>Plain text</em>'], 'Save');
    $assert->addressEquals('ideas/1');
    $assert->pageTextContains('<b>Board</b>');
    $assert->pageTextContains('<em>Plain text</em>');
    $assert->pageTextContains('Open');
    $assert->buttonNotExists('Vote');
    $this->assertVotes(1, 0);
    $this->drupalGet('ideas');
    $assert->linkExists('<b>Board</b>');
    $this->clickLink('<b>Board</b>');
    $this->clickLink('Edit');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $this->submitForm(['Title' => 'Revised', 'Description' => 'New text'], 'Save');
    $assert->pageTextContains('New text');

    $this->drupalLogin($this->drupalCreateUser(['view ideas', 'create ideas']));
    $this->drupalGet('ideas/1/edit');
    $assert->statusCodeEquals(403);
    $this->drupalGet('ideas/1/merge');
    $assert->statusCodeEquals(403);

    $moderator = $this->drupalCreateUser(['administer ideas']);
    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/1/edit');
    $assert->checkboxChecked('Published');
    $this->submitForm(['Status' => 'planned'], 'Save');
    $assert->pageTextContains('Planned');
    $this->drupalLogin($author);
    $this->drupalGet('ideas/1/edit');
    $assert->statusCodeEquals(403);

    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/1/edit');
    $this->submitForm(['Status' => 'open', 'Published' => FALSE], 'Save');
    $assert->pageTextContains('Revised');
    $this->drupalGet('ideas');
    $assert->responseNotContains('Revised');
    $this->drupalLogin($author);
    foreach (['ideas', 'ideas/1', 'ideas/1/edit', 'ideas/1/merge'] as $path) {
      $this->drupalGet($path);
      $assert->responseNotContains('Revised');
      if ($path !== 'ideas') {
        $this->assertContains($this->getSession()->getStatusCode(), [403, 404]);
      }
    }
  }

  /**
   * Checks the standalone vote count in the current response.
   */
  private function assertVotes(int $id, int $count): void {
    $element = $this->assertSession()->elementExists('css', "[data-idea-votes=\"$id\"]");
    $this->assertSame((string) $count, $element->getText());
  }

}
