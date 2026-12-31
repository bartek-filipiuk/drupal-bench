<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Behat\Mink\Driver\BrowserKitDriver;
use Behat\Mink\Driver\DriverInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\ideas\Exception\IdeaMergedException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\block\Traits\BlockCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelBrowser;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests end-to-end no-JS HTML flows for the Ideas board, forms, and moderation.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
final class IdeaHttpFlowTest extends KernelTestBase {

  use BlockCreationTrait;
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
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('idea');
    $this->installSchema('ideas', ['ideas_vote']);
    $this->installConfig(['system', 'user']);

    $this->config('system.site')->set('name', 'Ideas Site')->save();
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $this->placeBlock('page_title_block');
    $this->placeBlock('system_breadcrumb_block');
    $this->placeBlock('local_tasks_block');

    // Create uid 1 first so regular test accounts do not bypass access checks.
    $root = User::create(['name' => 'root_user', 'status' => 1]);
    $root->save();

    $anon_role = Role::load(RoleInterface::ANONYMOUS_ID);
    $anon_role->grantPermission('view ideas');
    $anon_role->save();
  }

  /**
   * {@inheritdoc}
   *
   * Mirrors PHP-FPM per-request lifecycle in Kernel tests: clears the unpopped
   * main request left by KernelPreHandle and the static entity access cache
   * before each main HTTP request.
   */
  protected function getDefaultDriverInstance(): DriverInterface {
    $inner_kernel = $this->container->get('http_kernel');
    $request_stack = $this->container->get('request_stack');
    $entity_type_manager = $this->container->get('entity_type.manager');

    $kernel = new class($inner_kernel, $request_stack, $entity_type_manager) implements HttpKernelInterface {

      public function __construct(
        private readonly HttpKernelInterface $inner,
        private readonly RequestStack $requestStack,
        private readonly EntityTypeManagerInterface $entityTypeManager,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        if ($type === self::MAIN_REQUEST) {
          while ($this->requestStack->getCurrentRequest() !== NULL) {
            $this->requestStack->pop();
          }
          $this->entityTypeManager->getAccessControlHandler('idea')->resetCache();
          (new FormState())->clearErrors();
        }
        return $this->inner->handle($request, $type, $catch);
      }

    };

    return new BrowserKitDriver(new HttpKernelBrowser($kernel));
  }

  /**
   * Tests /ideas/add form contract, validation, redirect, and XSS escaping.
   */
  public function testAddIdeaFormAndXssEscaping(): void {
    $viewer = $this->createUserWithPermissions('viewer_add', ['view ideas']);
    $author = $this->createUserWithPermissions('author_add', ['view ideas', 'create ideas']);
    $moderator = $this->createUserWithPermissions('mod_add', ['administer ideas']);

    // Anonymous and viewer without create ideas receive 403.
    $this->switchUser(new AnonymousUserSession());
    $this->drupalGet('/ideas/add');
    $this->assertSession()->statusCodeEquals(403);

    $this->switchUser($viewer);
    $this->drupalGet('/ideas/add');
    $this->assertSession()->statusCodeEquals(403);

    // Author sees ONLY Title, Description, Save (no Status/Published/Delete).
    $this->switchUser($author);
    $this->drupalGet('/ideas/add');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('Title');
    $this->assertSession()->fieldExists('Description');
    $this->assertSession()->buttonExists('Save');
    $this->assertSession()->fieldNotExists('Status');
    $this->assertSession()->fieldNotExists('Published');
    $this->assertSession()->linkNotExists('Delete');
    $this->assertSession()->buttonNotExists('Delete');

    // Moderator on /ideas/add ALSO sees ONLY Title, Description, and Save (S5).
    $this->switchUser($moderator);
    $this->drupalGet('/ideas/add');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('Title');
    $this->assertSession()->fieldExists('Description');
    $this->assertSession()->buttonExists('Save');
    $this->assertSession()->fieldNotExists('Status');
    $this->assertSession()->fieldNotExists('Published');

    // Blank / whitespace inputs fail validation without creating an entity.
    $this->switchUser($author);
    $this->drupalGet('/ideas/add');
    $this->submitFormValues([
      'Title' => "   \t  ",
      'Description' => 'Valid description',
    ], 'Save');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertStringEndsWith('/ideas/add', $this->getPath());
    $this->assertCount(0, Idea::loadMultiple());

    $this->submitFormValues([
      'Title' => 'Valid title',
      'Description' => "\u{00A0}\u{3000}",
    ], 'Save');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertStringEndsWith('/ideas/add', $this->getPath());
    $this->assertCount(0, Idea::loadMultiple());

    // Valid submission with XSS payload creates a published Open idea.
    $xss_title = 'Dark mode <script>alert("t")</script>';
    $xss_desc = "First line\n<b>bold</b><script>alert('d')</script>";
    $this->drupalGet('/ideas/add');
    $this->submitFormValues([
      'Title' => $xss_title,
      'Description' => $xss_desc,
    ], 'Save');

    $ideas = Idea::loadMultiple();
    $this->assertCount(1, $ideas);
    $idea = reset($ideas);
    $this->assertInstanceOf(IdeaInterface::class, $idea);
    $idea_id = (int) $idea->id();

    $this->assertSame('/ideas/' . $idea_id, $this->getPath());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertTrue($idea->isPublished());
    $this->assertSame(IdeaInterface::STATUS_OPEN, $idea->getStatus());
    $this->assertSame(0, $idea->getVoteCount());
    $this->assertSame((int) $author->id(), (int) $idea->getOwnerId());

    // Single H1 from page title, escaped output, bare integer vote count.
    $h1s = $this->getNodeElementsByXpath('//h1');
    $this->assertCount(1, $h1s);
    $this->assertSession()->responseNotContains('<script>alert("t")</script>');
    $this->assertSession()->responseNotContains("<script>alert('d')</script>");
    $this->assertSession()->pageTextContains($xss_title);
    $this->assertSession()->pageTextContains('Open');
    $this->assertStandaloneVoteCount($idea_id, 0);

    // Appears on /ideas with escaped title and standalone bare vote count.
    $this->drupalGet('/ideas');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseNotContains('<script>alert("t")</script>');
    $this->assertSession()->linkExists($xss_title);
    $this->assertStandaloneVoteCount($idea_id, 0);
  }

  /**
   * Tests /ideas/{id}/edit for authors versus moderators and status locking.
   */
  public function testEditIdeaFormAuthorVsModerator(): void {
    $author = $this->createUserWithPermissions('author_edit', ['view ideas', 'create ideas']);
    $other = $this->createUserWithPermissions('other_edit', ['view ideas', 'create ideas']);
    $moderator = $this->createUserWithPermissions('mod_edit', ['administer ideas']);

    $idea = Idea::create([
      'title' => 'Original title',
      'description' => 'Original description',
      'uid' => $author->id(),
    ]);
    $idea->save();
    $idea_id = (int) $idea->id();

    // Another author receives 403.
    $this->switchUser($other);
    $this->drupalGet('/ideas/' . $idea_id . '/edit');
    $this->assertSession()->statusCodeEquals(403);

    // Author edits own Open idea: ONLY Title, Description, Save.
    $this->switchUser($author);
    $this->drupalGet('/ideas/' . $idea_id . '/edit');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('Title');
    $this->assertSession()->fieldExists('Description');
    $this->assertSession()->buttonExists('Save');
    $this->assertSession()->fieldNotExists('Status');
    $this->assertSession()->fieldNotExists('Published');
    $this->assertSession()->buttonNotExists('Delete');

    $this->submitFormValues([
      'Title' => 'Updated by author',
      'Description' => 'Author revised description',
    ], 'Save');
    $this->assertSame('/ideas/' . $idea_id, $this->getPath());
    $this->assertSession()->pageTextContains('Updated by author');
    $this->assertSession()->pageTextContains('Author revised description');

    // Moderator sees Title, Description, Status (4 choices), Published, Save.
    $this->switchUser($moderator);
    $this->drupalGet('/ideas/' . $idea_id . '/edit');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('Title');
    $this->assertSession()->fieldExists('Description');
    $this->assertSession()->fieldExists('Status');
    $this->assertSession()->fieldExists('Published');
    $this->assertSession()->buttonExists('Save');
    $this->assertSession()->buttonNotExists('Delete');
    $this->assertSession()->optionExists('Status', 'Open');
    $this->assertSession()->optionExists('Status', 'Planned');
    $this->assertSession()->optionExists('Status', 'Done');
    $this->assertSession()->optionExists('Status', 'Declined');

    $this->submitFormValues([
      'Title' => 'Moderated title',
      'Status' => 'planned',
    ], 'Save');
    $this->assertSame('/ideas/' . $idea_id, $this->getPath());
    $this->assertSession()->pageTextContains('Moderated title');
    $this->assertSession()->pageTextContains('Planned');

    // Author loses edit access once status is no longer Open.
    $this->switchUser($author);
    $this->drupalGet('/ideas/' . $idea_id . '/edit');
    $this->assertSession()->statusCodeEquals(403);

    // Moderator can still edit Planned/Done/Declined ideas.
    $this->switchUser($moderator);
    $this->drupalGet('/ideas/' . $idea_id . '/edit');
    $this->assertSession()->statusCodeEquals(200);
    $this->submitFormValues(['Status' => 'done'], 'Save');
    $this->assertSame('/ideas/' . $idea_id, $this->getPath());
    $this->assertSession()->pageTextContains('Done');
  }

  /**
   * Tests /ideas ordering, 20/page pagination, status filters, and visibility.
   */
  public function testBoardOrderingPaginationStatusFilterAndVisibility(): void {
    $moderator = $this->createUserWithPermissions('mod_board', ['administer ideas']);
    $created_ids = [];

    // Create 25 published unmerged ideas with deterministic votes & timestamps.
    // Top 3 specifically test tie-breaking:
    // - #1: 50 votes, created 2000
    // - #2 & #3: 40 votes, created 3000 -> higher ID must sort first.
    // - #4: 40 votes, created 2000 -> older created sorts after #2/#3.
    $top1 = Idea::create([
      'title' => 'Top votes idea',
      'description' => 'Desc',
      'status' => IdeaInterface::STATUS_PLANNED,
      'vote_count' => 50,
      'created' => 2000,
      'uid' => 0,
    ]);
    $top1->save();

    $tie_older = Idea::create([
      'title' => 'Tie older created',
      'description' => 'Desc',
      'status' => IdeaInterface::STATUS_OPEN,
      'vote_count' => 40,
      'created' => 2000,
      'uid' => 0,
    ]);
    $tie_older->save();

    $tie_lower_id = Idea::create([
      'title' => 'Tie lower ID',
      'description' => 'Desc',
      'status' => IdeaInterface::STATUS_DONE,
      'vote_count' => 40,
      'created' => 3000,
      'uid' => 0,
    ]);
    $tie_lower_id->save();

    $tie_higher_id = Idea::create([
      'title' => 'Tie higher ID',
      'description' => 'Desc',
      'status' => IdeaInterface::STATUS_DECLINED,
      'vote_count' => 40,
      'created' => 3000,
      'uid' => 0,
    ]);
    $tie_higher_id->save();

    $created_ids[] = (int) $top1->id();
    $created_ids[] = (int) $tie_higher_id->id();
    $created_ids[] = (int) $tie_lower_id->id();
    $created_ids[] = (int) $tie_older->id();

    for ($i = 21; $i >= 1; $i--) {
      $filler = Idea::create([
        'title' => sprintf('Board filler %02d', $i),
        'description' => 'Desc',
        'status' => $i % 2 === 0 ? IdeaInterface::STATUS_PLANNED : IdeaInterface::STATUS_OPEN,
        'vote_count' => $i,
        'created' => 1000 + $i,
        'uid' => 0,
      ]);
      $filler->save();
      $created_ids[] = (int) $filler->id();
    }

    // Unpublished and merged ideas must NEVER appear on /ideas, even for mods.
    $unpub = Idea::create([
      'title' => 'Unpublished board hidden',
      'description' => 'Desc',
      'published' => FALSE,
      'vote_count' => 999,
      'uid' => 0,
    ]);
    $unpub->save();

    $merged = Idea::create([
      'title' => 'Merged board hidden',
      'description' => 'Desc',
      'published' => TRUE,
      'vote_count' => 999,
      'merged_into' => $top1->id(),
      'uid' => 0,
    ]);
    $merged->save();

    // Check anonymous and moderator see identical published unmerged board.
    foreach ([new AnonymousUserSession(), $moderator] as $account) {
      $this->switchUser($account);
      $this->drupalGet('/ideas');
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->pageTextNotContains('Unpublished board hidden');
      $this->assertSession()->pageTextNotContains('Merged board hidden');

      $vote_nodes = $this->getNodeElementsByXpath('//*[@data-idea-votes]');
      $this->assertCount(20, $vote_nodes);
      $page1_ids = array_map(
        static fn ($el): int => (int) $el->getAttribute('data-idea-votes'),
        $vote_nodes,
      );
      $this->assertSame(array_slice($created_ids, 0, 20), $page1_ids);

      // Verify exact link, status, and standalone bare integer vote count.
      $this->assertSession()->linkByHrefExists('/ideas/' . $top1->id());
      $this->assertStandaloneVoteCount((int) $top1->id(), 50);

      // Page 2 has the remaining 5 items in exact order.
      $this->drupalGet('/ideas', ['query' => ['page' => 1]]);
      $this->assertSession()->statusCodeEquals(200);
      $page2_nodes = $this->getNodeElementsByXpath('//*[@data-idea-votes]');
      $this->assertCount(5, $page2_nodes);
      $page2_ids = array_map(
        static fn ($el): int => (int) $el->getAttribute('data-idea-votes'),
        $page2_nodes,
      );
      $this->assertSame(array_slice($created_ids, 20), $page2_ids);
    }

    // Status filters: case-insensitive valid statuses + unknown -> empty 200.
    $this->switchUser(new AnonymousUserSession());
    $this->drupalGet('/ideas', ['query' => ['status' => 'PLANNED']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Top votes idea');
    $this->assertSession()->pageTextNotContains('Tie lower ID');
    $this->assertSession()->pageTextNotContains('Tie higher ID');

    $this->drupalGet('/ideas', ['query' => ['status' => 'done']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertCount(1, $this->getNodeElementsByXpath('//*[@data-idea-votes]'));
    $this->assertSession()->pageTextContains('Tie lower ID');

    $this->drupalGet('/ideas', ['query' => ['status' => 'declined']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertCount(1, $this->getNodeElementsByXpath('//*[@data-idea-votes]'));
    $this->assertSession()->pageTextContains('Tie higher ID');

    $this->drupalGet('/ideas', ['query' => ['status' => 'unknown_status']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertCount(0, $this->getNodeElementsByXpath('//*[@data-idea-votes]'));

    // Non-scalar ?status[]=open must degrade cleanly to empty 200, not 400/500.
    $this->drupalGet('/ideas', ['query' => ['status' => ['open']]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertCount(0, $this->getNodeElementsByXpath('//*[@data-idea-votes]'));
  }

  /**
   * Tests Vote/Remove vote, double-click safety, status locks, and privacy.
   */
  public function testVotingFlowDoubleClickSafetyAndStatusLock(): void {
    $voter = $this->createUserWithPermissions('secret_voter_name_42', ['view ideas', 'vote on ideas']);
    $viewer = $this->createUserWithPermissions('viewer_vote', ['view ideas']);
    $moderator = $this->createUserWithPermissions('mod_vote', ['administer ideas']);

    $idea = Idea::create([
      'title' => 'Votable idea',
      'description' => 'Vote on me',
      'uid' => 0,
    ]);
    $idea->save();
    $idea_id = (int) $idea->id();

    // Anonymous and viewer without vote permission see no vote buttons.
    foreach ([new AnonymousUserSession(), $viewer] as $account) {
      $this->switchUser($account);
      $this->drupalGet('/ideas/' . $idea_id);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertStandaloneVoteCount($idea_id, 0);
      $this->assertSession()->buttonNotExists('Vote');
      $this->assertSession()->buttonNotExists('Remove vote');
    }

    // Voter sees Vote button on Open idea.
    $this->switchUser($voter);
    $this->drupalGet('/ideas/' . $idea_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertStandaloneVoteCount($idea_id, 0);
    $this->assertSession()->buttonExists('Vote');
    $this->assertSession()->buttonNotExists('Remove vote');

    // Capture the Vote form payload to simulate a stale double-click replay.
    $stale_vote_post = $this->extractFormValues('Vote');

    // Submit Vote -> count increments to 1, button switches to Remove vote.
    $this->submitFormValues([], 'Vote');
    $this->assertSame('/ideas/' . $idea_id, $this->getPath());
    $this->assertStandaloneVoteCount($idea_id, 1);
    $this->assertSession()->buttonExists('Remove vote');
    $this->assertSession()->buttonNotExists('Vote');

    // Replaying the stale Vote POST must NOT accidentally toggle the vote off.
    $this->postRaw('/ideas/' . $idea_id, $stale_vote_post);
    $this->assertSame('/ideas/' . $idea_id, $this->getPath());
    $this->assertStandaloneVoteCount($idea_id, 1);
    $this->assertSession()->buttonExists('Remove vote');

    // Voter username must never leak on detail page or board.
    $this->assertSession()->pageTextNotContains('secret_voter_name_42');
    $this->drupalGet('/ideas');
    $this->assertSession()->pageTextNotContains('secret_voter_name_42');

    // Capture stale Remove vote payload, then remove vote.
    $this->drupalGet('/ideas/' . $idea_id);
    $stale_unvote_post = $this->extractFormValues('Remove vote');
    $this->submitFormValues([], 'Remove vote');
    $this->assertSame('/ideas/' . $idea_id, $this->getPath());
    $this->assertStandaloneVoteCount($idea_id, 0);
    $this->assertSession()->buttonExists('Vote');
    $this->assertSession()->buttonNotExists('Remove vote');

    // Replaying stale Remove vote POST keeps count at 0 without error.
    $this->postRaw('/ideas/' . $idea_id, $stale_unvote_post);
    $this->assertSame('/ideas/' . $idea_id, $this->getPath());
    $this->assertStandaloneVoteCount($idea_id, 0);
    $this->assertSession()->buttonExists('Vote');

    // Planned ideas remain votable.
    $idea = Idea::load($idea_id);
    $idea->setStatus(IdeaInterface::STATUS_PLANNED)->save();
    $this->drupalGet('/ideas/' . $idea_id);
    $this->submitFormValues([], 'Vote');
    $this->assertStandaloneVoteCount($idea_id, 1);

    // Done and Declined keep vote count visible while hiding vote buttons.
    foreach ([IdeaInterface::STATUS_DONE, IdeaInterface::STATUS_DECLINED] as $closed_status) {
      $this->switchUser($moderator);
      $this->drupalGet('/ideas/' . $idea_id . '/edit');
      $this->submitFormValues(['Status' => $closed_status], 'Save');
      $this->assertSame('/ideas/' . $idea_id, $this->getPath(), 'Edit redirect failed for status ' . $closed_status);
      $this->container->get('entity_type.manager')->getStorage('idea')->resetCache([$idea_id]);
      $this->assertSame($closed_status, Idea::load($idea_id)->getStatus(), 'Idea status did not update to ' . $closed_status);

      $this->switchUser($voter);
      $this->drupalGet('/ideas/' . $idea_id);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertStandaloneVoteCount($idea_id, 1);
      $this->assertSession()->buttonNotExists('Vote');
      $this->assertSession()->buttonNotExists('Remove vote');
    }
  }

  /**
   * Tests unpublished ideas return 404 with zero title leak for non-moderators.
   */
  public function testUnpublishedIdeasReturn404WithZeroTitleLeak(): void {
    $author = $this->createUserWithPermissions('author_unpub', ['view ideas', 'create ideas']);
    $viewer = $this->createUserWithPermissions('viewer_unpub', ['view ideas']);
    $moderator = $this->createUserWithPermissions('mod_unpub', ['administer ideas']);

    $secret_title = 'TOP_SECRET_UNPUBLISHED_IDEA_991';
    $idea = Idea::create([
      'title' => $secret_title,
      'description' => 'Secret description 991',
      'uid' => $author->id(),
    ]);
    $idea->save();
    $idea_id = (int) $idea->id();

    // Moderator unpublishes via /ideas/{id}/edit.
    $this->switchUser($moderator);
    $this->drupalGet('/ideas/' . $idea_id . '/edit');
    $this->submitFormValues(['Published' => FALSE], 'Save');
    $this->assertSession()->statusCodeEquals(200);

    // Anonymous, viewer, and own author get 404 with zero title leak anywhere.
    foreach ([new AnonymousUserSession(), $viewer, $author] as $account) {
      $this->switchUser($account);
      foreach (['/ideas/' . $idea_id, '/ideas/' . $idea_id . '/edit', '/ideas/' . $idea_id . '/merge'] as $path) {
        $this->drupalGet($path);
        $this->assertSession()->statusCodeEquals(404);
        $this->assertSession()->responseNotContains($secret_title);
        $this->assertSession()->responseNotContains('Secret description 991');
      }
    }

    // Moderator still accesses view, edit, merge, and admin list.
    $this->switchUser($moderator);
    $this->drupalGet('/ideas/' . $idea_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains($secret_title);

    $this->drupalGet('/ideas/' . $idea_id . '/edit');
    $this->assertSession()->statusCodeEquals(200);

    $this->drupalGet('/ideas/' . $idea_id . '/merge');
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Tests /ideas/{id}/merge, chained 302 redirects, and unpublished target 404.
   */
  public function testMergeFlowChainedRedirectsAndUnpublishedTarget404(): void {
    $viewer = $this->createUserWithPermissions('viewer_merge', ['view ideas']);
    $voter1 = $this->createUserWithPermissions('voter_merge_1', ['view ideas', 'vote on ideas']);
    $voter2 = $this->createUserWithPermissions('voter_merge_2', ['view ideas', 'vote on ideas']);
    $voter3 = $this->createUserWithPermissions('voter_merge_3', ['view ideas', 'vote on ideas']);
    $moderator = $this->createUserWithPermissions('mod_merge', ['administer ideas']);

    $idea_a = Idea::create(['title' => 'Idea Alpha', 'description' => 'Alpha', 'uid' => 0]);
    $idea_a->save();
    $idea_b = Idea::create(['title' => 'Idea Beta', 'description' => 'Beta', 'uid' => 0]);
    $idea_b->save();
    $idea_c = Idea::create(['title' => 'Idea Gamma', 'description' => 'Gamma', 'uid' => 0]);
    $idea_c->save();
    $idea_u = Idea::create([
      'title' => 'Idea Unpublished Target',
      'description' => 'Hidden',
      'published' => FALSE,
      'uid' => 0,
    ]);
    $idea_u->save();

    $vote_manager = $this->container->get('ideas.vote_manager');
    $vote_manager->vote($idea_a, $voter1);
    $vote_manager->vote($idea_b, $voter1);
    $vote_manager->vote($idea_a, $voter2);
    $vote_manager->vote($idea_c, $voter3);

    $id_a = (int) $idea_a->id();
    $id_b = (int) $idea_b->id();
    $id_c = (int) $idea_c->id();

    // Non-moderator gets 403 on published idea's merge form.
    $this->switchUser($viewer);
    $this->drupalGet('/ideas/' . $id_a . '/merge');
    $this->assertSession()->statusCodeEquals(403);

    // Moderator opens /ideas/{A}/merge: no-JS select "Merge into" & "Merge".
    $this->switchUser($moderator);
    $this->drupalGet('/ideas/' . $id_a . '/merge');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('Merge into');
    $this->assertSession()->buttonExists('Merge');
    $this->assertSession()->optionExists('Merge into', 'Idea Beta');
    $this->assertSession()->optionExists('Merge into', 'Idea Gamma');
    $this->assertSession()->optionNotExists('Merge into', 'Idea Alpha');
    $this->assertSession()->optionNotExists('Merge into', 'Idea Unpublished Target');
    $this->assertSession()->pageTextNotContains('voter_merge_1');
    $this->assertSession()->pageTextNotContains('voter_merge_2');

    // Merge A into B -> redirects to /ideas/{B}, deduplicated vote count is 2.
    $this->submitFormValues(['Merge into' => (string) $id_b], 'Merge');
    $this->assertSame('/ideas/' . $id_b, $this->getPath());
    $this->assertStandaloneVoteCount($id_b, 2);

    // A no longer appears on /ideas; /ideas/{A} returns 302 to /ideas/{B}.
    $this->drupalGet('/ideas');
    $this->assertSession()->pageTextNotContains('Idea Alpha');
    $this->assertSession()->pageTextContains('Idea Beta');

    $this->switchUser(new AnonymousUserSession());
    $this->assertRedirectResponse('/ideas/' . $id_a, '/ideas/' . $id_b);

    // Edit and merge on merged A return 403 even for moderator.
    $this->switchUser($moderator);
    $this->drupalGet('/ideas/' . $id_a . '/edit');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('/ideas/' . $id_a . '/merge');
    $this->assertSession()->statusCodeEquals(403);

    // Merge B into C -> C gets 3 deduplicated votes; A and B 1-hop 302 to C.
    $this->drupalGet('/ideas/' . $id_b . '/merge');
    $this->assertSession()->optionNotExists('Merge into', 'Idea Alpha');
    $this->submitFormValues(['Merge into' => (string) $id_c], 'Merge');
    $this->assertSame('/ideas/' . $id_c, $this->getPath());
    $this->assertStandaloneVoteCount($id_c, 3);

    $this->switchUser(new AnonymousUserSession());
    $this->assertRedirectResponse('/ideas/' . $id_a, '/ideas/' . $id_c);
    $this->assertRedirectResponse('/ideas/' . $id_b, '/ideas/' . $id_c);

    // Unpublish C: A, B, and C return 404 to non-moderators with zero title
    // leak; moderator still gets 302 from A/B to C and 200 on C.
    $this->switchUser($moderator);
    $this->drupalGet('/ideas/' . $id_c . '/edit');
    $this->submitFormValues(['Published' => FALSE], 'Save');

    foreach ([new AnonymousUserSession(), $viewer] as $account) {
      $this->switchUser($account);
      foreach ([$id_a, $id_b, $id_c] as $id) {
        $this->drupalGet('/ideas/' . $id);
        $this->assertSession()->statusCodeEquals(404);
        $this->assertSession()->responseNotContains('Idea Alpha');
        $this->assertSession()->responseNotContains('Idea Beta');
        $this->assertSession()->responseNotContains('Idea Gamma');
      }
    }

    $this->switchUser($moderator);
    $this->assertRedirectResponse('/ideas/' . $id_a, '/ideas/' . $id_c);
    $this->assertRedirectResponse('/ideas/' . $id_b, '/ideas/' . $id_c);
    $this->drupalGet('/ideas/' . $id_c);
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Tests /admin/content/ideas list builder access, columns, and privacy.
   */
  public function testAdminCollectionListBuilder(): void {
    $viewer = $this->createUserWithPermissions('viewer_admin', ['view ideas']);
    $voter = $this->createUserWithPermissions('hidden_admin_voter_77', ['view ideas', 'vote on ideas']);
    $moderator = $this->createUserWithPermissions('mod_admin', ['administer ideas']);

    $pub = Idea::create(['title' => 'Admin Published Idea', 'description' => 'Pub', 'uid' => 0]);
    $pub->save();
    $unpub = Idea::create([
      'title' => 'Admin Unpublished Idea',
      'description' => 'Unpub',
      'published' => FALSE,
      'uid' => 0,
    ]);
    $unpub->save();
    $merged = Idea::create([
      'title' => 'Admin Merged Idea',
      'description' => 'Merged',
      'merged_into' => $pub->id(),
      'uid' => 0,
    ]);
    $merged->save();

    $this->container->get('ideas.vote_manager')->vote($pub, $voter);

    $this->switchUser($viewer);
    $this->drupalGet('/admin/content/ideas');
    $this->assertSession()->statusCodeEquals(403);

    $this->switchUser($moderator);
    $this->drupalGet('/admin/content/ideas');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Admin Published Idea');
    $this->assertSession()->pageTextContains('Admin Unpublished Idea');
    $this->assertSession()->pageTextContains('Admin Merged Idea');
    $this->assertSession()->pageTextNotContains('hidden_admin_voter_77');
    $this->assertSession()->linkByHrefExists('/ideas/' . $pub->id() . '/edit');
    $this->assertSession()->linkByHrefExists('/ideas/' . $pub->id() . '/merge');
    $this->assertSession()->linkByHrefNotExists('/ideas/' . $merged->id() . '/edit');
    $this->assertSession()->linkByHrefNotExists('/ideas/' . $merged->id() . '/merge');
  }

  /**
   * Tests concurrent vote/merge protection on save and stale vote POST UX.
   */
  public function testConcurrentEditAgainstVoteAndMergeAndStaleVotePost(): void {
    $author = $this->createUserWithPermissions('author_race', [
      'view ideas',
      'create ideas',
    ]);
    $other = $this->createUserWithPermissions('other_race', [
      'view ideas',
      'create ideas',
    ]);
    $voter = $this->createUserWithPermissions('voter_race', [
      'view ideas',
      'vote on ideas',
    ]);
    $moderator = $this->createUserWithPermissions('mod_race', [
      'administer ideas',
    ]);

    $source = Idea::create([
      'title' => 'Race source idea',
      'description' => 'Initial description',
      'uid' => $author->id(),
    ]);
    $source->save();
    $source_id = (int) $source->id();

    $target = Idea::create([
      'title' => 'Race target idea',
      'description' => 'Target description',
      'uid' => $moderator->id(),
    ]);
    $target->save();
    $target_id = (int) $target->id();

    // Verify canonical route disables BigPipe so no-JS authenticated GETs
    // render lazy-built Vote form and Edit link synchronously.
    $canonical_route = $this->container->get('router.route_provider')
      ->getRouteByName('entity.idea.canonical');
    $this->assertTrue((bool) $canonical_route->getOption('_no_big_pipe'));

    // Verify lazy-built Edit link visibility: author sees it, other does not.
    $this->switchUser($author);
    $this->drupalGet('/ideas/' . $source_id);
    $this->assertCount(1, $this->getNodeElementsByXpath(
      '//div[contains(@class, "ideas-detail-actions")]//a[@href=:href]',
      [':href' => '/ideas/' . $source_id . '/edit'],
    ));

    $this->switchUser($other);
    $this->drupalGet('/ideas/' . $source_id);
    $this->assertCount(0, $this->getNodeElementsByXpath(
      '//div[contains(@class, "ideas-detail-actions")]//a[@href=:href]',
      [':href' => '/ideas/' . $source_id . '/edit'],
    ));

    // (a) Concurrent vote between loading /ideas/{id}/edit and submitting Save
    // must NOT be overwritten by the stale edit save.
    $this->switchUser($author);
    $this->drupalGet('/ideas/' . $source_id . '/edit');
    $this->assertSession()->statusCodeEquals(200);

    $storage = $this->container->get('entity_type.manager')->getStorage('idea');
    $stale_api_copy = $storage->loadUnchanged($source_id);

    $vote_manager = $this->container->get('ideas.vote_manager');
    $this->assertTrue($vote_manager->vote($source, $voter));

    $this->submitFormValues(['Title' => 'Edited during vote'], 'Save');
    $this->assertSame('/ideas/' . $source_id, $this->getPath());
    $this->assertSession()->pageTextContains('Edited during vote');
    $this->assertStandaloneVoteCount($source_id, 1);

    // Stale entity save (e.g. concurrent JSON:API PATCH) also preserves votes.
    $stale_api_copy->setTitle('Patched during vote');
    $stale_api_copy->save();
    $reloaded = $storage->loadUnchanged($source_id);
    $this->assertSame('Patched during vote', $reloaded->getTitle());
    $this->assertSame(1, $reloaded->getVoteCount());

    // (b) Stale vote POST after moderator closes voting returns 303 + error.
    $this->switchUser($voter);
    $this->drupalGet('/ideas/' . $source_id);
    $stale_unvote_post = $this->extractFormValues('Remove vote');

    $reloaded->setStatus(IdeaInterface::STATUS_DONE)->save();

    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    try {
      $this->postRaw('/ideas/' . $source_id, $stale_unvote_post);
      $this->assertSession()->statusCodeEquals(303);
      $location = (string) $this->getSession()->getResponseHeader('Location');
      $this->assertSame('/ideas/' . $source_id, parse_url($location, PHP_URL_PATH));
    }
    finally {
      $client->followRedirects(TRUE);
    }
    $this->drupalGet('/ideas/' . $source_id);
    $this->assertSession()->pageTextContains('Voting is no longer available for this idea.');
    $this->assertStandaloneVoteCount($source_id, 1);

    // (c) Concurrent merge between loading /ideas/{id}/edit and submitting Save
    // must NOT resurrect the merged idea.
    $this->switchUser($moderator);
    $this->drupalGet('/ideas/' . $source_id . '/edit');
    $this->assertSession()->statusCodeEquals(200);
    $stale_before_merge = $storage->loadUnchanged($source_id);

    $this->container->get('ideas.merge_manager')->merge(
      $storage->loadUnchanged($source_id),
      $storage->loadUnchanged($target_id),
    );

    // Submit stale edit form: route access rejects with 403, no resurrection.
    $this->submitFormValues(['Title' => 'Attempted resurrection'], 'Save');
    $this->assertSession()->statusCodeEquals(403);

    $source_after = $storage->loadUnchanged($source_id);
    $this->assertSame($target_id, $source_after->getMergedIntoId());
    $this->assertSame(0, $source_after->getVoteCount());
    $this->assertNotSame('Attempted resurrection', $source_after->getTitle());

    // Simulate in-flight merge right before IdeaForm::save(): caught cleanly
    // with an error message and redirect instead of an unhandled 500.
    $form_object = $this->container->get('entity_type.manager')->getFormObject('idea', 'edit');
    $stale_form_entity = clone $stale_before_merge;
    $stale_form_entity->setTitle('In-flight resurrection');
    $form_object->setEntity($stale_form_entity);
    $form = [];
    $form_state = new FormState();
    $this->assertSame(0, $form_object->save($form, $form_state));
    $redirect = $form_state->getRedirect();
    $this->assertSame('entity.idea.canonical', $redirect->getRouteName());
    $errors = $this->container->get('messenger')->messagesByType('error');
    $this->assertNotEmpty($errors);
    $this->assertStringContainsString('merged and can no longer be edited', (string) end($errors));
    $this->assertSame($target_id, $storage->loadUnchanged($source_id)->getMergedIntoId());

    // Direct storage save on stale pre-merge entity throws IdeaMergedException.
    $stale_before_merge->setTitle('Direct resurrection');
    $this->expectException(IdeaMergedException::class);
    $stale_before_merge->save();
  }

  /**
   * Switches the active account for subsequent HTTP kernel requests.
   */
  private function switchUser(AccountInterface $account): void {
    $this->setCurrentUser($account);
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
   * Submits the form containing the named button with given field edits.
   *
   * @param array<string, mixed> $edit
   *   Map of field labels/names to values.
   * @param string $submit
   *   Submit button text.
   */
  private function submitFormValues(array $edit, string $submit): void {
    $assert_session = $this->assertSession();
    $button = $assert_session->buttonExists($submit);
    $form = $assert_session->elementExists('xpath', './ancestor::form', $button);

    foreach ($edit as $locator => $value) {
      $field = $assert_session->fieldExists($locator, $form);
      if ($field->getAttribute('type') === 'checkbox') {
        $field->setValue((bool) $value);
      }
      else {
        $field->setValue((string) $value);
      }
    }

    $button->press();
  }

  /**
   * Extracts all input values of the form owning the named submit button.
   *
   * @return array<string, string>
   *   POST payload fields.
   */
  private function extractFormValues(string $submit): array {
    $assert_session = $this->assertSession();
    $button = $assert_session->buttonExists($submit);
    $form = $assert_session->elementExists('xpath', './ancestor::form', $button);

    $payload = [];
    foreach ($form->findAll('xpath', './/input[@name]') as $input) {
      $type = $input->getAttribute('type');
      if ($type === 'submit' && $input->getValue() !== $submit) {
        continue;
      }
      $name = (string) $input->getAttribute('name');
      $payload[$name] = (string) $input->getValue();
    }
    return $payload;
  }

  /**
   * Sends a raw POST request using the underlying BrowserKit client.
   *
   * @param string $path
   *   Request path.
   * @param array<string, string> $payload
   *   POST form fields.
   */
  private function postRaw(string $path, array $payload): void {
    $client = $this->getSession()->getDriver()->getClient();
    $client->request('POST', $path, $payload);
  }

  /**
   * Asserts a single-hop HTTP 302 redirect to the expected path.
   */
  private function assertRedirectResponse(string $from_path, string $expected_target_path): void {
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    try {
      $this->drupalGet($from_path);
      $this->assertSession()->statusCodeEquals(302);
      $location = (string) $this->getSession()->getResponseHeader('Location');
      $this->assertSame($expected_target_path, parse_url($location, PHP_URL_PATH));
    }
    finally {
      $client->followRedirects(TRUE);
    }
  }

  /**
   * Returns the current browser URL path without host or query string.
   */
  private function getPath(): string {
    return (string) parse_url($this->getUrl(), PHP_URL_PATH);
  }

  /**
   * Creates a user with a dedicated role carrying the given permissions.
   *
   * @param string $name
   *   Username and role suffix.
   * @param string[] $permissions
   *   Permissions to grant.
   */
  private function createUserWithPermissions(string $name, array $permissions): User {
    $role_id = 'role_' . $name;
    $role = Role::create([
      'id' => $role_id,
      'label' => $role_id,
    ]);
    foreach ($permissions as $permission) {
      $role->grantPermission($permission);
    }
    $role->save();

    $user = User::create([
      'name' => $name,
      'status' => 1,
      'roles' => [$role_id],
    ]);
    $user->save();

    return $user;
  }

}
