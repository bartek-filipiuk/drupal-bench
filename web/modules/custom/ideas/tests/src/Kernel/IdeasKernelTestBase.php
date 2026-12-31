<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Url;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaStatus;
use Drupal\ideas\IdeaVotes;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\HttpKernelUiHelperTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Base class for the tests of the Ideas module.
 *
 * These are kernel tests, also those of the pages, so that they run without a
 * web server.
 */
abstract class IdeasKernelTestBase extends KernelTestBase {

  use HttpKernelUiHelperTrait {
    drupalGet as traitDrupalGet;
  }
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'dynamic_page_cache',
    'ideas',
  ];

  /**
   * A user who can view, create and vote.
   */
  protected UserInterface $author;

  /**
   * Another user with the same permissions.
   */
  protected UserInterface $member;

  /**
   * A user with 'administer ideas' only.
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
    $this->config('user.role.anonymous')->set('permissions', ['view ideas'])->save();

    // User 1 is special in other sites, do not use it by accident.
    $this->createUser();
    $permissions = ['view ideas', 'create ideas', 'vote on ideas'];
    $this->author = $this->createUser($permissions);
    $this->member = $this->createUser($permissions);
    $this->moderator = $this->createUser(['administer ideas']);
  }

  /**
   * Creates an idea.
   */
  protected function createIdea(string $title, array $values = []): Idea {
    $idea = Idea::create($values + [
      'title' => $title,
      'description' => "About $title",
      'uid' => $this->author->id(),
    ]);
    $idea->save();
    return $idea;
  }

  /**
   * Gives votes of new users to an idea.
   */
  protected function addVotes(Idea $idea, int $count): void {
    for ($i = 0; $i < $count; $i++) {
      $this->votes()->add($idea, $this->createUser());
    }
  }

  /**
   * Gets the votes service.
   */
  protected function votes(): IdeaVotes {
    return $this->container->get(IdeaVotes::class);
  }

  /**
   * Counts the votes of one idea.
   */
  protected function countVotes(Idea $idea): int {
    return $this->votes()->count([$idea->id()])[$idea->id()];
  }

  /**
   * Loads what is stored now.
   */
  protected function reload(Idea $idea): ?Idea {
    return $this->container->get('entity_type.manager')->getStorage('idea')->loadUnchanged($idea->id());
  }

  /**
   * Forgets what the services remember for the time of one request.
   *
   * All requests of a kernel test run in the same process.
   */
  protected function resetRequestState(): void {
    $this->container->get('entity_type.manager')->getAccessControlHandler('idea')->resetCache();
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->container->get('cache_tags.invalidator.checksum')->reset();
    // This is static, for all forms.
    (new FormState())->clearErrors();
  }

  /**
   * Makes a request the main one, like on a real site.
   *
   * The kernel test has a request of its own, and forms are sent to the address
   * of the main request.
   */
  protected function asMainRequest(\Closure $callback): mixed {
    $this->resetRequestState();
    $request_stack = $this->container->get('request_stack');
    $test_request = $request_stack->getMainRequest();
    $clear = function () use ($request_stack): void {
      // The kernel leaves every request there.
      while ($request_stack->pop()) {
        continue;
      }
    };
    $clear();
    // The callback can make a second request, by following a redirect.
    $listener = function () use ($clear): void {
      $clear();
      $this->resetRequestState();
    };
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(KernelEvents::TERMINATE, $listener);
    try {
      return $callback();
    }
    finally {
      $dispatcher->removeListener(KernelEvents::TERMINATE, $listener);
      $clear();
      $request_stack->push($test_request);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function drupalGet($path, array $options = [], array $headers = []): string {
    return $this->asMainRequest(fn () => $this->traitDrupalGet($path, $options, $headers));
  }

  /**
   * Asserts the answer for an address.
   */
  protected function assertStatus(int $expected, string $path): void {
    $this->drupalGet($path);
    $this->assertSame($expected, $this->getSession()->getStatusCode(), $path);
  }

  /**
   * Asserts the number of votes on the current page.
   */
  protected function assertVotesShown(Idea $idea, int $expected): void {
    $element = $this->assertSession()->elementExists('css', '[data-idea-votes="' . $idea->id() . '"]');
    $this->assertSame((string) $expected, trim($element->getHtml()));
  }

  /**
   * Asserts which vote button is on the current page.
   */
  protected function assertVoteButton(?string $expected): void {
    foreach (['Vote', 'Remove vote'] as $button) {
      $this->assertCount((int) ($button === $expected), $this->xpathButtons($button), $button);
    }
  }

  /**
   * Finds buttons by their exact text.
   */
  protected function xpathButtons(string $text): array {
    return $this->getNodeElementsByXpath('//input[@type="submit"][@value=:text]', [':text' => $text]);
  }

  /**
   * Presses a button by its exact text.
   */
  protected function press(string $text): void {
    $buttons = $this->xpathButtons($text);
    $this->assertCount(1, $buttons, $text);
    $this->asMainRequest(fn () => $buttons[0]->press());
  }

  /**
   * Asserts that the current page is the page of an idea.
   */
  protected function assertOnIdea(Idea $idea): void {
    $this->assertSame(200, $this->getSession()->getStatusCode());
    $this->assertSame($idea->toUrl()->toString(), parse_url($this->getUrl(), PHP_URL_PATH));
  }

  /**
   * Gets the titles on a page of the board.
   */
  protected function getBoard(array $query = []): array {
    $this->drupalGet(Url::fromRoute('entity.idea.collection', [], ['query' => $query]));
    $this->assertSame(200, $this->getSession()->getStatusCode());
    return array_map(
      fn ($link) => $link->getText(),
      $this->getSession()->getPage()->findAll('css', 'table tbody td:first-child a'),
    );
  }

  /**
   * Sets the status of an idea.
   */
  protected function setStatus(Idea $idea, IdeaStatus $status): void {
    $this->reload($idea)->set('status', $status->value)->save();
  }

}
