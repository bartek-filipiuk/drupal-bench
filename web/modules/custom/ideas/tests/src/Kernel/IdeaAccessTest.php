<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaAccessControlHandler;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who can do what with ideas.
 */
#[CoversClass(IdeaAccessControlHandler::class)]
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaAccessTest extends IdeasKernelTestBase {

  /**
   * Tests the operations on an idea.
   */
  public function testOperations(): void {
    $author = $this->createUser(['view ideas', 'create ideas']);
    $voter = $this->createUser(['view ideas', 'vote on ideas']);
    $moderator = $this->createUser(['administer ideas']);
    $nobody = $this->createUser();
    $target = $this->createIdea();

    $new = ['uid' => $author->id()];
    $operations = ['view', 'update', 'vote', 'merge', 'delete'];
    $all_but_vote = ['view', 'update', 'merge', 'delete'];
    $cases = [
      'open' => [$new, ['view', 'update'], ['view', 'vote'], $all_but_vote],
      'planned' => [$new + ['status' => 'planned'], ['view'], ['view', 'vote'], $all_but_vote],
      'done' => [$new + ['status' => 'done'], ['view'], ['view'], $all_but_vote],
      'declined' => [$new + ['status' => 'declined'], ['view'], ['view'], $all_but_vote],
      'hidden' => [$new + ['published' => FALSE], [], [], $all_but_vote],
      'merged' => [
        $new + ['merged_into' => $target->id()],
        ['view'],
        ['view'],
        ['view', 'update', 'delete'],
      ],
    ];
    foreach ($cases as $name => [$values, $for_author, $for_voter, $for_moderator]) {
      $idea = $this->createIdea($values);
      $allowed = static fn ($account): array => array_values(array_filter($operations, static fn ($operation) => $idea->access($operation, $account)));
      $this->assertSame($for_author, $allowed($author), "$name, author");
      $this->assertSame($for_voter, $allowed($voter), "$name, voter");
      $this->assertSame($for_moderator, $allowed($moderator), "$name, moderator");
      $this->assertSame([], $allowed($nobody), "$name, no permissions");
    }
  }

  /**
   * Anonymous visitors are nobody in particular: no vote, no own ideas.
   */
  public function testAnonymous(): void {
    $permissions = ['view ideas', 'create ideas', 'vote on ideas'];
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermissions($permissions)->save();
    $anonymous = new AnonymousUserSession();
    $idea = $this->createIdea();
    $this->assertTrue($idea->access('view', $anonymous));
    $this->assertFalse($idea->access('update', $anonymous));
    $this->assertFalse($idea->access('vote', $anonymous));
  }

  /**
   * Tests who can create ideas and write which fields.
   */
  public function testCreateAndFields(): void {
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('idea');
    $author = $this->createUser(['create ideas']);
    $moderator = $this->createUser(['administer ideas']);
    $this->assertTrue($handler->createAccess(NULL, $author));
    $this->assertFalse($handler->createAccess(NULL, $this->createUser(['view ideas', 'vote on ideas'])));

    $idea = $this->createIdea(['uid' => $author->id()]);
    $editable = static fn ($account): array => array_keys(array_filter($idea->getFields(), static fn ($field) => $field->access('edit', $account)));
    $this->assertEqualsCanonicalizing(['title', 'description'], $editable($author));
    $this->assertEqualsCanonicalizing(['title', 'description', 'status', 'published'], $editable($moderator));
  }

  /**
   * Queries with an access check do not find hidden ideas.
   */
  public function testQuery(): void {
    $shown = $this->createIdea();
    $hidden = $this->createIdea(['published' => FALSE]);
    $find = function (array $permissions): array {
      $this->setCurrentUser($this->createUser($permissions));
      return array_values(Idea::loadMultiple(\Drupal::entityQuery('idea')->accessCheck(TRUE)->sort('id')->execute()));
    };
    $ids = static fn (array $ideas): array => array_map(static fn ($idea) => $idea->id(), $ideas);
    $this->assertSame([$shown->id()], $ids($find(['view ideas'])));
    $this->assertSame([$shown->id(), $hidden->id()], $ids($find(['administer ideas'])));
    $this->assertSame([], $ids($find([])));
  }

}
