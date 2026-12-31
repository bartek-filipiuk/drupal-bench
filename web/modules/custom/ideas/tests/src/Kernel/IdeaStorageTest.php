<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\ideas\IdeaStorage;
use Drupal\ideas\Status;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests invariants below the form layer.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
final class IdeaStorageTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'ideas'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig('user');
    $this->installSchema('ideas', ['ideas', 'ideas_vote']);
  }

  /**
   * Checks that repeated writes cannot duplicate a vote or bypass moderation.
   */
  public function testStateChanges(): void {
    foreach (Role::loadMultiple() as $role) {
      $this->assertSame([], array_intersect($role->getPermissions(), [
        'view ideas', 'create ideas', 'vote on ideas', 'administer ideas',
      ]));
    }
    $author = $this->setUpCurrentUser([], ['view ideas', 'create ideas', 'vote on ideas']);
    $other = $this->createUser(['view ideas', 'create ideas']);
    $moderator = $this->createUser(['administer ideas']);
    $storage = $this->container->get(IdeaStorage::class);
    $id = $storage->create($author, 'Title', 'Text');

    $this->assertFalse($storage->edit($id, $other, 'Forged', 'Text'));
    $this->assertTrue($storage->edit($id, $author, 'Edited', 'Text', Status::Done, FALSE));
    $idea = $storage->load($id);
    $this->assertSame(Status::Open, $idea->status);
    $this->assertTrue($idea->published);
    $this->assertFalse($storage->setVote($id, $other, TRUE));
    $this->assertTrue($storage->setVote($id, $author, TRUE));
    $this->assertTrue($storage->setVote($id, $author, TRUE));
    $this->assertSame(1, $storage->countVotes($id));
    $this->assertTrue($storage->setVote($id, $author, FALSE));
    $this->assertTrue($storage->setVote($id, $author, FALSE));
    $this->assertSame(0, $storage->countVotes($id));

    $this->assertTrue($storage->setVote($id, $author, TRUE));
    foreach ([Status::Done, Status::Declined] as $status) {
      $this->assertTrue($storage->edit($id, $moderator, 'Closed', 'Text', $status));
      $this->assertFalse($storage->setVote($id, $author, FALSE));
      $this->assertFalse($storage->edit($id, $author, 'Reopened', 'Text'));
      $this->assertSame(1, $storage->countVotes($id));
    }
    $storage->edit($id, $moderator, 'Hidden', 'Text', Status::Open, FALSE);
    $this->assertFalse($storage->setVote($id, $author, FALSE));
    $this->assertFalse($storage->load($id)->canView($author));
    $this->assertFalse($storage->edit($id, $author, 'Reopened', 'Text'));
    $this->assertSame('Hidden', $storage->load($id)->title);
    $author->delete();
    $this->assertSame(0, $storage->countVotes($id));
  }

  /**
   * Tests stale merge attempts and the database uniqueness constraint.
   */
  public function testMergeGuards(): void {
    $user = $this->setUpCurrentUser([], ['view ideas', 'vote on ideas', 'administer ideas']);
    $storage = $this->container->get(IdeaStorage::class);
    $a = $storage->create($user, 'A', 'Text');
    $b = $storage->create($user, 'B', 'Text');
    $c = $storage->create($user, 'C', 'Text');
    $storage->setVote($a, $user, TRUE);
    $this->assertFalse($storage->merge($a, $a));
    $this->assertFalse($storage->merge($a, 999));
    $this->assertTrue($storage->merge($a, $b));
    $this->assertFalse($storage->merge($b, $a));
    $this->assertFalse($storage->merge($a, $c));
    $this->assertFalse($storage->merge($c, $a));
    $this->assertFalse($storage->setVote($a, $user, TRUE));
    $this->assertFalse($storage->edit($a, $user, 'Modified', 'Text'));
    $this->assertSame(0, $storage->countVotes($a));
    $this->assertSame(1, $storage->countVotes($b));
    $this->assertSame(0, $storage->countVotes($c));

    $this->expectException(IntegrityConstraintViolationException::class);
    $this->container->get('database')->insert('ideas_vote')
      ->fields(['idea_id' => $b, 'uid' => $user->id()])->execute();
  }

}
