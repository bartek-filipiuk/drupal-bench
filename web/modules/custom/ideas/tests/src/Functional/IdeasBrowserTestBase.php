<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVotes;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Base class for the browser tests of the Ideas module.
 */
abstract class IdeasBrowserTestBase extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ideas'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Somebody who writes ideas and votes.
   */
  protected UserInterface $user;

  /**
   * A moderator, without the permission to vote.
   */
  protected UserInterface $moderator;

  /**
   * The web server of this test, if it had to bring its own.
   */
  protected ?Process $server = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermissions(['view ideas'])->save();
    $this->user = $this->drupalCreateUser(['view ideas', 'create ideas', 'vote on ideas']);
    $this->moderator = $this->drupalCreateUser(['administer ideas']);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    parent::tearDown();
    $this->server?->stop();
  }

  /**
   * {@inheritdoc}
   *
   * Without SIMPLETEST_BASE_URL the test starts the web server of PHP, so that
   * the command in the README of the site is enough to run it.
   */
  protected function setupBaseUrl(): void {
    if (!getenv('SIMPLETEST_BASE_URL')) {
      // Let the system choose a free port.
      $socket = stream_socket_server('tcp://127.0.0.1:0');
      $address = stream_socket_get_name($socket, FALSE);
      fclose($socket);

      $php = (new PhpExecutableFinder())->find();
      $this->server = new Process([$php, '-q', '-S', $address, '.ht.router.php'], DRUPAL_ROOT, timeout: NULL);
      $this->server->disableOutput()->start();
      $deadline = microtime(TRUE) + 10;
      while (!($connection = @stream_socket_client("tcp://$address"))) {
        if (microtime(TRUE) > $deadline) {
          throw new \RuntimeException("The web server for the test did not start at $address.");
        }
        usleep(50000);
      }
      fclose($connection);
      putenv("SIMPLETEST_BASE_URL=http://$address");
    }
    parent::setupBaseUrl();
  }

  /**
   * Creates an idea.
   *
   * @param string $title
   *   The title.
   * @param array $values
   *   (optional) More values.
   * @param int $votes
   *   (optional) How many people voted for it, nobody in particular.
   */
  protected function createIdea(string $title, array $values = [], int $votes = 0): Idea {
    $idea = Idea::create($values + [
      'title' => $title,
      'description' => "About $title.",
      'uid' => $this->user->id(),
    ]);
    $idea->save();
    for ($i = 0; $i < $votes; $i++) {
      \Drupal::service(IdeaVotes::class)->add((int) $idea->id(), 1000 + $i);
    }
    return $idea;
  }

  /**
   * Asserts the number of votes shown for an idea on the current page.
   */
  protected function assertVotes(int $votes, Idea $idea): void {
    $element = $this->assertSession()->elementExists('css', '[data-idea-votes="' . $idea->id() . '"]');
    $this->assertSame((string) $votes, trim($element->getHtml()));
  }

  /**
   * Asserts the titles on the board, in this order.
   */
  protected function assertBoard(array $titles): void {
    $links = $this->getSession()->getPage()->findAll('css', 'td a[href*="/ideas/"]');
    $this->assertSame($titles, array_map(static fn ($link) => $link->getText(), $links));
  }

}
