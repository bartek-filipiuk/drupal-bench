<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Render\RenderContext;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\jsonapi\JsonApiFilter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests Idea entity schema, validation, permissions, access, and query hooks.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
final class IdeaEntityAndAccessTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'file',
    'serialization',
    'jsonapi',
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
    $this->installConfig(['user']);
  }

  /**
   * Tests that the 4 permissions exist and are granted to no role on install.
   */
  public function testPermissionsExistAndNotGrantedByDefault(): void {
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $expected = [
      'view ideas',
      'create ideas',
      'vote on ideas',
      'administer ideas',
    ];

    foreach ($expected as $permission) {
      $this->assertArrayHasKey($permission, $permissions, "Permission '$permission' must be defined.");
    }
    $this->assertTrue((bool) ($permissions['administer ideas']['restrict access'] ?? FALSE));

    $custom_role = Role::create(['id' => 'member', 'label' => 'Member']);
    $custom_role->save();

    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID, 'member'] as $role_id) {
      $role = Role::load($role_id);
      $this->assertNotNull($role);
      foreach ($expected as $permission) {
        $this->assertFalse(
          $role->hasPermission($permission),
          "Role '$role_id' must not have '$permission' granted by default."
        );
      }
    }
  }

  /**
   * Tests ideas_vote schema composite PK and Idea base table indexes.
   */
  public function testSchemasAndConstraints(): void {
    $database = $this->container->get('database');
    $schema = $database->schema();

    $this->assertTrue($schema->tableExists('ideas_vote'));
    $this->assertTrue($schema->indexExists('idea', 'idea__board'));
    $this->assertTrue($schema->indexExists('idea', 'idea__board_status'));
    $this->assertTrue($schema->indexExists('idea', 'idea_field__merged_into__target_id'));
    $this->assertFalse($schema->indexExists('idea', 'idea__merged_into'));

    $database->insert('ideas_vote')
      ->fields([
        'idea_id' => 1,
        'uid' => 2,
        'created' => 1700000000,
      ])
      ->execute();

    $this->expectException(IntegrityConstraintViolationException::class);
    $database->insert('ideas_vote')
      ->fields([
        'idea_id' => 1,
        'uid' => 2,
        'created' => 1700000001,
      ])
      ->execute();
  }

  /**
   * Tests entity keys, defaults, trimming, helpers, and field validation.
   */
  public function testEntityDefaultsTrimmingAndValidation(): void {
    $entity_type = $this->container->get('entity_type.manager')->getDefinition('idea');
    $this->assertSame('published', $entity_type->getKey('published'));
    $this->assertFalse($entity_type->hasKey('status'), 'status must NOT be mapped to entity_keys[status].');

    $idea = Idea::create([
      'title' => "  Dark mode support  \t",
      'description' => "\n  Add a dark theme toggle.  \n",
      'uid' => 0,
    ]);
    $this->assertCount(0, $idea->validate());
    $idea->save();

    $loaded = Idea::load($idea->id());
    $this->assertInstanceOf(IdeaInterface::class, $loaded);
    $this->assertSame('Dark mode support', $loaded->getTitle());
    $this->assertSame('Add a dark theme toggle.', $loaded->getDescription());
    $this->assertTrue($loaded->isPublished());
    $this->assertSame(IdeaInterface::STATUS_OPEN, $loaded->getStatus());
    $this->assertSame('Open', $loaded->getStatusLabel());
    $this->assertTrue($loaded->isOpen());
    $this->assertTrue($loaded->isVotable());
    $this->assertSame(0, $loaded->getVoteCount());
    $this->assertNull($loaded->getMergedIntoId());
    $this->assertNull($loaded->getMergedInto());
    $this->assertFalse($loaded->isMerged());

    $loaded->setStatus(IdeaInterface::STATUS_PLANNED);
    $this->assertCount(0, $loaded->validate());
    $this->assertFalse($loaded->isOpen());
    $this->assertTrue($loaded->isVotable());

    $loaded->setStatus(IdeaInterface::STATUS_DONE);
    $this->assertCount(0, $loaded->validate());
    $this->assertFalse($loaded->isVotable());

    $loaded->setStatus(IdeaInterface::STATUS_DECLINED);
    $this->assertCount(0, $loaded->validate());
    $this->assertFalse($loaded->isVotable());

    // Whitespace-only title (ASCII and Unicode).
    $blank_title = Idea::create([
      'title' => "   \t\n  ",
      'description' => 'Valid description',
    ]);
    $this->assertGreaterThan(0, $blank_title->validate()->getByField('title')->count());

    $unicode_blank_title = Idea::create([
      'title' => "\u{00A0}\u{3000}",
      'description' => 'Valid description',
    ]);
    $this->assertGreaterThan(0, $unicode_blank_title->validate()->getByField('title')->count());

    // Empty title.
    $empty_title = Idea::create([
      'title' => '',
      'description' => 'Valid description',
    ]);
    $this->assertGreaterThan(0, $empty_title->validate()->getByField('title')->count());

    // Overlong title (> 255 characters).
    $long_title = Idea::create([
      'title' => str_repeat('a', 256),
      'description' => 'Valid description',
    ]);
    $this->assertGreaterThan(0, $long_title->validate()->getByField('title')->count());

    // Whitespace-only description.
    $blank_description = Idea::create([
      'title' => 'Valid title',
      'description' => "   \n\t ",
    ]);
    $this->assertGreaterThan(0, $blank_description->validate()->getByField('description')->count());

    // Invalid status.
    $invalid_status = Idea::create([
      'title' => 'Valid title',
      'description' => 'Valid description',
      'status' => 'bogus',
    ]);
    $this->assertGreaterThan(0, $invalid_status->validate()->getByField('status')->count());
  }

  /**
   * Tests entity access control matrix across roles, states, and merge chains.
   */
  public function testEntityAccessMatrix(): void {
    // Create uid 1 first so regular test accounts have uid > 1.
    $root = User::create(['name' => 'root', 'status' => 1]);
    $root->save();

    $viewer = $this->createUserWithPermissions('viewer', ['view ideas']);
    $author = $this->createUserWithPermissions('author', ['create ideas']);
    $other = $this->createUserWithPermissions('other', ['create ideas']);
    $moderator = $this->createUserWithPermissions('moderator', ['administer ideas']);
    $no_perm = $this->createUserWithPermissions('noperm', []);

    $admin_role = Role::create([
      'id' => 'administrator',
      'label' => 'Administrator',
      'is_admin' => TRUE,
    ]);
    $admin_role->save();
    $admin = User::create([
      'name' => 'site_admin',
      'status' => 1,
      'roles' => ['administrator'],
    ]);
    $admin->save();

    $anon_role = Role::load(RoleInterface::ANONYMOUS_ID);
    $anon_role->grantPermission('view ideas');
    $anon_role->save();
    $anon = User::getAnonymousUser();

    $pub_open = Idea::create([
      'title' => 'Published Open',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'status' => IdeaInterface::STATUS_OPEN,
    ]);
    $pub_open->save();

    $anon_owned = Idea::create([
      'title' => 'Anon Owned Open',
      'description' => 'Desc',
      'uid' => 0,
      'published' => TRUE,
      'status' => IdeaInterface::STATUS_OPEN,
    ]);
    $anon_owned->save();

    $unpub_own = Idea::create([
      'title' => 'Secret Unpublished',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => FALSE,
      'status' => IdeaInterface::STATUS_OPEN,
    ]);
    $unpub_own->save();

    $pub_planned = Idea::create([
      'title' => 'Published Planned',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'status' => IdeaInterface::STATUS_PLANNED,
    ]);
    $pub_planned->save();

    $pub_done = Idea::create([
      'title' => 'Published Done',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'status' => IdeaInterface::STATUS_DONE,
    ]);
    $pub_done->save();

    $pub_declined = Idea::create([
      'title' => 'Published Declined',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'status' => IdeaInterface::STATUS_DECLINED,
    ]);
    $pub_declined->save();

    $merged_to_pub = Idea::create([
      'title' => 'Merged to published',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'status' => IdeaInterface::STATUS_OPEN,
      'merged_into' => $pub_open->id(),
    ]);
    $merged_to_pub->save();

    $merged_to_unpub = Idea::create([
      'title' => 'Merged to unpublished',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'status' => IdeaInterface::STATUS_OPEN,
      'merged_into' => $unpub_own->id(),
    ]);
    $merged_to_unpub->save();

    // Two-hop chain A -> B -> unpublished C.
    $merged_two_hop = Idea::create([
      'title' => 'Two-hop merged to unpublished',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'status' => IdeaInterface::STATUS_OPEN,
      'merged_into' => $merged_to_unpub->id(),
    ]);
    $merged_two_hop->save();

    // Anonymous with view ideas: view published without 'user' cache context.
    $anon_view = $pub_open->access('view', $anon, TRUE);
    $this->assertTrue($anon_view->isAllowed());
    $this->assertNotContains('user', $anon_view->getCacheContexts());

    // Anonymous cannot view unpublished (view or view label) or update uid=0.
    $this->assertTrue($unpub_own->access('view', $anon, TRUE)->isForbidden());
    $this->assertTrue($unpub_own->access('view label', $anon, TRUE)->isForbidden());
    $anon_update = $anon_owned->access('update', $anon, TRUE);
    $this->assertTrue($anon_update->isForbidden());
    $this->assertNotContains('user', $anon_update->getCacheContexts());

    // Author with ONLY create ideas: can view own published, not others,
    // NEVER own unpublished (view or view label).
    $this->assertTrue($pub_open->access('view', $author));
    $this->assertFalse($anon_owned->access('view', $author));
    $this->assertTrue($unpub_own->access('view', $author, TRUE)->isForbidden());
    $this->assertTrue($unpub_own->access('view label', $author, TRUE)->isForbidden());

    // Author update rules: own published Open only, never non-Open, never
    // unpublished, never others', never merged.
    $this->assertTrue($pub_open->access('update', $author));
    $planned_update = $pub_planned->access('update', $author, TRUE);
    $this->assertTrue($planned_update->isForbidden());
    $this->assertNotContains('user', $planned_update->getCacheContexts());
    $this->assertFalse($pub_done->access('update', $author));
    $this->assertFalse($pub_declined->access('update', $author));
    $this->assertFalse($unpub_own->access('update', $author));
    $this->assertFalse($pub_open->access('update', $other));
    $this->assertFalse($merged_to_pub->access('update', $author));
    $this->assertFalse($pub_open->access('merge', $author));
    $this->assertFalse($pub_open->access('delete', $author));

    // Former author whose 'create ideas' permission was revoked must not
    // update or view their own open idea, and denials must not vary per user.
    $former_author_idea = Idea::create([
      'title' => 'Former author idea',
      'description' => 'Desc',
      'uid' => $no_perm->id(),
      'published' => TRUE,
      'status' => IdeaInterface::STATUS_OPEN,
    ]);
    $former_author_idea->save();
    $revoked_update = $former_author_idea->access('update', $no_perm, TRUE);
    $this->assertTrue($revoked_update->isForbidden());
    $this->assertNotContains('user', $revoked_update->getCacheContexts());
    $revoked_view = $former_author_idea->access('view', $no_perm, TRUE);
    $this->assertTrue($revoked_view->isForbidden());
    $this->assertNotContains('user', $revoked_view->getCacheContexts());
    $no_perm_other_view = $pub_open->access('view', $no_perm, TRUE);
    $this->assertTrue($no_perm_other_view->isForbidden());
    $this->assertNotContains('user', $no_perm_other_view->getCacheContexts());

    // Moderator with administer ideas.
    $this->assertTrue($pub_open->access('view', $moderator));
    $this->assertTrue($unpub_own->access('view', $moderator));
    $this->assertTrue($unpub_own->access('view label', $moderator));
    $this->assertTrue($pub_open->access('update', $moderator));
    $this->assertTrue($pub_planned->access('update', $moderator));
    $this->assertTrue($pub_done->access('update', $moderator));
    $this->assertTrue($pub_declined->access('update', $moderator));
    $this->assertTrue($unpub_own->access('update', $moderator));
    $this->assertTrue($pub_open->access('merge', $moderator));
    $this->assertTrue($merged_to_pub->access('update', $moderator, TRUE)->isForbidden());
    $this->assertTrue($merged_to_pub->access('merge', $moderator, TRUE)->isForbidden());
    $this->assertTrue($pub_open->access('delete', $moderator, TRUE)->isForbidden());

    // Even administrator role and uid 1 cannot delete or update/merge merged.
    $this->assertTrue($pub_open->access('delete', $admin, TRUE)->isForbidden());
    $this->assertTrue($pub_open->access('delete', $root, TRUE)->isForbidden());
    $this->assertTrue($merged_to_pub->access('update', $admin, TRUE)->isForbidden());
    $this->assertTrue($merged_to_pub->access('merge', $admin, TRUE)->isForbidden());

    // Merged idea pointing to unpublished target: hidden from non-moderators.
    $this->assertTrue($merged_to_unpub->access('view', $moderator));
    $merged_view_viewer = $merged_to_unpub->access('view', $viewer, TRUE);
    $this->assertTrue($merged_view_viewer->isForbidden());
    $this->assertContains('idea:' . $unpub_own->id(), $merged_view_viewer->getCacheTags());
    $this->assertTrue($merged_to_unpub->access('view label', $viewer, TRUE)->isForbidden());
    $this->assertTrue($merged_to_unpub->access('view', $author, TRUE)->isForbidden());
    $this->assertTrue($merged_two_hop->access('view', $viewer, TRUE)->isForbidden());
    $this->assertTrue($merged_two_hop->access('view label', $viewer, TRUE)->isForbidden());

    // Self-cycle, 2-node cycle, and dangling merge target must deny safely.
    $self_cycle = Idea::create([
      'title' => 'Self cycle',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
    ]);
    $self_cycle->save();
    $self_cycle->setMergedInto((int) $self_cycle->id())->save();
    $this->assertTrue($self_cycle->access('view', $viewer, TRUE)->isForbidden());

    $cycle_a = Idea::create([
      'title' => 'Cycle A',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
    ]);
    $cycle_a->save();
    $cycle_b = Idea::create([
      'title' => 'Cycle B',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'merged_into' => $cycle_a->id(),
    ]);
    $cycle_b->save();
    $cycle_a->setMergedInto((int) $cycle_b->id())->save();
    $this->assertTrue($cycle_a->access('view', $viewer, TRUE)->isForbidden());

    $dangling = Idea::create([
      'title' => 'Dangling target',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'merged_into' => 999999,
    ]);
    $dangling->save();
    $this->assertTrue($dangling->access('view', $viewer, TRUE)->isForbidden());
    $this->assertTrue($dangling->access('view', $moderator));

    // Create access.
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('idea');
    $this->assertTrue($handler->createAccess(NULL, $author));
    $this->assertTrue($handler->createAccess(NULL, $moderator));
    $this->assertFalse($handler->createAccess(NULL, $viewer));
    $this->assertFalse($handler->createAccess(NULL, $no_perm));
  }

  /**
   * Tests field-level access locks for authors, moderators, and admins.
   */
  public function testFieldAccessLocks(): void {
    $root = User::create(['name' => 'root_fields', 'status' => 1]);
    $root->save();

    $author = $this->createUserWithPermissions('author_fields', ['create ideas']);
    $moderator = $this->createUserWithPermissions('mod_fields', ['administer ideas']);
    $admin_role = Role::create([
      'id' => 'administrator_fields',
      'label' => 'Administrator',
      'is_admin' => TRUE,
    ]);
    $admin_role->save();
    $admin = User::create([
      'name' => 'admin_fields',
      'status' => 1,
      'roles' => ['administrator_fields'],
    ]);
    $admin->save();

    $idea = Idea::create([
      'title' => 'Field access test',
      'description' => 'Desc',
      'uid' => $author->id(),
    ]);
    $idea->save();

    // Author: allowed to edit title/description; forbidden on status/published
    // and system fields; forbidden on viewing merged_into.
    $this->assertTrue($idea->get('title')->access('edit', $author));
    $this->assertTrue($idea->get('description')->access('edit', $author));
    $this->assertTrue($idea->get('status')->access('edit', $author, TRUE)->isForbidden());
    $this->assertTrue($idea->get('published')->access('edit', $author, TRUE)->isForbidden());
    $this->assertTrue($idea->get('merged_into')->access('view', $author, TRUE)->isForbidden());
    $this->assertTrue($idea->get('vote_count')->access('view', $author));

    foreach (['vote_count', 'merged_into', 'uid', 'created', 'changed'] as $locked_field) {
      $this->assertTrue(
        $idea->get($locked_field)->access('edit', $author, TRUE)->isForbidden(),
        "Author must be forbidden from editing '$locked_field'."
      );
      $this->assertTrue(
        $idea->get($locked_field)->access('edit', $moderator, TRUE)->isForbidden(),
        "Moderator must be forbidden from editing '$locked_field'."
      );
      $this->assertTrue(
        $idea->get($locked_field)->access('edit', $admin, TRUE)->isForbidden(),
        "Administrator must be forbidden from editing '$locked_field'."
      );
    }

    // Moderator: allowed to edit status/published and view merged_into.
    $this->assertTrue($idea->get('status')->access('edit', $moderator));
    $this->assertTrue($idea->get('published')->access('edit', $moderator));
    $this->assertTrue($idea->get('merged_into')->access('view', $moderator));
  }

  /**
   * Tests query_idea_access_alter and hook_jsonapi_idea_filter_access.
   */
  public function testQueryAccessAlterAndJsonApiFilterAccess(): void {
    $root = User::create(['name' => 'root_query', 'status' => 1]);
    $root->save();

    $viewer = $this->createUserWithPermissions('viewer_q', ['view ideas']);
    $author = $this->createUserWithPermissions('author_q', ['create ideas']);
    $other = $this->createUserWithPermissions('other_q', ['create ideas']);
    $moderator = $this->createUserWithPermissions('mod_q', ['administer ideas']);
    $no_perm = $this->createUserWithPermissions('noperm_q', []);

    $pub_author = Idea::create([
      'title' => 'Pub author',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
    ]);
    $pub_author->save();

    $unpub_author = Idea::create([
      'title' => 'Unpub author',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => FALSE,
    ]);
    $unpub_author->save();

    $pub_other = Idea::create([
      'title' => 'Pub other',
      'description' => 'Desc',
      'uid' => $other->id(),
      'published' => TRUE,
    ]);
    $pub_other->save();

    $unpub_other = Idea::create([
      'title' => 'Unpub other',
      'description' => 'Desc',
      'uid' => $other->id(),
      'published' => FALSE,
    ]);
    $unpub_other->save();

    $merged_to_pub = Idea::create([
      'title' => 'Merged to pub',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'merged_into' => $pub_other->id(),
    ]);
    $merged_to_pub->save();

    $merged_to_unpub = Idea::create([
      'title' => 'Merged to unpub',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'merged_into' => $unpub_other->id(),
    ]);
    $merged_to_unpub->save();

    $merged_dangling = Idea::create([
      'title' => 'Merged dangling',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'merged_into' => 999999,
    ]);
    $merged_dangling->save();

    // Unflattened 2-hop chain: A -> B (published) -> C (unpublished).
    $merged_two_hop_unpub = Idea::create([
      'title' => 'Two-hop merged to unpub',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'merged_into' => $merged_to_unpub->id(),
    ]);
    $merged_two_hop_unpub->save();

    // Published 2-node cycle: cycle_a -> cycle_b -> cycle_a.
    $cycle_a = Idea::create([
      'title' => 'Query cycle A',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
    ]);
    $cycle_a->save();
    $cycle_b = Idea::create([
      'title' => 'Query cycle B',
      'description' => 'Desc',
      'uid' => $author->id(),
      'published' => TRUE,
      'merged_into' => $cycle_a->id(),
    ]);
    $cycle_b->save();
    $cycle_a->setMergedInto((int) $cycle_b->id())->save();

    $storage = $this->container->get('entity_type.manager')->getStorage('idea');
    $run_query = static function (User $account, string $conjunction = 'AND') use ($storage): array {
      $query = $storage->getQuery($conjunction)
        ->accessCheck(TRUE)
        ->addMetaData('account', $account);
      if ($conjunction === 'OR') {
        $query->condition('status', IdeaInterface::STATUS_OPEN)
          ->condition('status', IdeaInterface::STATUS_PLANNED);
      }
      $ids = array_map('intval', array_values($query->execute()));
      sort($ids);
      return $ids;
    };

    $expected_viewer = [(int) $pub_author->id(), (int) $pub_other->id(), (int) $merged_to_pub->id()];
    sort($expected_viewer);
    $this->assertSame($expected_viewer, $run_query($viewer));
    $this->assertSame($expected_viewer, $run_query($viewer, 'OR'));

    $expected_author = [(int) $pub_author->id(), (int) $merged_to_pub->id()];
    sort($expected_author);
    $this->assertSame($expected_author, $run_query($author));
    $this->assertSame($expected_author, $run_query($author, 'OR'));

    $this->assertSame([], $run_query($no_perm));
    $this->assertSame([], $run_query($no_perm, 'OR'));

    $expected_all = [
      (int) $pub_author->id(),
      (int) $unpub_author->id(),
      (int) $pub_other->id(),
      (int) $unpub_other->id(),
      (int) $merged_to_pub->id(),
      (int) $merged_to_unpub->id(),
      (int) $merged_dangling->id(),
      (int) $merged_two_hop_unpub->id(),
      (int) $cycle_a->id(),
      (int) $cycle_b->id(),
    ];
    sort($expected_all);
    $this->assertSame($expected_all, $run_query($moderator));

    // Verify Idea entity list_cache_contexts and IdeaListAccessCacheContext.
    $entity_type = $this->container->get('entity_type.manager')->getDefinition('idea');
    $this->assertSame(['user.idea_list_access'], $entity_type->getListCacheContexts());

    $switcher = $this->container->get('account_switcher');
    $cache_context = $this->container->get('cache_context.user.idea_list_access');

    $switcher->switchTo($moderator);
    $this->assertSame('all', $cache_context->getContext());
    $switcher->switchBack();

    $switcher->switchTo($viewer);
    $this->assertSame('published', $cache_context->getContext());
    $switcher->switchBack();

    $switcher->switchTo($author);
    $this->assertSame('own:' . $author->id(), $cache_context->getContext());
    $switcher->switchBack();

    $switcher->switchTo($no_perm);
    $this->assertSame('none', $cache_context->getContext());
    $switcher->switchBack();

    $anon = User::getAnonymousUser();
    $switcher->switchTo($anon);
    $this->assertSame('none', $cache_context->getContext());
    $switcher->switchBack();

    // Verify render-context bubbling from queryIdeaAccessAlter() for both
    // create-only authors and moderators.
    $renderer = $this->container->get('renderer');
    foreach ([$author, $moderator] as $account) {
      $switcher->switchTo($account);
      $render_context = new RenderContext();
      $renderer->executeInRenderContext($render_context, static function () use ($storage): array {
        return $storage->getQuery()->accessCheck(TRUE)->execute();
      });
      $switcher->switchBack();
      $this->assertFalse($render_context->isEmpty());
      $this->assertContains('user.idea_list_access', $render_context->pop()->getCacheContexts());
    }

    // Verify hook_jsonapi_idea_filter_access results.
    $module_handler = $this->container->get('module_handler');

    $viewer_filter = $module_handler->invoke('ideas', 'jsonapi_idea_filter_access', [$entity_type, $viewer]);
    $this->assertFalse($viewer_filter[JsonApiFilter::AMONG_ALL]->isAllowed());
    $this->assertTrue($viewer_filter[JsonApiFilter::AMONG_PUBLISHED]->isAllowed());
    $this->assertTrue($viewer_filter[JsonApiFilter::AMONG_OWN]->isForbidden());

    $author_filter = $module_handler->invoke('ideas', 'jsonapi_idea_filter_access', [$entity_type, $author]);
    $this->assertFalse($author_filter[JsonApiFilter::AMONG_ALL]->isAllowed());
    $this->assertFalse($author_filter[JsonApiFilter::AMONG_PUBLISHED]->isAllowed());
    $this->assertTrue($author_filter[JsonApiFilter::AMONG_OWN]->isForbidden());

    $mod_filter = $module_handler->invoke('ideas', 'jsonapi_idea_filter_access', [$entity_type, $moderator]);
    $this->assertTrue($mod_filter[JsonApiFilter::AMONG_ALL]->isAllowed());
    $this->assertTrue($mod_filter[JsonApiFilter::AMONG_OWN]->isForbidden());
  }

  /**
   * Creates a user with a dedicated role carrying the given permissions.
   *
   * @param string $name
   *   The username and role suffix.
   * @param string[] $permissions
   *   Permissions to grant.
   *
   * @return \Drupal\user\Entity\User
   *   The saved user account.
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
