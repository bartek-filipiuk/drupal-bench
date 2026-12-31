<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVotes;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Base class for the kernel tests of the Ideas module.
 */
abstract class IdeasKernelTestBase extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['field', 'ideas', 'options', 'system', 'user'];

  /**
   * The votes.
   */
  protected IdeaVotes $votes;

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
    // The first user may do everything, so none of the tests should use it.
    $this->createUser();
    $this->votes = $this->container->get(IdeaVotes::class);
  }

  /**
   * Creates an idea.
   */
  protected function createIdea(array $values = []): Idea {
    $idea = Idea::create($values + [
      'title' => 'Dark mode',
      'description' => 'For the night.',
      'uid' => 0,
    ]);
    $idea->save();
    return $idea;
  }

  /**
   * Loads the current state of an idea.
   */
  protected function reload(Idea $idea): ?Idea {
    return $this->container->get('entity_type.manager')->getStorage('idea')->loadUnchanged($idea->id());
  }

}
