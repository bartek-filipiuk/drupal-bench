<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaOperations;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks the write boundary independently of which buttons a form displays.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
final class IdeaOperationsTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'options', 'ideas'];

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
   * Repeated votes and stale writes cannot change a closed or merged idea.
   */
  public function testStaleWrites(): void {
    $this->setUpCurrentUser([], ['view ideas', 'create ideas', 'vote on ideas']);
    $operations = $this->container->get(IdeaOperations::class);
    $idea = Idea::create(['title' => 'First', 'description' => 'Original']);
    $idea->save();
    $target = Idea::create(['title' => 'Second', 'description' => 'Survivor']);
    $target->save();
    $id = (int) $idea->id();
    $other = (int) $target->id();
    $this->assertFalse($operations->merge($id, $other));
    $this->assertTrue($operations->setVote($id, TRUE));
    $this->assertTrue($operations->setVote($id, TRUE));
    $this->assertSame(1, $operations->countVotes($id));

    // An author cannot smuggle moderation fields into an edit.
    $submitted = clone $idea;
    $submitted->set('status', 'declined')->setUnpublished();
    $this->assertTrue($operations->update($submitted));
    $this->assertTrue(Idea::load($id)->isPublished());
    $this->assertSame('open', Idea::load($id)->get('status')->value);

    // Simulate a moderator closing the idea after the form was built.
    $idea->set('status', 'done')->save();
    $this->assertFalse($operations->setVote($id, FALSE));
    $this->assertFalse($operations->update($submitted));
    $this->assertSame(1, $operations->countVotes($id));

    $this->setUpCurrentUser([], ['administer ideas', 'vote on ideas']);
    $this->assertFalse($operations->merge($id, $id));
    $this->assertFalse($operations->merge($id, 999));
    $this->assertTrue($operations->merge($id, $other));
    $this->assertFalse($operations->merge($other, $id));
    $this->assertFalse($operations->update($submitted));
    $this->assertFalse($operations->setVote($id, TRUE));
    $this->assertSame(0, $operations->countVotes($id));
    $this->assertSame(1, $operations->countVotes($other));
    $target->delete();
    $this->assertSame(0, $operations->countVotes($other));
  }

  /**
   * Access-checked entity queries must not disclose hidden ideas.
   */
  public function testQueryAccess(): void {
    $this->setUpCurrentUser();
    $storage = $this->container->get('entity_type.manager')->getStorage('idea');
    $public = Idea::create(['title' => 'Public', 'description' => 'One']);
    $public->save();
    $private = Idea::create(['title' => 'Hidden', 'description' => 'Two', 'published' => FALSE]);
    $private->save();
    $this->assertEmpty($storage->getQuery()->accessCheck(TRUE)->execute());
    $this->setUpCurrentUser([], ['view ideas']);
    $this->assertFalse($private->access('view label'));
    $this->assertEquals([$public->id()], array_values($storage->getQuery()->accessCheck(TRUE)->execute()));
    $this->setUpCurrentUser([], ['administer ideas']);
    $this->assertCount(2, $storage->getQuery()->accessCheck(TRUE)->execute());
  }

}
