<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Behat\Mink\Driver\BrowserKitDriver;
use Behat\Mink\Driver\DriverInterface;
use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Menu\LocalTaskManager;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\SessionConfigurationInterface;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\page_cache\StackMiddleware\PageCache;
use Drupal\Tests\block\Traits\BlockCreationTrait;
use Drupal\Tests\Traits\Core\Cache\PageCachePolicyTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelBrowser;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests PageCache, DynamicPageCache, BigPipe opt-out, and voter privacy.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
final class IdeaPageCacheAndPrivacyTest extends KernelTestBase implements ServiceModifierInterface {

  use BlockCreationTrait;
  use PageCachePolicyTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'block',
    'ideas',
    'page_cache',
    'dynamic_page_cache',
    'big_pipe',
  ];

  /**
   * Active account for HTTP requests dispatched via the test kernel wrapper.
   */
  private ?AccountInterface $activeAccount = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('idea');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('ideas', ['ideas_vote']);
    $this->installConfig(['system', 'user']);

    $this->config('system.site')->set('name', 'Ideas Bench')->save();
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $this->placeBlock('page_title_block');
    $this->placeBlock('system_breadcrumb_block');
    $this->placeBlock('local_tasks_block');

    // Create uid 1 first so test accounts do not inherit superuser bypasses.
    $root = User::create(['name' => 'root_cache_user', 'status' => 1]);
    $root->save();

    $anon_role = Role::load(RoleInterface::ANONYMOUS_ID);
    $anon_role->grantPermission('view ideas');
    $anon_role->save();

    $this->activeAccount = new AnonymousUserSession();
  }

  /**
   * {@inheritdoc}
   *
   * Mirrors production session semantics across PageCache, DynamicPageCache,
   * Cookie authentication, and BigPipe:
   * - Anonymous requests carry no session cookie so PageCache serves HITs.
   * - Authenticated requests carry a real session cookie (no big_pipe_nojs)
   *   and an ephemeral session holding uid so PageCache bypasses, Cookie auth
   *   loads the UserSession, DynamicPageCache caches, and BigPipeStrategy runs.
   */
  protected function getDefaultDriverInstance(): DriverInterface {
    $inner_kernel = $this->container->get('http_kernel');
    $request_stack = $this->container->get('request_stack');
    $entity_type_manager = $this->container->get('entity_type.manager');
    $session_configuration = $this->container->get('session_configuration');
    $page_cache = $this->container->get('http_middleware.page_cache');
    $local_task_manager = $this->container->get('plugin.manager.menu.local_task');
    $get_account = fn (): ?AccountInterface => $this->activeAccount;

    $kernel = new class(
      $inner_kernel,
      $request_stack,
      $entity_type_manager,
      $session_configuration,
      $page_cache,
      $local_task_manager,
      $get_account,
    ) implements HttpKernelInterface {

      public function __construct(
        private readonly HttpKernelInterface $inner,
        private readonly RequestStack $requestStack,
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly SessionConfigurationInterface $sessionConfiguration,
        private readonly PageCache $pageCache,
        private readonly LocalTaskManager $localTaskManager,
        private readonly \Closure $getAccount,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        if ($type === self::MAIN_REQUEST) {
          while ($this->requestStack->getCurrentRequest() !== NULL) {
            $this->requestStack->pop();
          }
          // PageCache::$cid and LocalTaskManager::$taskData are per-process
          // static caches; reset them per request to mirror PHP-FPM scope.
          (new \ReflectionProperty(PageCache::class, 'cid'))->setValue($this->pageCache, NULL);
          (new \ReflectionProperty(LocalTaskManager::class, 'taskData'))->setValue($this->localTaskManager, []);
          $this->entityTypeManager->getAccessControlHandler('idea')->resetCache();

          $account = ($this->getAccount)();
          $session_options = $this->sessionConfiguration->getOptions($request);
          $cookie_name = (string) ($session_options['name'] ?? '');

          if ($account instanceof AccountInterface && $account->isAuthenticated()) {
            $session = new Session(new MockArraySessionStorage());
            $session->set('uid', (int) $account->id());
            $request->setSession($session);
            if ($cookie_name !== '') {
              $request->cookies->set($cookie_name, 'kernel_test_sid_' . $account->id());
            }
            // Ensure no big_pipe_nojs cookie is ever sent during tests.
            $request->cookies->remove('big_pipe_nojs');
          }
          elseif ($cookie_name !== '') {
            $request->cookies->remove($cookie_name);
          }
        }
        return $this->inner->handle($request, $type, $catch);
      }

    };

    return new BrowserKitDriver(new HttpKernelBrowser($kernel));
  }

  /**
   * Tests anonymous PageCache HITs and instant invalidation on every mutation.
   */
  public function testAnonymousPageCacheHitsAndImmediateInvalidations(): void {
    $voter1 = $this->createUserWithRole('cache_voter_1', 'cache_voter_role', ['view ideas', 'vote on ideas']);
    $voter2 = $this->createUserWithRole('cache_voter_2', 'cache_voter_role', ['view ideas', 'vote on ideas']);

    $idea_a = Idea::create([
      'title' => 'Cache Idea Alpha',
      'description' => 'Alpha body',
      'uid' => 0,
    ]);
    $idea_a->save();
    $id_a = (int) $idea_a->id();

    $idea_b = Idea::create([
      'title' => 'Cache Idea Beta',
      'description' => 'Beta body',
      'uid' => 0,
    ]);
    $idea_b->save();
    $id_b = (int) $idea_b->id();

    $idea_c = Idea::create([
      'title' => 'Cache Idea Gamma',
      'description' => 'Gamma body',
      'uid' => 0,
    ]);
    $idea_c->save();
    $id_c = (int) $idea_c->id();

    $vote_manager = $this->container->get('ideas.vote_manager');
    $merge_manager = $this->container->get('ideas.merge_manager');
    $storage = $this->container->get('entity_type.manager')->getStorage('idea');

    $this->switchUser(new AnonymousUserSession());

    // Initial MISS -> HIT on /ideas, /ideas?status=open, and /ideas/{A}.
    foreach (['/ideas', '/ideas?status=open', '/ideas/' . $id_a] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertPageCacheHeader('MISS', $path);
      $this->assertStandaloneVoteCount($id_a, 0);

      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertPageCacheHeader('HIT', $path);
      $this->assertStandaloneVoteCount($id_a, 0);
    }

    // 1. vote(): immediate MISS with count 1 -> HIT.
    $this->assertTrue($vote_manager->vote($storage->loadUnchanged($id_a), $voter1));
    foreach (['/ideas', '/ideas?status=open', '/ideas/' . $id_a] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertPageCacheHeader('MISS', $path . ' after vote');
      $this->assertStandaloneVoteCount($id_a, 1);

      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertPageCacheHeader('HIT', $path . ' after vote');
    }

    // 2. unvote(): immediate MISS with count 0 -> HIT.
    $this->assertTrue($vote_manager->unvote($storage->loadUnchanged($id_a), $voter1));
    foreach (['/ideas', '/ideas?status=open', '/ideas/' . $id_a] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertPageCacheHeader('MISS', $path . ' after unvote');
      $this->assertStandaloneVoteCount($id_a, 0);

      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertPageCacheHeader('HIT', $path . ' after unvote');
    }

    // 3. Edit title/status and create a new idea: immediate MISS -> HIT.
    $edited_a = $storage->loadUnchanged($id_a);
    $edited_a->setTitle('Cache Idea Alpha Updated')
      ->setStatus(IdeaInterface::STATUS_PLANNED)
      ->save();

    $idea_d = Idea::create([
      'title' => 'Cache Idea Delta',
      'description' => 'Delta body',
      'uid' => 0,
    ]);
    $idea_d->save();
    $id_d = (int) $idea_d->id();

    $this->drupalGet('/ideas');
    $this->assertPageCacheHeader('MISS', '/ideas after edit + create');
    $this->assertSession()->pageTextContains('Cache Idea Alpha Updated');
    $this->assertSession()->pageTextContains('Cache Idea Delta');
    $this->drupalGet('/ideas');
    $this->assertPageCacheHeader('HIT', '/ideas after edit + create');

    $this->drupalGet('/ideas?status=open');
    $this->assertPageCacheHeader('MISS', '/ideas?status=open after status change');
    $this->assertSession()->pageTextNotContains('Cache Idea Alpha Updated');
    $this->assertSession()->pageTextContains('Cache Idea Delta');
    $this->drupalGet('/ideas?status=open');
    $this->assertPageCacheHeader('HIT', '/ideas?status=open after status change');

    $this->drupalGet('/ideas/' . $id_a);
    $this->assertPageCacheHeader('MISS', '/ideas/{A} after edit');
    $this->assertSession()->pageTextContains('Cache Idea Alpha Updated');
    $this->assertSession()->pageTextContains('Planned');
    $this->drupalGet('/ideas/' . $id_a);
    $this->assertPageCacheHeader('HIT', '/ideas/{A} after edit');

    // Prime /ideas/{B} and /ideas/{C} in PageCache before merging.
    foreach ([$id_b, $id_c] as $id) {
      $this->drupalGet('/ideas/' . $id);
      $this->assertPageCacheHeader('MISS', '/ideas/' . $id . ' prime');
      $this->drupalGet('/ideas/' . $id);
      $this->assertPageCacheHeader('HIT', '/ideas/' . $id . ' prime');
    }

    // 4. Cast votes on A & B, then merge(A, B): verify cached 302 MISS -> HIT.
    $this->assertTrue($vote_manager->vote($storage->loadUnchanged($id_a), $voter1));
    $this->assertTrue($vote_manager->vote($storage->loadUnchanged($id_b), $voter2));
    $merge_manager->merge($storage->loadUnchanged($id_a), $storage->loadUnchanged($id_b));

    $this->drupalGet('/ideas');
    $this->assertPageCacheHeader('MISS', '/ideas after merge A->B');
    $this->assertSession()->pageTextNotContains('Cache Idea Alpha Updated');
    $this->assertStandaloneVoteCount($id_b, 2);
    $this->drupalGet('/ideas');
    $this->assertPageCacheHeader('HIT', '/ideas after merge A->B');

    $this->drupalGet('/ideas/' . $id_b);
    $this->assertPageCacheHeader('MISS', '/ideas/{B} after merge A->B');
    $this->assertStandaloneVoteCount($id_b, 2);
    $this->drupalGet('/ideas/' . $id_b);
    $this->assertPageCacheHeader('HIT', '/ideas/{B} after merge A->B');

    $this->assertCachedRedirect('/ideas/' . $id_a, '/ideas/' . $id_b, 'MISS');
    $this->assertCachedRedirect('/ideas/' . $id_a, '/ideas/' . $id_b, 'HIT');

    // 5. Chained merge(B, C): /ideas/{A} 302 HIT must immediately invalidate to
    // 302 -> /ideas/{C}, and /ideas/{C} immediately reflects 2 votes.
    $merge_manager->merge($storage->loadUnchanged($id_b), $storage->loadUnchanged($id_c));

    $this->assertCachedRedirect('/ideas/' . $id_a, '/ideas/' . $id_c, 'MISS');
    $this->assertCachedRedirect('/ideas/' . $id_a, '/ideas/' . $id_c, 'HIT');

    $this->assertCachedRedirect('/ideas/' . $id_b, '/ideas/' . $id_c, 'MISS');
    $this->assertCachedRedirect('/ideas/' . $id_b, '/ideas/' . $id_c, 'HIT');

    $this->drupalGet('/ideas/' . $id_c);
    $this->assertPageCacheHeader('MISS', '/ideas/{C} after merge B->C');
    $this->assertStandaloneVoteCount($id_c, 2);
    $this->drupalGet('/ideas/' . $id_c);
    $this->assertPageCacheHeader('HIT', '/ideas/{C} after merge B->C');

    // Prime /ideas before unpublish.
    $this->drupalGet('/ideas');
    $this->assertPageCacheHeader('MISS', '/ideas after merge B->C');
    $this->assertStandaloneVoteCount($id_c, 2);
    $this->drupalGet('/ideas');
    $this->assertPageCacheHeader('HIT', '/ideas after merge B->C');

    // 6. Unpublish C: /ideas/{C} (200 HIT) and /ideas/{A} (302 HIT) immediately
    // switch to MISS 404 -> HIT 404 with zero title leaks.
    $storage->loadUnchanged($id_c)->setUnpublished()->save();

    $this->drupalGet('/ideas/' . $id_c);
    $this->assertSession()->statusCodeEquals(404);
    $this->assertPageCacheHeader('MISS', '/ideas/{C} after unpublish');
    $this->assertSession()->responseNotContains('Cache Idea Gamma');

    $this->drupalGet('/ideas/' . $id_c);
    $this->assertSession()->statusCodeEquals(404);
    $this->assertPageCacheHeader('HIT', '/ideas/{C} 404 cached');
    $this->assertSession()->responseNotContains('Cache Idea Gamma');

    $this->drupalGet('/ideas/' . $id_a);
    $this->assertSession()->statusCodeEquals(404);
    $this->assertPageCacheHeader('MISS', '/ideas/{A} after target C unpublish');
    $this->assertSession()->responseNotContains('Cache Idea Alpha Updated');
    $this->assertSession()->responseNotContains('Cache Idea Gamma');

    $this->drupalGet('/ideas/' . $id_a);
    $this->assertSession()->statusCodeEquals(404);
    $this->assertPageCacheHeader('HIT', '/ideas/{A} 404 cached');
    $this->assertSession()->responseNotContains('Cache Idea Alpha Updated');
    $this->assertSession()->responseNotContains('Cache Idea Gamma');

    $this->drupalGet('/ideas');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('MISS', '/ideas after C unpublish');
    $this->assertSession()->pageTextNotContains('Cache Idea Gamma');
    $this->assertSession()->pageTextContains('Cache Idea Delta');

    // 7. Republish C: 404 HITs immediately invalidate back to 200 / 302 HITs.
    $storage->loadUnchanged($id_c)->setPublished()->save();

    $this->drupalGet('/ideas/' . $id_c);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('MISS', '/ideas/{C} after republish');
    $this->assertStandaloneVoteCount($id_c, 2);

    $this->drupalGet('/ideas/' . $id_c);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('HIT', '/ideas/{C} after republish');

    $this->assertCachedRedirect('/ideas/' . $id_a, '/ideas/' . $id_c, 'MISS');
    $this->assertCachedRedirect('/ideas/' . $id_a, '/ideas/' . $id_c, 'HIT');

    // Prime /ideas before voter account deletion.
    $this->drupalGet('/ideas');
    $this->assertPageCacheHeader('MISS', '/ideas after republish');
    $this->assertStandaloneVoteCount($id_c, 2);
    $this->drupalGet('/ideas');
    $this->assertPageCacheHeader('HIT', '/ideas before user delete');

    // 8. Delete voter1 account (AC8): anonymous cached /ideas and /ideas/{C}
    // immediately invalidate and show count dropped from 2 to 1.
    $voter1->delete();

    $this->drupalGet('/ideas');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('MISS', '/ideas after voter delete');
    $this->assertStandaloneVoteCount($id_c, 1);
    $this->drupalGet('/ideas');
    $this->assertPageCacheHeader('HIT', '/ideas after voter delete');

    $this->drupalGet('/ideas/' . $id_c);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('MISS', '/ideas/{C} after voter delete');
    $this->assertStandaloneVoteCount($id_c, 1);
    $this->drupalGet('/ideas/' . $id_c);
    $this->assertPageCacheHeader('HIT', '/ideas/{C} after voter delete');

    // Confirm remaining unmerged idea D still intact.
    $this->drupalGet('/ideas/' . $id_d);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('MISS', '/ideas/{D}');
  }

  /**
   * Tests DynamicPageCache HITs and synchronous no-JS rendering under BigPipe.
   */
  public function testAuthenticatedDynamicPageCacheAndNoBigPipeSynchronousRendering(): void {
    // Give both accounts the exact same role so DynamicPageCache shares the
    // outer cache entry while lazy builders still personalize per user.
    $author_voter = $this->createUserWithRole('dpc_author_voter', 'dpc_contributor', [
      'view ideas',
      'create ideas',
      'vote on ideas',
    ]);
    $other_voter = $this->createUserWithRole('dpc_other_voter', 'dpc_contributor', [
      'view ideas',
      'create ideas',
      'vote on ideas',
    ]);

    $idea = Idea::create([
      'title' => 'Dynamic Cache Idea',
      'description' => 'Rendered synchronously with big_pipe enabled',
      'uid' => $author_voter->id(),
    ]);
    $idea->save();
    $idea_id = (int) $idea->id();

    $this->switchUser($author_voter);

    // First authenticated request: bypasses PageCache, DynamicPageCache MISS.
    $this->drupalGet('/ideas/' . $idea_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('UNCACHEABLE (request policy)', 'author first GET');
    $this->assertDynamicPageCacheHeader('MISS', 'author first GET');
    $this->assertSession()->responseNotContains('data-big-pipe-placeholder-id');
    $this->assertSession()->responseNotContains('data-big-pipe-nojs-placeholder-id');
    $this->assertSession()->buttonExists('Vote');
    $this->assertSession()->buttonNotExists('Remove vote');
    $this->assertDetailActionsEditLink($idea_id, TRUE);
    $this->assertStandaloneVoteCount($idea_id, 0);

    // Second authenticated request: DynamicPageCache HIT, still synchronous.
    $this->drupalGet('/ideas/' . $idea_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('UNCACHEABLE (request policy)', 'author second GET');
    $this->assertDynamicPageCacheHeader('HIT', 'author second GET');
    $this->assertSession()->responseNotContains('data-big-pipe-placeholder-id');
    $this->assertSession()->responseNotContains('data-big-pipe-nojs-placeholder-id');
    $this->assertSession()->buttonExists('Vote');
    $this->assertDetailActionsEditLink($idea_id, TRUE);

    // Cast vote: cache tag invalidates outer response (MISS -> HIT), and
    // synchronous Remove vote button + Edit link render with updated count.
    $vote_manager = $this->container->get('ideas.vote_manager');
    $storage = $this->container->get('entity_type.manager')->getStorage('idea');
    $this->assertTrue($vote_manager->vote($storage->loadUnchanged($idea_id), $author_voter));

    $this->drupalGet('/ideas/' . $idea_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertDynamicPageCacheHeader('MISS', 'author after vote');
    $this->assertSession()->responseNotContains('data-big-pipe-placeholder-id');
    $this->assertSession()->buttonExists('Remove vote');
    $this->assertSession()->buttonNotExists('Vote');
    $this->assertDetailActionsEditLink($idea_id, TRUE);
    $this->assertStandaloneVoteCount($idea_id, 1);

    $this->drupalGet('/ideas/' . $idea_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertDynamicPageCacheHeader('HIT', 'author after vote cached');
    $this->assertSession()->responseNotContains('data-big-pipe-placeholder-id');
    $this->assertSession()->buttonExists('Remove vote');
    $this->assertDetailActionsEditLink($idea_id, TRUE);

    // Switch to another user with identical permissions: shares the outer
    // DynamicPageCache HIT while lazy builders render their own Vote button
    // and withhold the author-only Edit link!
    $this->switchUser($other_voter);
    $this->drupalGet('/ideas/' . $idea_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('UNCACHEABLE (request policy)', 'other voter shared DPC HIT');
    $this->assertDynamicPageCacheHeader('HIT', 'other voter shared DPC HIT');
    $this->assertSession()->responseNotContains('data-big-pipe-placeholder-id');
    $this->assertSession()->responseNotContains('data-big-pipe-nojs-placeholder-id');
    $this->assertSession()->buttonExists('Vote');
    $this->assertSession()->buttonNotExists('Remove vote');
    $this->assertDetailActionsEditLink($idea_id, FALSE);
    $this->assertSession()->linkByHrefNotExists('/ideas/' . $idea_id . '/edit');
    $this->assertStandaloneVoteCount($idea_id, 1);

    // Verify anonymous visitor after authenticated hits STILL gets clean
    // PageCache MISS -> HIT with zero Vote/Edit/Merge buttons leaked.
    $this->switchUser(new AnonymousUserSession());
    $this->drupalGet('/ideas/' . $idea_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('MISS', 'anon after authenticated visits');
    $this->assertSession()->buttonNotExists('Vote');
    $this->assertSession()->buttonNotExists('Remove vote');
    $this->assertDetailActionsEditLink($idea_id, FALSE);
    $this->assertSession()->linkByHrefNotExists('/ideas/' . $idea_id . '/edit');
    $this->assertStandaloneVoteCount($idea_id, 1);

    $this->drupalGet('/ideas/' . $idea_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertPageCacheHeader('HIT', 'anon after authenticated visits cached');
    $this->assertSession()->buttonNotExists('Vote');
    $this->assertSession()->buttonNotExists('Remove vote');
    $this->assertDetailActionsEditLink($idea_id, FALSE);
    $this->assertSession()->linkByHrefNotExists('/ideas/' . $idea_id . '/edit');
  }

  /**
   * Tests AC7 voter privacy across all HTML routes and roles.
   */
  public function testVoterPrivacyAcrossAllHtmlViews(): void {
    $voter_alpha_name = 'secret_voter_alpha_91827';
    $voter_beta_name = 'secret_voter_beta_64538';

    $author = $this->createUserWithRole('privacy_author', 'privacy_author_role', [
      'view ideas',
      'create ideas',
    ]);
    $voter_alpha = $this->createUserWithRole($voter_alpha_name, 'privacy_voter_role', [
      'view ideas',
      'vote on ideas',
    ]);
    $voter_beta = $this->createUserWithRole($voter_beta_name, 'privacy_voter_role', [
      'view ideas',
      'vote on ideas',
    ]);
    $moderator = $this->createUserWithRole('privacy_mod', 'privacy_mod_role', [
      'administer ideas',
    ]);

    $idea = Idea::create([
      'title' => 'Privacy Audited Idea',
      'description' => 'Ensure voter identities never leak in HTML.',
      'uid' => $author->id(),
    ]);
    $idea->save();
    $idea_id = (int) $idea->id();

    $target = Idea::create([
      'title' => 'Privacy Merge Target',
      'description' => 'Secondary idea for merge form rendering.',
      'uid' => $author->id(),
    ]);
    $target->save();

    $vote_manager = $this->container->get('ideas.vote_manager');
    $this->assertTrue($vote_manager->vote($idea, $voter_alpha));
    $this->assertTrue($vote_manager->vote($idea, $voter_beta));

    $forbidden_tokens = [
      $voter_alpha_name,
      $voter_beta_name,
      '/user/' . $voter_alpha->id(),
      '/user/' . $voter_beta->id(),
    ];

    $routes_by_account = [
      [new AnonymousUserSession(), ['/ideas', '/ideas/' . $idea_id]],
      [$voter_alpha, ['/ideas', '/ideas/' . $idea_id]],
      [$author, ['/ideas', '/ideas/' . $idea_id, '/ideas/' . $idea_id . '/edit']],
      [
        $moderator,
        [
          '/ideas',
          '/ideas/' . $idea_id,
          '/ideas/' . $idea_id . '/edit',
          '/ideas/' . $idea_id . '/merge',
          '/admin/content/ideas',
        ],
      ],
    ];

    foreach ($routes_by_account as [$account, $paths]) {
      $this->switchUser($account);
      foreach ($paths as $path) {
        $this->drupalGet($path);
        $this->assertSession()->statusCodeEquals(200);
        foreach ($forbidden_tokens as $token) {
          $this->assertSession()->responseNotContains($token);
        }
      }
    }
  }

  /**
   * Switches the active account for subsequent HTTP requests.
   */
  private function switchUser(AccountInterface $account): void {
    $this->activeAccount = $account;
    $this->setCurrentUser($account);
    if (isset($this->mink)) {
      $this->getSession()->getDriver()->getClient()->getCookieJar()->clear();
    }
  }

  /**
   * Asserts the X-Drupal-Cache header value on the last response.
   */
  private function assertPageCacheHeader(string $expected, string $context): void {
    $actual = $this->getSession()->getResponseHeader('X-Drupal-Cache');
    $this->assertSame($expected, $actual, "Expected X-Drupal-Cache: $expected for $context.");
  }

  /**
   * Asserts the X-Drupal-Dynamic-Cache header value on the last response.
   */
  private function assertDynamicPageCacheHeader(string $expected, string $context): void {
    $actual = $this->getSession()->getResponseHeader('X-Drupal-Dynamic-Cache');
    $this->assertSame($expected, $actual, "Expected X-Drupal-Dynamic-Cache: $expected for $context.");
  }

  /**
   * Asserts a single-hop 302 redirect and its X-Drupal-Cache status.
   */
  private function assertCachedRedirect(string $from_path, string $expected_target_path, string $expected_cache): void {
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    try {
      $this->drupalGet($from_path);
      $this->assertSession()->statusCodeEquals(302);
      $this->assertPageCacheHeader($expected_cache, "302 redirect $from_path -> $expected_target_path");
      $location = (string) $this->getSession()->getResponseHeader('Location');
      $this->assertSame($expected_target_path, parse_url($location, PHP_URL_PATH));
    }
    finally {
      $client->followRedirects(TRUE);
    }
  }

  /**
   * Asserts whether .ideas-detail-actions contains the Edit link for an idea.
   */
  private function assertDetailActionsEditLink(int $idea_id, bool $expected): void {
    $nodes = $this->getNodeElementsByXpath(
      '//div[contains(@class, "ideas-detail-actions")]//a[@href=:href]',
      [':href' => '/ideas/' . $idea_id . '/edit'],
    );
    $this->assertCount($expected ? 1 : 0, $nodes);
  }

  /**
   * Asserts that [data-idea-votes="{id}"] contains ONLY the bare integer count.
   */
  private function assertStandaloneVoteCount(int $idea_id, int $expected): void {
    $nodes = $this->getNodeElementsByXpath('//*[@data-idea-votes=:id]', [':id' => (string) $idea_id]);
    $this->assertCount(1, $nodes, "Expected exactly one [data-idea-votes='$idea_id'] element.");
    $this->assertSame((string) $expected, $nodes[0]->getText());
  }

  /**
   * Creates a user assigned to the given role, creating the role if needed.
   *
   * @param string $name
   *   Username.
   * @param string $role_id
   *   Role machine name.
   * @param string[] $permissions
   *   Permissions granted to the role when created.
   */
  private function createUserWithRole(string $name, string $role_id, array $permissions): User {
    $role = Role::load($role_id);
    if (!$role instanceof Role) {
      $role = Role::create([
        'id' => $role_id,
        'label' => $role_id,
      ]);
      foreach ($permissions as $permission) {
        $role->grantPermission($permission);
      }
      $role->save();
    }

    $user = User::create([
      'name' => $name,
      'status' => 1,
      'roles' => [$role_id],
    ]);
    $user->save();

    return $user;
  }

}
