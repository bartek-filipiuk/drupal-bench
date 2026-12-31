<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVoting;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\AccountCancellation;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what happens to ideas and votes when an account is cancelled.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaAccountTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'options', 'ideas'];

  /**
   * The account that is cancelled.
   */
  protected UserInterface $leaver;

  /**
   * Somebody who stays.
   */
  protected UserInterface $stayer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('idea');
    $this->installSchema('ideas', ['idea_vote']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user']);
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    $this->leaver = $this->createUser();
    $this->stayer = $this->createUser();
  }

  /**
   * Creates an idea and returns its id.
   */
  protected function createIdea(UserInterface $owner): int {
    $idea = Idea::create(['title' => 'An idea', 'description' => 'Some text', 'uid' => $owner->id()]);
    $idea->save();
    return (int) $idea->id();
  }

  /**
   * Counts the stored votes of an account.
   */
  protected function countVotesOf(UserInterface $account): int {
    return (int) $this->container->get('database')
      ->query('SELECT COUNT(*) FROM {idea_vote} WHERE [uid] = :uid', [':uid' => $account->id()])
      ->fetchField();
  }

  /**
   * The ways to cancel an account.
   *
   * @return array<string, array{string, bool, bool, bool}>
   *   The method, whether the votes stay, whether the own idea stays, and
   *   whether it stays published.
   */
  public static function cancelMethods(): array {
    return [
      'block' => ['user_cancel_block', TRUE, TRUE, TRUE],
      'block and unpublish' => ['user_cancel_block_unpublish', TRUE, TRUE, FALSE],
      'reassign' => ['user_cancel_reassign', FALSE, TRUE, TRUE],
      'delete' => ['user_cancel_delete', FALSE, FALSE, FALSE],
    ];
  }

  /**
   * Ideas follow the cancel method, votes go away with the account.
   */
  #[DataProvider('cancelMethods')]
  public function testCancel(string $method, bool $votes_stay, bool $idea_stays, bool $published): void {
    $own = $this->createIdea($this->leaver);
    $other = $this->createIdea($this->stayer);
    $closed = $this->createIdea($this->stayer);
    $voting = $this->container->get(IdeaVoting::class);
    foreach ([$own, $other, $closed] as $id) {
      $this->assertTrue($voting->vote($id, (int) $this->leaver->id()));
      $this->assertTrue($voting->vote($id, (int) $this->stayer->id()));
    }
    // The number of a closed idea is the number of existing votes too.
    Idea::load($closed)?->set('status', 'done')->save();

    $this->container->get(AccountCancellation::class)->cancel([], (int) $this->leaver->id(), $method);
    $batch = &batch_get();
    $batch['progressive'] = FALSE;
    batch_process();

    $this->assertSame($votes_stay ? ($idea_stays ? 3 : 2) : 0, $this->countVotesOf($this->leaver));
    $votes = $votes_stay ? 2 : 1;
    foreach ([$other, $closed] as $id) {
      $idea = Idea::load($id);
      $this->assertEquals($votes, $idea?->get('votes')->value);
      $this->assertTrue($idea->isPublished());
      $this->assertEquals($this->stayer->id(), $idea->getOwnerId());
    }

    $idea = Idea::load($own);
    $this->assertSame($idea_stays, $idea !== NULL);
    if ($idea) {
      $this->assertEquals($votes, $idea->get('votes')->value);
      $this->assertSame($published, $idea->isPublished());
      $this->assertEquals($method === 'user_cancel_reassign' ? 0 : $this->leaver->id(), $idea->getOwnerId());
    }
    $this->assertSame($idea_stays ? 3 : 2, $this->countVotesOf($this->stayer));
  }

  /**
   * An account with more votes than one chunk leaves none behind.
   */
  public function testManyVotes(): void {
    $database = $this->container->get('database');
    $columns = ['uuid', 'title', 'status', 'published', 'votes', 'uid', 'created', 'changed'];
    $ideas = $database->insert('idea')->fields($columns);
    $votes = $database->insert('idea_vote')->fields(['idea_id', 'uid']);
    for ($id = 1; $id <= 1200; $id++) {
      $ideas->values(["uuid-$id", "Idea $id", 'open', 1, 2, $this->stayer->id(), 1, 1]);
      $votes->values([$id, $this->leaver->id()])->values([$id, $this->stayer->id()]);
    }
    $ideas->execute();
    $votes->execute();

    $this->leaver->delete();
    $this->assertSame(0, $this->countVotesOf($this->leaver));
    $this->assertSame(1200, $this->countVotesOf($this->stayer));
    $this->assertEquals([1 => 1200], $database->query('SELECT [votes], COUNT(*) FROM {idea} GROUP BY [votes]')->fetchAllKeyed());
  }

}
