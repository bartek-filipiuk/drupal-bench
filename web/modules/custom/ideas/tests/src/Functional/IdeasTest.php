<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Drupal\ideas\Entity\Idea;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\system\Functional\Cache\AssertPageCacheContextsAndTagsTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Process\Process;

/**
 * Exercises the board through HTML forms with both Drupal page caches enabled.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
final class IdeasTest extends BrowserTestBase {

  use AssertPageCacheContextsAndTagsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ideas', 'jsonapi', 'page_cache', 'dynamic_page_cache'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Optional local HTTP server for runs with only SIMPLETEST_DB configured.
   */
  private ?Process $server = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setupBaseUrl(): void {
    if (!getenv('SIMPLETEST_BASE_URL')) {
      $socket = stream_socket_server('tcp://127.0.0.1:0');
      $address = stream_socket_get_name($socket, FALSE);
      fclose($socket);
      $this->server = new Process([PHP_BINARY, '-S', $address, '.ht.router.php'], $this->root);
      $this->server->start();
      putenv("SIMPLETEST_BASE_URL=http://$address");
    }
    parent::setupBaseUrl();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->enablePageCaching();
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
  }

  /**
   * Checks creation, ownership, moderation, plain text, and private titles.
   */
  public function testModeration(): void {
    $assert = $this->assertSession();
    foreach (['ideas', 'ideas/add'] as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
    }
    $author = $this->drupalCreateUser(['view ideas', 'create ideas']);
    $this->drupalLogin($author);
    $this->drupalGet('ideas/add');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $this->submitForm([], 'Save');
    $assert->pageTextContains('Title field is required');
    $assert->pageTextContains('Description field is required');
    $this->submitForm(['Title' => 'A <b>title</b>', 'Description' => '<em>plain</em>'], 'Save');
    $assert->addressEquals('ideas/1');
    $assert->pageTextContains('A <b>title</b>');
    $assert->pageTextContains('<em>plain</em>');
    $assert->pageTextContains('Open');
    $assert->buttonNotExists('Vote');
    $this->drupalGet('ideas/1/edit');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $this->submitForm(['Title' => 'Confidential title', 'Description' => 'New text'], 'Save');
    $assert->pageTextContains('New text');
    $this->drupalGet('ideas/1/merge');
    $assert->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['view ideas', 'create ideas']));
    $this->drupalGet('ideas/1/edit');
    $assert->statusCodeEquals(403);
    $this->drupalLogout();
    $this->allowVisitors();
    foreach (['ideas', 'ideas/1'] as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(200);
      $assert->pageTextContains('Confidential title');
    }

    $moderator = $this->drupalCreateUser(['administer ideas']);
    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/1/edit');
    $this->submitForm(['Published' => FALSE], 'Save');
    $assert->pageTextContains('Confidential title');
    $this->drupalLogout();
    foreach (['ideas', 'ideas/1', 'ideas/1/edit', 'ideas/1/merge'] as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals($path === 'ideas' ? 200 : 403);
      $assert->responseNotContains('Confidential title');
    }
    $this->drupalLogin($author);
    foreach (['ideas/1', 'ideas/1/edit'] as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
      $assert->responseNotContains('Confidential title');
    }
    $this->drupalGet('jsonapi');
    $assert->responseNotContains('idea--idea');
    $this->drupalGet('jsonapi/idea/idea');
    $assert->statusCodeEquals(404);
    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/1/edit');
    $this->submitForm(['Published' => TRUE, 'Status' => 'planned'], 'Save');
    $this->drupalLogin($author);
    $this->drupalGet('ideas/1');
    $assert->pageTextContains('Planned');
    $this->drupalGet('ideas/1/edit');
    $assert->statusCodeEquals(403);
  }

  /**
   * Grants anonymous read access explicitly.
   */
  private function allowVisitors(): void {
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('view ideas')->save();
  }

  /**
   * Checks the public totals, private buttons, cached pages, and vote closure.
   */
  public function testVoting(): void {
    $assert = $this->assertSession();
    $this->allowVisitors();
    $this->createIdea('More themes');
    $this->createIdea('Newer idea', 'planned');
    $this->assertPublicCounts(0);
    $this->assertPublicCounts(0, TRUE);
    $assert->buttonNotExists('Vote');

    $voter = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $this->drupalLogin($voter);
    $this->drupalGet('ideas/1');
    $this->submitForm([], 'Vote');
    $this->assertCountOnPage(1, 1);
    $assert->buttonExists('Remove vote');
    $this->drupalGet('ideas');
    $assert->elementTextEquals('css', 'tbody tr:first-child a', 'More themes');
    $this->drupalGet('ideas/2');
    $this->submitForm([], 'Vote');
    $this->assertCountOnPage(2, 1);
    $this->submitForm([], 'Remove vote');
    $this->assertCountOnPage(2, 0);
    $this->drupalLogout();
    $this->assertPublicCounts(1);
    $assert->responseNotContains($voter->getAccountName());

    $second = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $this->drupalLogin($second);
    $this->drupalGet('ideas/1');
    $assert->buttonNotExists('Remove vote');
    $this->submitForm([], 'Vote');
    $this->assertCountOnPage(1, 2);
    $this->drupalLogout();
    $this->assertPublicCounts(2);
    $voter->delete();
    $this->assertPublicCounts(1);

    $this->drupalLogin($this->drupalCreateUser(['administer ideas', 'vote on ideas']));
    foreach (['done', 'declined'] as $status) {
      $this->drupalGet('ideas/1/edit');
      $this->submitForm(['Status' => $status], 'Save');
      $assert->buttonNotExists('Vote');
      $assert->buttonNotExists('Remove vote');
      $this->assertCountOnPage(1, 1);
    }
    $this->drupalLogin($second);
    $this->drupalGet('ideas/1');
    $assert->buttonNotExists('Remove vote');
    $this->assertCountOnPage(1, 1);
  }

  /**
   * Checks filtering and deterministic ordering across page boundaries.
   */
  public function testPaging(): void {
    $this->allowVisitors();
    $assert = $this->assertSession();
    $this->createIdea('Oldest', 'done');
    for ($i = 1; $i <= 21; $i++) {
      $this->createIdea("Item $i", 'planned');
    }
    $this->createIdea('Hidden', 'planned', FALSE);
    $this->drupalGet('ideas');
    $assert->elementsCount('css', '[data-idea-votes]', 20);
    $assert->elementTextEquals('css', 'tbody tr:first-child a', 'Item 21');
    $assert->elementTextEquals('css', 'tbody tr:last-child a', 'Item 2');
    $assert->linkNotExists('Hidden');
    $this->drupalGet('ideas', ['query' => ['page' => 1]]);
    $assert->elementsCount('css', '[data-idea-votes]', 2);
    $assert->linkExists('Oldest');
    $this->drupalGet('ideas', ['query' => ['status' => 'planned', 'page' => 1]]);
    $assert->elementsCount('css', '[data-idea-votes]', 1);
    $assert->linkExists('Item 1');
    $assert->linkNotExists('Oldest');
    $this->drupalGet('ideas', ['query' => ['status' => 'done']]);
    $assert->elementsCount('css', '[data-idea-votes]', 1);
    $assert->linkExists('Oldest');
  }

  /**
   * Checks union of votes, redirects, repeat merges, and hidden destinations.
   */
  public function testMerge(): void {
    $this->allowVisitors();
    $assert = $this->assertSession();
    $this->createIdea('Original');
    $this->createIdea('Duplicate');
    $this->createIdea('Final destination');
    $voter = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $this->drupalLogin($voter);
    $this->drupalGet('ideas/2');
    $this->submitForm([], 'Vote');
    $moderator = $this->drupalCreateUser(['administer ideas', 'vote on ideas']);
    $this->drupalLogin($moderator);
    foreach ([1, 2] as $id) {
      $this->drupalGet("ideas/$id");
      $this->submitForm([], 'Vote');
    }
    $this->drupalLogout();
    $this->assertPublicCounts(1);
    $this->drupalGet('ideas/2');
    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/2/merge');
    $assert->optionNotExists('Merge into', '2');
    $this->submitForm(['Merge into' => '1'], 'Merge');
    $assert->addressEquals('ideas/1');
    $this->assertCountOnPage(1, 2);
    $this->drupalGet('ideas/2/merge');
    $assert->statusCodeEquals(403);
    $this->drupalGet('ideas/2/edit');
    $assert->statusCodeEquals(403);
    $this->drupalLogout();
    $this->drupalGet('ideas/2');
    $assert->addressEquals('ideas/1');
    $this->assertPublicCounts(2);
    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/1/merge');
    $assert->optionNotExists('Merge into', '2');
    $this->submitForm(['Merge into' => '3'], 'Merge');
    $this->assertCountOnPage(3, 2);
    $this->drupalLogout();
    $this->drupalGet('ideas');
    $assert->linkNotExists('Duplicate');
    $assert->linkNotExists('Original');
    $this->assertCountOnPage(3, 2);
    $this->drupalGet('ideas/2');
    $assert->addressEquals('ideas/3');
    $this->drupalLogin($voter);
    $this->drupalGet('ideas/2');
    $this->submitForm([], 'Remove vote');
    $this->assertCountOnPage(3, 1);

    $this->drupalLogin($moderator);
    $this->drupalGet('ideas/3/edit');
    $this->submitForm(['Published' => FALSE], 'Save');
    $this->drupalLogout();
    $this->drupalGet('ideas/2');
    $assert->statusCodeEquals(403);
    $assert->responseNotContains('Final destination');
  }

  /**
   * Creates ideas with identical timestamps for deterministic tie tests.
   */
  private function createIdea(string $title, string $status = 'open', bool $published = TRUE): void {
    Idea::create([
      'title' => $title,
      'description' => 'Test description',
      'created' => 1700000000,
      'status' => $status,
      'published' => $published,
    ])->save();
  }

  /**
   * Checks the number as seen by anonymous visitors across cached routes.
   */
  private function assertPublicCounts(int $expected, bool $hit = FALSE): void {
    foreach ([['ideas', []], ['ideas', ['status' => 'open']], ['ideas/1', []]] as [$path, $query]) {
      $this->drupalGet($path, ['query' => $query]);
      if ($hit) {
        $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
      }
      $this->assertCountOnPage(1, $expected);
    }
  }

  /**
   * Asserts the vote element contains only the expected number.
   */
  private function assertCountOnPage(int $id, int $expected): void {
    $this->assertSession()->elementTextEquals('css', "[data-idea-votes=\"$id\"]", (string) $expected);
  }

}
