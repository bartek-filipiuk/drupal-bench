<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Drupal\ideas\IdeaStorage;
use Drupal\ideas\Status;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Process\Process;

/**
 * Exercises the forms and the cached board without JavaScript.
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
   * The local test server when no external base URL was supplied.
   */
  private ?Process $server = NULL;

  /**
   * Allows the project's database-only PHPUnit command to run browser tests.
   */
  protected function setupBaseUrl(): void {
    if (!getenv('SIMPLETEST_BASE_URL')) {
      $this->server = new Process([PHP_BINARY, '-S', '127.0.0.1:0', '.ht.router.php'], $this->root);
      $this->server->start();
      $this->server->waitUntil(function ($type, $output) {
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
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->server?->stop();
    parent::tearDown();
  }

  /**
   * Checks the count is exposed separately from its label.
   */
  private function assertVotes(int $id, int $count): void {
    $element = $this->assertSession()->elementExists('css', '[data-idea-votes="' . $id . '"]');
    $this->assertSame((string) $count, $element->getText());
  }

  /**
   * Tests permissions, plain text, voting, moderation and anonymous caching.
   */
  public function testIdeaLifecycle(): void {
    $assert = $this->assertSession();
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->drupalGet('jsonapi', [], ['Accept' => 'application/vnd.api+json']);
    $assert->statusCodeEquals(200);
    $assert->responseNotContains('/jsonapi/idea');
    foreach (['ideas', 'ideas/add'] as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
    }
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['view ideas']);
    $this->drupalGet('ideas/1');
    $assert->statusCodeEquals(404);
    $author = $this->drupalCreateUser(['view ideas', 'create ideas', 'vote on ideas']);
    $voter = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $moderator = $this->drupalCreateUser(['administer ideas']);

    $this->drupalLogin($author);
    $this->drupalGet('ideas/add');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $this->submitForm([], 'Save');
    $assert->pageTextContains('Title field is required');
    $assert->pageTextContains('Description field is required');
    $this->submitForm(['Title' => 'First <b>idea</b>', 'Description' => '<em>Plain</em>'], 'Save');
    $assert->addressEquals('ideas/1');
    $assert->pageTextContains('First <b>idea</b>');
    $assert->pageTextContains('<em>Plain</em>');
    $assert->pageTextContains('Open');
    $this->assertVotes(1, 0);
    $this->clickLink('Edit');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $this->submitForm(['Title' => 'Changed title', 'Description' => 'Updated description'], 'Save');
    $assert->pageTextContains('Updated description');
    $this->drupalGet('ideas/1/merge');
    $assert->statusCodeEquals(403);
    $this->drupalLogout();

    foreach (['ideas', 'ideas/1'] as $path) {
      $this->drupalGet($path);
      $this->drupalGet($path);
      $assert->responseHeaderEquals('X-Drupal-Cache', 'HIT');
      $assert->buttonNotExists('Vote');
      $this->assertVotes(1, 0);
    }
    $this->drupalLogin($voter);
    $this->drupalGet('ideas/add');
    $assert->statusCodeEquals(403);
    $this->drupalGet('ideas/1/edit');
    $assert->statusCodeEquals(403);
    $this->drupalGet('ideas/1');
    $this->submitForm([], 'Vote');
    $assert->buttonExists('Remove vote');
    $this->assertVotes(1, 1);
    $this->drupalLogout();

    foreach (['ideas', 'ideas/1'] as $path) {
      $this->drupalGet($path);
      $this->assertVotes(1, 1);
      $assert->pageTextNotContains($voter->getAccountName());
    }
    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/1/edit');
    $assert->checkboxChecked('Published');
    $this->submitForm(['Status' => 'planned'], 'Save');
    $assert->pageTextContains('Planned');

    $this->drupalLogin($author);
    $this->drupalGet('ideas/1/edit');
    $assert->statusCodeEquals(403);
    $this->drupalGet('ideas/1');
    $this->submitForm([], 'Vote');
    $this->assertVotes(1, 2);
    $this->submitForm([], 'Remove vote');
    $this->assertVotes(1, 1);

    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/1/edit');
    $this->submitForm(['Status' => 'done'], 'Save');
    $this->drupalLogin($voter);
    $this->drupalGet('ideas/1');
    $assert->buttonNotExists('Vote');
    $assert->buttonNotExists('Remove vote');
    $this->assertVotes(1, 1);
    $this->drupalLogout();
    $this->drupalGet('ideas/1');
    $this->assertVotes(1, 1);
    $voter->delete();
    $this->drupalGet('ideas/1');
    $this->assertVotes(1, 0);

    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/1/edit');
    $this->submitForm(['Published' => FALSE, 'Status' => 'open'], 'Save');
    $assert->pageTextContains('Changed title');
    $this->drupalLogout();
    foreach (['ideas', 'ideas/1', 'ideas/1/edit'] as $path) {
      $this->drupalGet($path);
      $assert->pageTextNotContains('Changed title');
      $assert->pageTextNotContains('Updated description');
    }
    $this->drupalLogin($author);
    foreach (['ideas/1', 'ideas/1/edit', 'ideas/1/merge'] as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
      $assert->pageTextNotContains('Changed title');
    }
    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/1/edit');
    $this->submitForm(['Published' => TRUE], 'Save');
    $this->drupalLogout();
    $this->drupalGet('ideas/1');
    $assert->pageTextContains('Changed title');
  }

  /**
   * Tests deterministic pagination, status filtering and publication.
   */
  public function testBoard(): void {
    $assert = $this->assertSession();
    $storage = $this->container->get(IdeaStorage::class);
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['view ideas', 'vote on ideas']);
    $user = $this->drupalCreateUser(['administer ideas', 'vote on ideas']);
    for ($i = 1; $i <= 24; $i++) {
      $storage->create($user, "Idea $i", 'Description');
    }
    $storage->setVote(1, $user, TRUE);
    $storage->setVote(2, $user, TRUE);
    $storage->edit(22, $user, 'Planned feature', 'Description', Status::Planned);
    $storage->edit(23, $user, 'Declined feature', 'Description', Status::Declined);
    $storage->edit(24, $user, 'Secret feature', 'Description', Status::Planned, FALSE);

    $this->drupalGet('ideas');
    $assert->linkByHrefExists('/ideas/1');
    $assert->pageTextNotContains('Secret feature');
    $this->assertVotes(1, 1);
    $this->assertVotes(2, 1);
    $this->assertVotes(23, 0);
    $assert->elementsCount('css', '[data-idea-votes]', 20);
    $assert->elementTextContains('css', 'tbody tr:nth-child(1)', 'Idea 2');
    $assert->elementTextContains('css', 'tbody tr:nth-child(2)', 'Idea 1');
    $assert->elementTextContains('css', 'tbody tr:nth-child(3)', 'Declined feature');
    $this->drupalGet('ideas', ['query' => ['page' => 1]]);
    $assert->elementsCount('css', '[data-idea-votes]', 3);
    $this->assertVotes(3, 0);
    foreach (['planned' => 22, 'declined' => 23] as $status => $id) {
      $this->drupalGet('ideas', ['query' => ['status' => $status]]);
      $assert->elementsCount('css', '[data-idea-votes]', 1);
      $this->assertVotes($id, 0);
      $assert->pageTextNotContains('Secret feature');
    }
    $this->drupalGet('ideas', ['query' => ['status' => 'done']]);
    $assert->elementsCount('css', '[data-idea-votes]', 0);
    $this->drupalGet('ideas', ['query' => ['status' => 'open']]);
    $assert->elementsCount('css', '[data-idea-votes]', 20);
    $this->drupalGet('ideas/1');
    $assert->buttonNotExists('Vote');
    $assert->buttonNotExists('Remove vote');
  }

  /**
   * Tests overlapping votes and cached redirects through a second merge.
   */
  public function testMerge(): void {
    $assert = $this->assertSession();
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['view ideas']);
    $moderator = $this->drupalCreateUser(['administer ideas']);
    $first = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $second = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $storage = $this->container->get(IdeaStorage::class);
    foreach (['Original', 'Intermediate', 'Final idea'] as $title) {
      $storage->create($first, $title, 'Description');
    }
    $storage->setVote(1, $first, TRUE);
    $storage->setVote(1, $second, TRUE);
    $storage->setVote(2, $second, TRUE);
    $storage->setVote(3, $first, TRUE);
    $this->drupalGet('ideas');
    $this->assertVotes(1, 2);
    $this->drupalGet('ideas/1');
    $this->drupalGet('ideas/2');
    $this->assertVotes(2, 1);
    foreach ([1 => 2, 2 => 3] as $source => $target) {
      $this->drupalLogin($moderator);
      $this->drupalGet("ideas/$source/merge");
      $assert->optionNotExists('Merge into', (string) $source);
      $this->submitForm(['Merge into' => $target], 'Merge');
      $assert->addressEquals("ideas/$target");
      $this->assertVotes($target, 2);
      $this->drupalGet("ideas/$source/edit");
      $assert->statusCodeEquals(403);
      $this->drupalGet("ideas/$source/merge");
      $assert->statusCodeEquals(403);
      $this->drupalLogout();
      $this->drupalGet('ideas/1');
      $assert->addressEquals("ideas/$target");
      $this->assertVotes($target, 2);
      $this->drupalGet('ideas');
      $assert->linkNotExists('Original');
      $this->assertVotes($target, 2);
    }
    $assert->linkNotExists('Intermediate');
    $this->drupalLogin($second);
    $this->drupalGet('ideas/3');
    $this->submitForm([], 'Remove vote');
    $this->assertVotes(3, 1);
    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/3/edit');
    $this->submitForm(['Published' => FALSE], 'Save');
    $this->drupalLogout();
    $this->drupalGet('ideas/1');
    $assert->statusCodeEquals(403);
    $assert->pageTextNotContains('Final idea');
  }

}
