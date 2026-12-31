<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\ideas\IdeaStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks the write rules independently of which buttons were displayed.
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
    $this->installSchema('ideas', ['ideas_idea', 'ideas_vote']);
    $this->installConfig('user');
  }

  /**
   * Checks repeated submissions and actions based on stale or forged forms.
   */
  public function testWriteRules(): void {
    $storage = $this->container->get(IdeaStorage::class);
    $author = $this->setUpCurrentUser([], ['create ideas', 'view ideas', 'vote on ideas']);
    $moderator = $this->createUser(['administer ideas']);
    $id = $storage->create((int) $author->id(), 'Title', 'Description');
    $this->assertTrue($storage->edit($id, $author, 'Updated', 'Details', 'done', FALSE));
    $idea = $storage->load($id);
    $this->assertSame('Updated', $idea->title);
    $this->assertSame('open', $idea->status);
    $this->assertTrue($idea->published);

    $this->assertFalse($storage->setVote($id, $moderator, TRUE));
    foreach ([TRUE, TRUE, FALSE, FALSE, TRUE] as $cast) {
      $this->assertTrue($storage->setVote($id, $author, $cast));
      $this->assertSame((int) $cast, $storage->countVotes($id));
    }
    foreach (['done', 'declined', 'open'] as $status) {
      $published = $status !== 'open';
      $this->assertTrue($storage->edit($id, $moderator, 'Locked', 'Details', $status, $published));
      $this->assertFalse($storage->setVote($id, $author, FALSE));
      $this->assertFalse($storage->edit($id, $author, 'Old', 'Text', NULL, TRUE));
      $this->assertSame(1, $storage->countVotes($id));
      $this->assertSame('Locked', $storage->load($id)->title);
    }
    $this->assertFalse($storage->edit($id, $moderator, 'Invalid', 'Details', 'bogus', TRUE));
    $this->assertFalse($storage->load($id)->published);
  }

  /**
   * Tests invalid and conflicting merges and votes in flight during deletion.
   */
  public function testMergeConflicts(): void {
    $storage = $this->container->get(IdeaStorage::class);
    $voter = $this->setUpCurrentUser([], ['view ideas', 'vote on ideas']);
    $uid = (int) $voter->id();
    $a = $storage->create($uid, 'A', 'Description');
    $b = $storage->create($uid, 'B', 'Description');
    $c = $storage->create($uid, 'C', 'Description');
    $this->assertTrue($storage->setVote($a, $voter, TRUE));
    $this->assertFalse($storage->merge($a, $a));
    $this->assertFalse($storage->merge($a, 999));
    $this->assertTrue($storage->merge($a, $b));
    $this->assertFalse($storage->merge($a, $c));
    $this->assertFalse($storage->merge($b, $a));
    $this->assertFalse($storage->merge($c, $a));
    $this->assertFalse($storage->setVote($a, $voter, TRUE));
    $this->assertSame(0, $storage->countVotes($a));
    $this->assertSame(1, $storage->countVotes($b));
    $this->assertSame(0, $storage->countVotes($c));

    $voter->delete();
    $this->assertSame(0, $storage->countVotes($b));
    $this->assertFalse($storage->setVote($b, $voter, TRUE));
  }

}
