<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVoting;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a merge moves every vote once and always ends on the last target.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaMergeTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'options', 'ideas'];

  /**
   * The service under test.
   */
  protected IdeaVoting $voting;

  /**
   * User ids of three people.
   *
   * @var int[]
   */
  protected array $people;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('idea');
    $this->installSchema('ideas', ['idea_vote']);
    $this->installSchema('user', ['users_data']);
    $this->voting = $this->container->get(IdeaVoting::class);
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    for ($i = 0; $i < 3; $i++) {
      $this->people[] = (int) $this->createUser()->id();
    }
  }

  /**
   * Creates an idea with votes and returns its id.
   *
   * @param int[] $voters
   *   The user ids of the voters.
   * @param array<string, mixed> $values
   *   Field values to set after the votes.
   */
  protected function createIdea(array $voters = [], array $values = []): int {
    $idea = Idea::create(['title' => 'An idea', 'description' => 'Some text', 'uid' => 0]);
    $idea->save();
    $id = (int) $idea->id();
    foreach ($voters as $uid) {
      $this->assertTrue($this->voting->vote($id, $uid));
    }
    foreach ($values as $field => $value) {
      $idea->set($field, $value);
    }
    $idea->save();
    return $id;
  }

  /**
   * Asserts the voters, the shown number and the target of an idea.
   *
   * The idea is loaded without a cache reset: the service has to do that.
   *
   * @param int $id
   *   The idea.
   * @param int[] $voters
   *   The expected user ids.
   * @param int|null $merged_into
   *   The expected target.
   */
  protected function assertIdea(int $id, array $voters, ?int $merged_into = NULL): void {
    $rows = $this->container->get('database')
      ->query('SELECT [uid] FROM {idea_vote} WHERE [idea_id] = :id ORDER BY [uid]', [':id' => $id])
      ->fetchCol();
    $this->assertEquals($voters, $rows);
    $idea = Idea::load($id);
    $this->assertEquals(count($voters), $idea?->get('votes')->value);
    $this->assertEquals($merged_into, $idea->get('merged_into')->target_id);
  }

  /**
   * Asserts what an edit form can change.
   */
  protected function assertContent(int $id, string $title, string $description, string $status, bool $published): void {
    $idea = Idea::load($id);
    $this->assertInstanceOf(Idea::class, $idea);
    $this->assertSame($title, $idea->label());
    $this->assertSame($description, $idea->get('description')->value);
    $this->assertSame($status, $idea->get('status')->value);
    $this->assertSame($published, $idea->isPublished());
  }

  /**
   * Votes move, and who voted for both ideas counts once.
   */
  public function testVotesMove(): void {
    [$ann, $bob, $cid] = $this->people;
    $source = $this->createIdea([$ann, $bob]);
    $target = $this->createIdea([$bob, $cid]);
    $other = $this->createIdea([$ann]);

    $this->assertTrue($this->voting->merge($source, $target));
    $this->assertIdea($source, [], $target);
    $this->assertIdea($target, [$ann, $bob, $cid]);
    $this->assertIdea($other, [$ann]);

    // The moved vote is a vote like any other.
    $this->assertTrue($this->voting->unvote($target, $ann));
    $this->assertIdea($target, [$bob, $cid]);
    $this->assertFalse($this->voting->vote($source, $ann));
    $this->assertFalse($this->voting->unvote($source, $bob));
    $this->assertIdea($source, [], $target);
    $this->assertIdea($target, [$bob, $cid]);
  }

  /**
   * Status and visibility do not matter, and a merge does not change them.
   */
  public function testClosedAndHiddenIdeas(): void {
    [$ann, $bob] = $this->people;
    $source = $this->createIdea([$ann], ['status' => 'declined', 'published' => FALSE]);
    $target = $this->createIdea([$bob], ['status' => 'done', 'published' => FALSE]);
    $this->assertTrue($this->voting->merge($source, $target));
    $this->assertIdea($source, [], $target);
    $this->assertIdea($target, [$ann, $bob]);
    foreach ([$source => 'declined', $target => 'done'] as $id => $status) {
      $this->assertSame($status, Idea::load($id)?->get('status')->value);
      $this->assertFalse(Idea::load($id)->isPublished());
    }
  }

  /**
   * Ideas that were merged into the source follow it to the new target.
   */
  public function testChain(): void {
    [$ann, $bob, $cid] = $this->people;
    // The ids are not in the order of the merges.
    $last = $this->createIdea([$cid]);
    $first = $this->createIdea([$ann]);
    $middle = $this->createIdea([$ann, $bob]);
    $early = $this->createIdea([$bob]);

    $this->assertTrue($this->voting->merge($first, $middle));
    $this->assertTrue($this->voting->merge($early, $middle));
    $this->assertIdea($middle, [$ann, $bob]);
    $this->assertTrue($this->voting->merge($middle, $last));
    foreach ([$first, $middle, $early] as $id) {
      $this->assertIdea($id, [], $last);
    }
    $this->assertIdea($last, [$ann, $bob, $cid]);
  }

  /**
   * What cannot be merged stays as it is.
   */
  public function testRefused(): void {
    [$ann, $bob, $cid] = $this->people;
    $source = $this->createIdea([$ann]);
    $target = $this->createIdea([$bob]);
    $other = $this->createIdea([$cid]);
    $this->assertFalse($this->voting->merge($source, $source), 'itself');
    $this->assertFalse($this->voting->merge($source, 999), 'missing target');
    $this->assertFalse($this->voting->merge(999, $target), 'missing source');
    $this->assertIdea($source, [$ann]);

    $this->assertTrue($this->voting->merge($source, $target));
    $this->assertFalse($this->voting->merge($target, $source), 'the other way round');
    $this->assertFalse($this->voting->merge($source, $other), 'merged source');
    $this->assertFalse($this->voting->merge($source, $target), 'a second time');
    $this->assertFalse($this->voting->merge($other, $source), 'merged target');
    $this->assertIdea($source, [], $target);
    $this->assertIdea($target, [$ann, $bob]);
    $this->assertIdea($other, [$cid]);
  }

  /**
   * A copy from before the merge neither undoes it nor changes the merged idea.
   */
  public function testStaleCopy(): void {
    [$ann, $bob] = $this->people;
    $source = $this->createIdea([$ann]);
    $target = $this->createIdea([$bob]);
    $last = $this->createIdea();
    $storage = $this->container->get('entity_type.manager')->getStorage('idea');
    $copies = [];
    foreach ([$source, $target] as $id) {
      $copies[] = $storage->loadUnchanged($id);
    }
    $this->assertTrue($this->voting->merge($source, $target));
    // The second one still points to the first target when it is saved.
    $follower = $storage->loadUnchanged($source);
    foreach ($copies as $copy) {
      $this->assertInstanceOf(Idea::class, $copy);
      $copy->set('title', 'Other title')->set('description', 'Other text')->set('status', 'planned')->setUnpublished()->save();
    }
    $this->assertIdea($source, [], $target);
    $this->assertIdea($target, [$ann, $bob]);
    // Hiding is not lost: nobody could hide the merged idea afterwards.
    $this->assertContent($source, 'An idea', 'Some text', 'open', FALSE);
    $this->assertContent($target, 'Other title', 'Other text', 'planned', FALSE);

    $this->assertTrue($this->voting->merge($target, $last));
    $this->assertInstanceOf(Idea::class, $follower);
    // The author is not part of the edit: a cancelled account has to go.
    $follower->set('title', 'Other title')->setOwnerId($ann)->save();
    $this->assertIdea($source, [], $last);
    $this->assertContent($source, 'An idea', 'Some text', 'open', FALSE);
    $this->assertEquals($ann, Idea::load($source)?->getOwnerId());
    $this->assertContent($target, 'Other title', 'Other text', 'planned', FALSE);
  }

  /**
   * An edit that a merge overtakes is not reported as saved.
   */
  public function testFormOvertakenByMerge(): void {
    $manager = $this->container->get('entity_type.manager');
    $messenger = $this->container->get('messenger');
    $source = $this->createIdea();
    $target = $this->createIdea();
    // Each form is past its validation, and only the second one loses.
    foreach ([$target, $source] as $id) {
      $form = $manager->getFormObject('idea', 'default');
      $copy = $manager->getStorage('idea')->loadUnchanged($id);
      $this->assertInstanceOf(Idea::class, $copy);
      $form->setEntity($copy->set('title', 'New title'));
      if ($id === $source) {
        $this->assertTrue($this->voting->merge($source, $target));
      }
      $form->save([], new FormState());
      $this->assertSame([$id === $source ? 'warning' : 'status'], array_keys($messenger->deleteAll()));
    }
    $this->assertContent($source, 'An idea', 'Some text', 'open', TRUE);
    $this->assertContent($target, 'New title', 'Some text', 'open', TRUE);
  }

  /**
   * A moved vote goes away with its account.
   */
  public function testDeletedAccount(): void {
    [$ann, $bob, $cid] = $this->people;
    $source = $this->createIdea([$ann, $bob]);
    $target = $this->createIdea([$bob, $cid]);
    $this->voting->merge($source, $target);
    User::load($ann)?->delete();
    $this->assertIdea($target, [$bob, $cid]);
    User::load($bob)?->delete();
    $this->assertIdea($target, [$cid]);
    $this->assertIdea($source, [], $target);
  }

}
