<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandlerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Entity\Idea;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who may do what with an idea, and saving an idea from a stale copy.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'options'];

  /**
   * The accounts under test, keyed by a short name.
   *
   * @var array<string, \Drupal\Core\Session\AccountInterface>
   */
  protected array $actors;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['user']);
    // A real installation, so that the test sees what a deployment does.
    $this->container->get('module_installer')->install(['ideas']);
    $this->container = \Drupal::getContainer();
  }

  /**
   * Creates the accounts. User 1 is skipped, it passes every check.
   */
  protected function createActors(): void {
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    $this->createUser();
    // Anonymous visitors get more than they should: only an account may vote.
    Role::load('anonymous')->grantPermissions(['view ideas', 'vote on ideas'])->save();
    $this->actors = [
      'anonymous' => User::getAnonymousUser(),
      'viewer' => $this->createUser(['view ideas']),
      'author' => $this->createUser(['view ideas', 'create ideas', 'vote on ideas']),
      'member' => $this->createUser(['view ideas', 'create ideas', 'vote on ideas']),
      'blind' => $this->createUser(['create ideas', 'vote on ideas']),
      'moderator' => $this->createUser(['administer ideas']),
    ];
  }

  /**
   * Creates an idea of the author.
   *
   * @param array<string, mixed> $values
   *   Field values that differ from the defaults.
   */
  protected function createIdea(array $values = []): Idea {
    $idea = $this->storage()->create($values + [
      'title' => 'An idea',
      'description' => 'Some text',
      'uid' => isset($this->actors) ? $this->actors['author']->id() : 0,
    ]);
    assert($idea instanceof Idea);
    $idea->save();
    return $idea;
  }

  /**
   * Loads a copy of an idea that shares nothing with the other copies.
   */
  protected function loadCopy(Idea $idea): Idea {
    $copy = $this->storage()->loadUnchanged($idea->id());
    assert($copy instanceof Idea);
    return $copy;
  }

  /**
   * The storage of ideas.
   */
  protected function storage(): EntityStorageInterface {
    return $this->container->get('entity_type.manager')->getStorage('idea');
  }

  /**
   * The access handler of ideas.
   */
  protected function accessHandler(): EntityAccessControlHandlerInterface {
    return $this->container->get('entity_type.manager')->getAccessControlHandler('idea');
  }

  /**
   * The four permissions exist and no role gets one from the installation.
   */
  public function testPermissionsAfterInstall(): void {
    $ours = array_filter(
      $this->container->get('user.permissions')->getPermissions(),
      static fn (array $permission): bool => $permission['provider'] === 'ideas',
    );
    $names = ['administer ideas', 'create ideas', 'view ideas', 'vote on ideas'];
    $this->assertEqualsCanonicalizing($names, array_keys($ours));
    $this->assertTrue($ours['administer ideas']['restrict access']);

    $roles = Role::loadMultiple();
    $this->assertArrayHasKey('anonymous', $roles);
    $this->assertArrayHasKey('authenticated', $roles);
    foreach ($roles as $role) {
      $this->assertSame([], array_intersect($names, $role->getPermissions()), (string) $role->id());
    }
  }

  /**
   * Every operation, for every kind of person and state of an idea.
   */
  public function testOperations(): void {
    $this->createActors();
    $target = $this->createIdea();
    $ideas = [
      'open' => $target,
      'hidden' => $this->createIdea(['published' => FALSE]),
      'planned' => $this->createIdea(['status' => 'planned']),
      'done' => $this->createIdea(['status' => 'done']),
      'declined' => $this->createIdea(['status' => 'declined']),
      'merged' => $this->createIdea(['merged_into' => $target->id()]),
      'without an author' => $this->createIdea(['uid' => 0]),
      'of somebody who may not view' => $this->createIdea(['uid' => $this->actors['blind']->id()]),
    ];
    $open = [
      'anonymous' => ['view'],
      'viewer' => ['view'],
      'author' => ['view', 'vote'],
      'member' => ['view', 'vote'],
      'blind' => [],
      'moderator' => ['view', 'update', 'merge'],
    ];
    $closed = ['author' => ['view'], 'member' => ['view']] + $open;
    $expected = [
      'open' => ['author' => ['view', 'update', 'vote']] + $open,
      'hidden' => ['moderator' => $open['moderator']] + array_fill_keys(array_keys($open), []),
      'planned' => $open,
      'done' => $closed,
      'declined' => $closed,
      'merged' => ['moderator' => ['view']] + $closed,
      'without an author' => $open,
      'of somebody who may not view' => $open,
    ];
    foreach ($ideas as $state => $idea) {
      foreach ($this->actors as $name => $account) {
        $allowed = array_values(array_filter(
          ['view', 'update', 'delete', 'vote', 'merge', 'no such operation'],
          static fn (string $operation): bool => $idea->access($operation, $account),
        ));
        $this->assertSame($expected[$state][$name], $allowed, "$name, idea $state");
        $this->assertSame(in_array('view', $allowed, TRUE), $idea->access('view label', $account), "$name, label of idea $state");
      }
    }

    // A moderator who may vote too sees hidden ideas, but nobody votes on them.
    $voting_moderator = $this->createUser(['administer ideas', 'vote on ideas']);
    $this->assertTrue($ideas['open']->access('vote', $voting_moderator));
    $this->assertTrue($ideas['hidden']->access('view', $voting_moderator));
    $this->assertFalse($ideas['hidden']->access('vote', $voting_moderator));

    // Not even the account that passes every permission check deletes ideas.
    $this->assertFalse($target->access('delete', User::load(1)));

    foreach (['anonymous' => FALSE, 'viewer' => FALSE, 'author' => TRUE, 'blind' => TRUE, 'moderator' => FALSE] as $name => $may_create) {
      $this->assertSame($may_create, $this->accessHandler()->createAccess(NULL, $this->actors[$name]), "$name, create");
    }
  }

  /**
   * Access results carry what they depend on.
   */
  public function testAccessCacheability(): void {
    $this->createActors();
    $idea = $this->createIdea();
    $contexts = [
      'view' => ['user.permissions'],
      'update' => ['user', 'user.permissions'],
      'vote' => ['user.permissions', 'user.roles:authenticated'],
      'merge' => ['user.permissions'],
    ];
    foreach ($contexts as $operation => $expected) {
      $access = $idea->access($operation, $this->actors['viewer'], TRUE);
      $this->assertInstanceOf(AccessResult::class, $access);
      $this->assertEqualsCanonicalizing($expected, $access->getCacheContexts(), $operation);
      $this->assertContains('idea:' . $idea->id(), $access->getCacheTags(), $operation);
    }
  }

  /**
   * Only listed fields can be edited, and the author is not shown to others.
   */
  public function testFields(): void {
    $this->createActors();
    $existing = $this->createIdea();
    $new = $this->storage()->create();
    assert($new instanceof Idea);

    foreach ($this->actors as $name => $account) {
      $editable = $name === 'moderator' ? ['title', 'description', 'status', 'published'] : ['title', 'description'];
      $this->assertEqualsCanonicalizing($editable, $this->allowedFields($existing, 'edit', $account), "$name, existing idea");
      $this->assertEqualsCanonicalizing(['title', 'description'], $this->allowedFields($new, 'edit', $account), "$name, new idea");

      $all = array_keys($existing->getFieldDefinitions());
      $visible = in_array($name, ['moderator', 'author'], TRUE) ? $all : array_diff($all, ['uid']);
      $this->assertEqualsCanonicalizing($visible, $this->allowedFields($existing, 'view', $account), "$name, view");

      // Without an idea at hand, as for filters in JSON:API.
      $uid = $existing->getFieldDefinition('uid');
      $this->assertSame($name === 'moderator', $this->accessHandler()->fieldAccess('view', $uid, $account), "$name, filter by author");
    }

    // An idea without an author does not belong to anonymous visitors.
    $orphan = $this->createIdea(['uid' => 0]);
    $this->assertFalse($orphan->get('uid')->access('view', $this->actors['anonymous']));
  }

  /**
   * Lists the fields of an idea on which an account may do something.
   *
   * @return string[]
   *   Field names.
   */
  protected function allowedFields(Idea $idea, string $operation, AccountInterface $account): array {
    return array_values(array_filter(
      array_keys($idea->getFieldDefinitions()),
      static fn (string $name): bool => $idea->get($name)->access($operation, $account),
    ));
  }

  /**
   * Access-checked queries find what the person may see on a list.
   */
  public function testQueries(): void {
    $this->createActors();
    $public = $this->createIdea(['title' => 'Public'])->id();
    $hidden = $this->createIdea(['title' => 'Hidden', 'published' => FALSE])->id();
    $merged = $this->createIdea(['title' => 'Merged', 'merged_into' => $public])->id();

    foreach ($this->actors as $name => $account) {
      $this->setCurrentUser($account);
      $expected = match ($name) {
        'moderator' => [$public, $hidden, $merged],
        'blind' => [],
        default => [$public],
      };
      $query = fn (string $conjunction = 'AND') => $this->storage()->getQuery($conjunction)->accessCheck();
      $this->assertEqualsCanonicalizing($expected, array_values($query()->execute()), $name);
      $this->assertSame(count($expected), $query()->count()->execute(), "$name, count");
      $this->assertEqualsCanonicalizing($expected, array_values($query()->sort('merged_into.entity.title')->range(0, 10)->execute()), "$name, sorted by a joined idea");

      // The restriction is not one more alternative of an OR query.
      $any = $query('OR')->condition('title', 'Public')->condition('title', 'Hidden')->condition('title', 'Merged');
      $this->assertEqualsCanonicalizing($expected, array_values($any->execute()), "$name, OR");
    }

    // A tagged query without the idea table gives nothing away.
    $this->setCurrentUser($this->actors['viewer']);
    $query = $this->container->get('database')->select('users', 'u')->fields('u', ['uid'])->addTag('idea_access');
    $this->assertSame([], $query->execute()->fetchCol());
  }

  /**
   * A stale copy never undoes what another request saved meanwhile.
   */
  public function testStaleCopy(): void {
    $target = $this->createIdea();
    $idea = $this->createIdea();
    $stale = $this->loadCopy($idea);

    $this->loadCopy($idea)->setUnpublished()->set('status', 'done')->set('merged_into', $target->id())->save();
    $this->setVotes($idea, 7);
    $stale->set('title', 'New title')->save();
    // A merge meanwhile refuses the change of the copy too.
    $this->assertStored($idea, 'An idea', 'done', FALSE, $target->id(), 7);

    // The same copy is saved again after yet another change.
    $this->loadCopy($idea)->setPublished()->set('status', 'planned')->set('merged_into', NULL)->save();
    $stale->set('title', 'Newer title')->save();
    $this->assertStored($idea, 'Newer title', 'planned', TRUE, NULL, 7);

    // The copy that created the idea is no exception, nor is a clone, which is
    // what an entity form saves.
    $clone = clone $idea;
    $this->loadCopy($idea)->setUnpublished()->save();
    $idea->set('title', 'From the creator')->save();
    $this->assertStored($idea, 'From the creator', 'planned', FALSE, NULL, 7);
    $clone->set('title', 'From a clone')->save();
    $this->assertStored($idea, 'From a clone', 'planned', FALSE, NULL, 7);
  }

  /**
   * A change made on purpose is saved, but for the number of votes.
   */
  public function testIntendedChange(): void {
    $idea = $this->createIdea();
    $stale = $this->loadCopy($idea);
    $this->loadCopy($idea)->setUnpublished()->save();
    $this->setVotes($idea, 3);

    $stale->set('status', 'declined')->set('votes', 99)->save();
    $this->assertStored($idea, 'An idea', 'declined', FALSE, NULL, 3);
    $this->assertEquals(3, $stale->get('votes')->value);

    $stale->setPublished()->save();
    $this->assertStored($idea, 'An idea', 'declined', TRUE, NULL, 3);
  }

  /**
   * A stale copy brings back neither old texts nor the old author.
   */
  public function testStaleCopyKeepsTextsAndAuthor(): void {
    $author = $this->createUser();
    $idea = $this->createIdea(['uid' => $author->id()]);
    $stale = $this->loadCopy($idea);
    $other = $this->loadCopy($idea);

    // As when the account is cancelled and its content goes to nobody.
    $this->loadCopy($idea)->set('description', 'New text')->setOwnerId(0)->save();
    $stale->set('title', 'New title')->save();
    $stored = $this->loadCopy($idea);
    $this->assertSame('New title', $stored->label());
    $this->assertSame('New text', $stored->get('description')->value);
    $this->assertEquals(0, $stored->getOwnerId());

    $other->set('description', 'Newest text')->save();
    $stored = $this->loadCopy($idea);
    $this->assertSame('New title', $stored->label());
    $this->assertSame('Newest text', $stored->get('description')->value);
    $this->assertEquals(0, $stored->getOwnerId());
  }

  /**
   * The changed time only goes forward, or a stale form would be accepted.
   */
  public function testChangedTime(): void {
    $idea = $this->createIdea();
    $changed = fn (): ?int => $this->loadCopy($idea)->getChangedTime();
    $start = $changed();
    $stale = $this->loadCopy($idea);

    // Two changes in the same second can still be told apart.
    $this->loadCopy($idea)->set('title', 'Second')->save();
    $this->assertGreaterThan($start, $changed());

    // Another request, with a later clock, has saved before the stale copy.
    $later = $start + 100;
    $this->loadCopy($idea)->set('title', 'Third')->setChangedTime($later)->save();
    $this->assertSame($later, $changed());
    $stale->set('description', 'Late text')->save();
    $this->assertGreaterThan($later, $changed());
    $this->assertSame($changed(), $stale->getChangedTime());

    // Entity forms set the time of their request, which may be earlier too.
    $before = $changed();
    $this->loadCopy($idea)->set('title', 'Fourth')->setChangedTime($start)->save();
    $this->assertGreaterThan($before, $changed());

    // Saving without a change is not a change, whatever the copy says.
    $before = $changed();
    $this->loadCopy($idea)->save();
    $this->loadCopy($idea)->setChangedTime($start)->save();
    $this->assertSame($before, $changed());
  }

  /**
   * Changes the stored number of votes behind the back of the entity API.
   */
  protected function setVotes(Idea $idea, int $votes): void {
    $this->container->get('database')->update('idea')->fields(['votes' => $votes])->condition('id', $idea->id())->execute();
  }

  /**
   * Asserts what the database holds for an idea.
   */
  protected function assertStored(Idea $idea, string $title, string $status, bool $published, int|string|null $merged_into, int $votes): void {
    $stored = $this->loadCopy($idea);
    $this->assertSame($title, $stored->label());
    $this->assertSame($status, $stored->get('status')->value);
    $this->assertSame($published, $stored->isPublished());
    $this->assertEquals($merged_into, $stored->get('merged_into')->target_id);
    $this->assertEquals($votes, $stored->get('votes')->value);
  }

}
