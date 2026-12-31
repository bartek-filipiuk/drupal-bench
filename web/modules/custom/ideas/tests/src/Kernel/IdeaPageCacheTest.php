<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Drupal\ideas\IdeaInterface;
use Drupal\Tests\Traits\Core\Cache\PageCachePolicyTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that anonymous visitors get cached pages that are never outdated.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaPageCacheTest extends IdeasKernelTestBase implements ServiceModifierInterface {

  use PageCachePolicyTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['page_cache', 'dynamic_page_cache'];

  /**
   * Tests the page cache with everything that changes the pages.
   */
  public function testPageCache(): void {
    $idea = $this->createIdea('Idea');
    $other = $this->createIdea('Other');
    $path = '/ideas/' . $idea->id();
    $this->assertCachedVotes(0, $idea);

    $this->vote($idea, $this->author, $this->member);
    $this->assertCachedVotes(2, $idea);
    $this->votes()->remove((int) $idea->id(), (int) $this->author->id());
    $this->assertCachedVotes(1, $idea);
    $this->member->delete();
    $this->assertCachedVotes(0, $idea);

    $this->reload($idea)->setUnpublished()->save();
    $this->visitAs(NULL, $path, 403);
    $this->visitAs(NULL, '/ideas');
    $this->assertSame(['Other'], $this->getBoardTitles());
    $this->reload($idea)->setPublished()->save();
    $this->assertCachedVotes(0, $idea);

    $this->vote($idea, $this->author);
    $this->assertCachedVotes(0, $other);
    $this->merge($idea, $other);
    $this->assertCachedVotes(1, $other);
    foreach (['MISS', 'HIT'] as $cache) {
      $this->visitAs(NULL, $path, 301);
      $this->assertSame($cache, $this->getSession()->getResponseHeader('X-Drupal-Cache'));
      $this->assertStringEndsWith('/ideas/' . $other->id(), $this->getSession()->getResponseHeader('Location'));
    }

    // The cached redirect ends when the other idea is hidden.
    $this->reload($other)->setUnpublished()->save();
    $this->visitAs(NULL, $path, 403);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->getSession()->getDriver()->getClient()->followRedirects(FALSE);
  }

  /**
   * {@inheritdoc}
   */
  protected function resetStaticCaches(): void {
    parent::resetStaticCaches();
    // The page cache remembers the cache ID of the first request.
    $page_cache = $this->container->get('http_middleware.page_cache');
    (new \ReflectionProperty($page_cache, 'cid'))->setValue($page_cache, NULL);
  }

  /**
   * Asserts a number on the board and on the page, the second time cached.
   */
  protected function assertCachedVotes(int $expected, IdeaInterface $idea): void {
    foreach (['/ideas', '/ideas/' . $idea->id()] as $path) {
      foreach (['MISS', 'HIT'] as $cache) {
        $this->visitAs(NULL, $path);
        $this->assertSame($cache, $this->getSession()->getResponseHeader('X-Drupal-Cache'));
        $this->assertVotesShown($expected, $idea);
      }
    }
  }

}
