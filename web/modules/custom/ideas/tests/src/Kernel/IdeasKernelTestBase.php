<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaInterface;
use Drupal\ideas\IdeaMerger;
use Drupal\ideas\IdeaVotes;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\HttpKernelUiHelperTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;

/**
 * Base class for the tests of the Ideas module.
 */
abstract class IdeasKernelTestBase extends KernelTestBase {

  use HttpKernelUiHelperTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'options', 'ideas'];

  /**
   * The author of the ideas, who may also vote.
   */
  protected UserInterface $author;

  /**
   * Somebody else who may view, create and vote.
   */
  protected UserInterface $member;

  /**
   * A moderator.
   */
  protected UserInterface $moderator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('idea');
    $this->installSchema('ideas', ['idea_vote']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user']);

    // The first user has all permissions.
    $this->createUser();
    Role::load('anonymous')->grantPermission('view ideas')->save();
    $permissions = ['view ideas', 'create ideas', 'vote on ideas'];
    $this->author = $this->createUser($permissions, 'author');
    $this->member = $this->createUser($permissions, 'member');
    $this->moderator = $this->createUser(['administer ideas'], 'moderator');
    $this->setCurrentUser($this->createUser());
  }

  /**
   * Creates an idea.
   */
  protected function createIdea(string $title, array $values = []): IdeaInterface {
    $idea = Idea::create($values + [
      'title' => $title,
      'description' => 'About ' . $title,
      'uid' => $this->author->id(),
    ]);
    $idea->save();
    return $idea;
  }

  /**
   * Gives votes to an idea.
   */
  protected function vote(IdeaInterface $idea, UserInterface ...$voters): void {
    foreach ($voters as $voter) {
      $this->assertTrue($this->votes()->add((int) $idea->id(), (int) $voter->id()));
    }
  }

  /**
   * Merges ideas.
   */
  protected function merge(IdeaInterface $source, IdeaInterface $target): bool {
    return $this->container->get(IdeaMerger::class)->merge((int) $source->id(), (int) $target->id());
  }

  /**
   * Returns the votes service.
   */
  protected function votes(): IdeaVotes {
    return $this->container->get(IdeaVotes::class);
  }

  /**
   * Loads an idea again.
   */
  protected function reload(IdeaInterface $idea): ?IdeaInterface {
    return $this->container->get('entity_type.manager')->getStorage('idea')->loadUnchanged($idea->id());
  }

  /**
   * Asserts the number of votes that the current page shows for an idea.
   */
  protected function assertVotesShown(int $expected, IdeaInterface $idea): void {
    $element = $this->assertSession()->elementExists('css', '[data-idea-votes="' . $idea->id() . '"]');
    $this->assertSame((string) $expected, $element->getText());
  }

  /**
   * Requests a page as somebody and asserts the status code.
   */
  protected function visitAs(?UserInterface $account, string $path, int $status_code = 200): void {
    $this->setCurrentUser($account ?? new AnonymousUserSession());
    $this->resetStaticCaches();
    $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals($status_code);
  }

  /**
   * Fills in the form on the current page and presses a button.
   *
   * In kernel tests the action of a form is not the page it is on, because
   * there is another main request. So this does not use the button itself.
   */
  protected function submitForm(array $values, string $button): void {
    $client = $this->getSession()->getDriver()->getClient();
    $form = $client->getCrawler()->selectButton($button)->form();
    foreach ($values as $label => $value) {
      $field = $form[$this->assertSession()->fieldExists($label)->getAttribute('name')];
      $value === FALSE ? $field->untick() : $field->setValue((string) $value);
    }
    $this->resetStaticCaches();
    $client->request('POST', $this->getUrl(), $form->getPhpValues());
  }

  /**
   * Forgets what is only remembered during one request.
   */
  protected function resetStaticCaches(): void {
    $this->container->get('entity_type.manager')->getAccessControlHandler('idea')->resetCache();
    $this->container->get('entity.memory_cache')->deleteAll();
    (new FormState())->clearErrors();
  }

  /**
   * Returns the titles on the current page of the board, in order.
   */
  protected function getBoardTitles(): array {
    $links = $this->getSession()->getPage()->findAll('css', 'table tbody tr td:first-child a');
    return array_map(static fn ($link): string => $link->getText(), $links);
  }

}
