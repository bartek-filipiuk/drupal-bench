<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Drupal\ideas\IdeaMerger;
use Drupal\page_cache\StackMiddleware\PageCache;
use Drupal\Tests\Traits\Core\Cache\PageCachePolicyTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that anonymous visitors get cached, but never outdated pages.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaPageCacheTest extends IdeasKernelTestBase implements ServiceModifierInterface {

  use PageCachePolicyTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['page_cache'];

  /**
   * {@inheritdoc}
   */
  protected function resetRequestState(): void {
    parent::resetRequestState();
    // The page cache remembers the address of the first request.
    $page_cache = $this->container->get('http_middleware.page_cache');
    (new \ReflectionProperty(PageCache::class, 'cid'))->setValue($page_cache, NULL);
  }

  /**
   * Tests the page cache.
   */
  public function testPageCache(): void {
    $idea = $this->createIdea('Idea');
    $other = $this->createIdea('Other');

    $this->assertCached('/ideas');
    $this->assertCached('/ideas/1');
    $this->assertCached('/ideas/2');

    $this->votes()->add($idea, $this->member);
    $this->assertCached('/ideas');
    $this->assertVotesShown($idea, 1);
    $this->assertCached('/ideas/1');
    $this->assertVotesShown($idea, 1);
    // A vote does not empty the cache of the other ideas.
    $this->drupalGet('/ideas/2');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');

    $this->votes()->remove($idea, $this->member);
    $this->drupalGet('/ideas/1');
    $this->assertVotesShown($idea, 0);

    $this->votes()->add($idea, $this->member);
    $this->assertCached('/ideas/1');
    $this->member->delete();
    $this->drupalGet('/ideas/1');
    $this->assertVotesShown($idea, 0);

    // Hiding and publishing.
    $this->assertStatus(200, '/ideas/2');
    $this->reload($other)->setUnpublished()->save();
    $this->assertCached('/ideas/2', 404);
    $this->assertNotContains('Other', $this->getBoard());
    $this->reload($other)->setPublished()->save();
    $this->assertCached('/ideas/2');
    $this->assertContains('Other', $this->getBoard());

    // Merging, and hiding the target of the redirect.
    $this->container->get(IdeaMerger::class)->merge($this->reload($idea), $this->reload($other));
    $this->drupalGet('/ideas/1');
    $this->assertOnIdea($other);
    $this->assertNotContains('Idea', $this->getBoard());
    $this->reload($other)->setUnpublished()->save();
    $this->assertCached('/ideas/1', 404);
  }

  /**
   * Asserts that the page is rebuilt once and then comes from the cache.
   */
  protected function assertCached(string $path, int $status = 200): void {
    foreach (['MISS', 'HIT'] as $expected) {
      $this->assertStatus($status, $path);
      $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', $expected);
    }
  }

}
