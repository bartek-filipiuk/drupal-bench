<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVoting;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a person has one vote and that the number is always exact.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaVotingTest extends KernelTestBase {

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
   * User ids of two people.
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
    // The row of anonymous visitors exists on every site.
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    $this->people = [(int) $this->createUser()->id(), (int) $this->createUser()->id()];
  }

  /**
   * Creates an idea and returns its id.
   *
   * @param array<string, mixed> $values
   *   Field values that differ from the defaults.
   */
  protected function createIdea(array $values = []): int {
    $idea = Idea::create($values + ['title' => 'An idea', 'description' => 'Some text', 'uid' => 0]);
    $idea->save();
    return (int) $idea->id();
  }

  /**
   * Asserts who has voted, and that the idea shows as many votes.
   *
   * The idea is loaded without a cache reset: the service has to do that.
   *
   * @param int $idea_id
   *   The idea.
   * @param int[] $voters
   *   The expected user ids.
   * @param string $message
   *   What to show when it fails.
   */
  protected function assertVoters(int $idea_id, array $voters, string $message = ''): void {
    $rows = $this->container->get('database')
      ->query('SELECT [uid] FROM {idea_vote} WHERE [idea_id] = :id ORDER BY [uid]', [':id' => $idea_id])
      ->fetchCol();
    $this->assertEquals($voters, $rows, $message);
    $this->assertEquals(count($voters), Idea::load($idea_id)?->get('votes')->value, $message);
  }

  /**
   * One person has one vote per idea, however often the button is pressed.
   */
  public function testOneVotePerPerson(): void {
    [$ann, $bob] = $this->people;
    $idea = $this->createIdea();
    $other = $this->createIdea(['status' => 'planned']);
    $this->assertVoters($idea, []);

    $this->assertFalse($this->voting->hasVoted($idea, $ann));
    $this->assertTrue($this->voting->vote($idea, $ann));
    $this->assertTrue($this->voting->hasVoted($idea, $ann));
    $this->assertFalse($this->voting->hasVoted($idea, $bob));
    $this->assertFalse($this->voting->hasVoted($other, $ann));
    $this->assertVoters($idea, [$ann]);

    $this->assertTrue($this->voting->vote($idea, $ann), 'A repeated vote is no error.');
    $this->assertVoters($idea, [$ann]);

    $this->assertTrue($this->voting->vote($idea, $bob));
    $this->assertTrue($this->voting->vote($other, $bob));
    $this->assertVoters($idea, [$ann, $bob]);
    $this->assertVoters($other, [$bob]);

    $this->assertTrue($this->voting->unvote($idea, $bob));
    $this->assertTrue($this->voting->unvote($idea, $bob), 'Taking back twice is no error.');
    $this->assertFalse($this->voting->hasVoted($idea, $bob));
    $this->assertVoters($idea, [$ann]);
    $this->assertVoters($other, [$bob]);
  }

  /**
   * When voting is closed, votes are neither given nor taken back.
   */
  public function testClosed(): void {
    [$ann, $bob] = $this->people;
    $target = $this->createIdea();
    $closed = [
      'done' => ['status' => 'done'],
      'declined' => ['status' => 'declined'],
      'hidden' => ['published' => 0],
      'merged' => ['merged_into' => $target],
    ];
    foreach ($closed as $state => $values) {
      $id = $this->createIdea();
      $this->voting->vote($id, $ann);
      // Not through the entity API, so that a loaded copy still says open. The
      // same happens when another request closes the idea.
      $this->assertSame('open', Idea::load($id)?->get('status')->value);
      $this->container->get('database')->update('idea')
        ->fields($values)
        ->condition('id', $id)->execute();
      $this->assertFalse($this->voting->vote($id, $bob), $state);
      $this->assertFalse($this->voting->unvote($id, $ann), $state);
      $this->assertVoters($id, [$ann], $state);
    }
  }

  /**
   * Votes need an existing idea and an existing account.
   */
  public function testMissingIdeaOrAccount(): void {
    [$ann, $bob] = $this->people;
    $idea = $this->createIdea();
    $this->assertFalse($this->voting->vote(999, $ann));
    $this->assertFalse($this->voting->unvote(999, $ann));
    $this->assertFalse($this->voting->vote($idea, 0), 'anonymous');
    User::load($bob)?->delete();
    $this->assertFalse($this->voting->vote($idea, $bob), 'deleted account');
    $this->assertVoters($idea, []);
    $this->assertEquals(0, $this->container->get('database')->query('SELECT COUNT(*) FROM {idea_vote}')->fetchField());
  }

  /**
   * A deleted idea takes its votes with it, and only those.
   */
  public function testDeletedIdea(): void {
    [$ann] = $this->people;
    $idea = $this->createIdea();
    $other = $this->createIdea();
    $this->voting->vote($idea, $ann);
    $this->voting->vote($other, $ann);
    Idea::load($idea)?->delete();
    $this->assertFalse($this->voting->hasVoted($idea, $ann));
    $this->assertVoters($other, [$ann]);
  }

}
