<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVoting;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the pages and forms of ideas, without JavaScript.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeasUiTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ideas', 'block'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A person who posts ideas.
   */
  protected UserInterface $author;

  /**
   * A moderator with nothing but `administer ideas`.
   */
  protected UserInterface $moderator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalPlaceBlock('page_title_block');
    $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalPlaceBlock('system_breadcrumb_block');
    Role::load('anonymous')->grantPermissions(['view ideas'])->save();
    $this->author = $this->drupalCreateUser(['view ideas', 'create ideas']);
    $this->moderator = $this->drupalCreateUser(['administer ideas']);
  }

  /**
   * Creates an idea of the author.
   *
   * @param array<string, mixed> $values
   *   Field values that differ from the defaults.
   */
  protected function createIdea(array $values = []): Idea {
    $idea = Idea::create($values + [
      'title' => 'Dark mode',
      'description' => 'Some text',
      'uid' => $this->author->id(),
    ]);
    $idea->save();
    return $idea;
  }

  /**
   * Posting an idea: labels, required fields, defaults, literal text.
   */
  public function testAdd(): void {
    $assert = $this->assertSession();
    $this->drupalGet('ideas/add');
    $assert->statusCodeEquals(403);

    $this->drupalLogin($this->author);
    $this->drupalGet('ideas/add');
    $assert->statusCodeEquals(200);
    $assert->elementTextEquals('css', 'h1', 'Add idea');
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    foreach (['Title', 'Description'] as $label) {
      $this->assertTrue($assert->fieldExists($label)->hasAttribute('required'), $label);
    }

    // The second round has no-break spaces, which PHP's trim() keeps.
    foreach (['   ' => 'field is required', "\u{00A0}\u{00A0}" => 'needs more than spaces'] as $blank => $message) {
      $this->submitForm(['Title' => $blank, 'Description' => $blank], 'Save');
      $assert->addressEquals('ideas/add');
      $assert->pageTextContains($message);
    }
    $ids = fn (): array => array_values(\Drupal::entityQuery('idea')->accessCheck(FALSE)->execute());
    $this->assertSame([], $ids());

    $this->submitForm(['Title' => 'Use <em>dark</em> & light', 'Description' => "<b>x</b>\nsecond line"], 'Save');
    $created = $ids();
    $this->assertCount(1, $created);
    $idea = Idea::load($created[0]);
    $this->assertInstanceOf(Idea::class, $idea);
    $this->assertSame($this->author->id(), $idea->getOwnerId());
    $assert->addressEquals('ideas/' . $idea->id());
    $assert->elementTextEquals('css', 'h1', 'Use <em>dark</em> & light');
    $assert->responseContains('&lt;b&gt;x&lt;/b&gt;<br />');
    $assert->pageTextContains('Open');

    // The page is public and does not name the author.
    $this->drupalLogout();
    $this->drupalGet('ideas/' . $idea->id());
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('second line');
    $assert->pageTextNotContains($this->author->getAccountName());
    $assert->linkNotExists('Edit');
  }

  /**
   * An author edits the own idea as long as it is open.
   */
  public function testEditAsAuthor(): void {
    $assert = $this->assertSession();
    $idea = $this->createIdea();
    $path = 'ideas/' . $idea->id();

    $this->drupalLogin($this->author);
    $this->drupalGet($path);
    $this->clickLink('Edit');
    $assert->addressEquals("$path/edit");
    $assert->fieldNotExists('Status');
    $assert->fieldNotExists('Published');
    $assert->linkNotExists('Delete');
    // Values for fields that are not in the form are ignored.
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $driver->getClient()->request('POST', $this->getUrl(), [
      'title[0][value]' => 'Darker mode',
      'description[0][value]' => 'Other text',
      'status' => 'done',
      'published[value]' => '',
      'votes' => '99',
      'uid' => '1',
      'changed' => $assert->hiddenFieldExists('changed')->getValue(),
      'form_build_id' => $assert->hiddenFieldExists('form_build_id')->getValue(),
      'form_token' => $assert->hiddenFieldExists('form_token')->getValue(),
      'form_id' => $assert->hiddenFieldExists('form_id')->getValue(),
      'op' => 'Save',
    ]);
    $assert->addressEquals($path);
    $assert->elementTextEquals('css', 'h1', 'Darker mode');
    $assert->pageTextContains('Other text');
    $stored = \Drupal::entityTypeManager()->getStorage('idea')->loadUnchanged($idea->id());
    $this->assertInstanceOf(Idea::class, $stored);
    $this->assertSame('open', $stored->get('status')->value);
    $this->assertTrue($stored->isPublished());
    $this->assertEquals(0, $stored->get('votes')->value);
    $this->assertSame($this->author->id(), $stored->getOwnerId());

    // Somebody else with the same permissions gets neither tab nor form.
    $this->drupalLogin($this->drupalCreateUser(['view ideas', 'create ideas']));
    $this->drupalGet($path);
    $assert->linkNotExists('Edit');
    $this->drupalGet("$path/edit");
    $assert->statusCodeEquals(403);

    $stored->set('status', 'planned')->save();
    $this->drupalLogin($this->author);
    $this->drupalGet($path);
    $assert->pageTextContains('Planned');
    $assert->linkNotExists('Edit');
    $this->drupalGet("$path/edit");
    $assert->statusCodeEquals(403);
  }

  /**
   * A moderator edits every idea, with its status and whether it is published.
   */
  public function testEditAsModerator(): void {
    $assert = $this->assertSession();
    $idea = $this->createIdea(['status' => 'done']);
    $path = 'ideas/' . $idea->id();

    $this->drupalLogin($this->moderator);
    $this->drupalGet("$path/edit");
    $options = [];
    foreach ($assert->selectExists('Status')->findAll('css', 'option') as $option) {
      $options[$option->getValue()] = $option->getText();
    }
    $this->assertSame(['open' => 'Open', 'planned' => 'Planned', 'done' => 'Done', 'declined' => 'Declined'], $options);
    $assert->fieldValueEquals('Status', 'done');
    $assert->checkboxChecked('Published');
    $this->submitForm(['Title' => 'Moderated', 'Status' => 'declined', 'Published' => FALSE], 'Save');
    $assert->addressEquals($path);
    $assert->elementTextEquals('css', 'h1', 'Moderated');
    $assert->pageTextContains('Declined');

    // An unpublished idea is still there for the moderator, and only there.
    $this->drupalGet("$path/edit");
    $assert->checkboxNotChecked('Published');
    foreach ([$this->author, NULL] as $account) {
      $account ? $this->drupalLogin($account) : $this->drupalLogout();
      foreach ([$path, "$path/edit"] as $hidden) {
        $this->drupalGet($hidden);
        $assert->statusCodeEquals(403);
        $assert->responseNotContains('Moderated');
        $assert->responseNotContains('Some text');
      }
    }
  }

  /**
   * Hiding and showing an idea reaches visitors who are served from the cache.
   */
  public function testHidingReachesThePageCache(): void {
    $assert = $this->assertSession();
    $idea = $this->createIdea();
    $path = 'ideas/' . $idea->id();
    foreach ([200, 403, 200] as $status) {
      $status === 200 ? $idea->setPublished() : $idea->setUnpublished();
      $idea->save();
      foreach (['MISS', 'HIT'] as $cache) {
        $this->drupalGet($path);
        $assert->statusCodeEquals($status);
        $assert->responseHeaderEquals('X-Drupal-Cache', $cache);
        $status === 200 ? $assert->responseContains('Dark mode') : $assert->responseNotContains('Dark mode');
      }
    }
  }

  /**
   * A form opened before somebody else's change does not overwrite it.
   */
  public function testStaleForm(): void {
    $assert = $this->assertSession();
    $idea = $this->createIdea();
    $path = 'ideas/' . $idea->id() . '/edit';

    $this->drupalLogin($this->moderator);
    $this->drupalGet($path);
    // Somebody else saves meanwhile, even within the same second.
    $idea->set('status', 'planned')->save();
    $this->submitForm(['Title' => 'Stale title'], 'Save');
    $assert->addressEquals($path);
    $assert->pageTextContains('The content has either been modified by another user');

    $this->drupalGet($path);
    $assert->fieldValueEquals('Title', 'Dark mode');
    $assert->fieldValueEquals('Status', 'planned');
  }

  /**
   * Voting on the page of an idea, also from windows that are out of date.
   */
  public function testVoting(): void {
    $assert = $this->assertSession();
    $idea = $this->createIdea();
    $id = (int) $idea->id();
    $path = "ideas/$id";
    $voting = $this->container->get(IdeaVoting::class);
    $voter = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $uid = (int) $voter->id();
    $this->drupalLogin($voter);

    $this->drupalGet($path);
    $this->assertVotes($id, 0, 'Vote');
    $this->submitForm([], 'Vote');
    $assert->addressEquals($path);
    $this->assertVotes($id, 1, 'Remove vote');
    $this->submitForm([], 'Remove vote');
    $assert->addressEquals($path);
    $this->assertVotes($id, 0, 'Vote');

    // In another window the same button has been pressed meanwhile. The form
    // that is built for the old request has the other button by now.
    $voting->vote($id, $uid);
    $this->submitForm([], 'Vote');
    $this->assertVotes($id, 1, 'Remove vote');
    $voting->unvote($id, $uid);
    $this->submitForm([], 'Remove vote');
    $this->assertVotes($id, 0, 'Vote');

    // Voting works while the idea is planned and is closed after that, also for
    // a page that was opened before.
    $idea->set('status', 'planned')->save();
    $this->drupalGet($path);
    foreach (['done' => 'Vote', 'declined' => 'Remove vote'] as $status => $button) {
      $this->assertVotes($id, $votes = (int) ($button === 'Remove vote'), $button);
      $idea->set('status', $status)->save();
      $this->submitForm([], $button);
      $assert->statusCodeEquals(200);
      $assert->addressEquals($path);
      $assert->statusMessageContains('Voting on this idea is closed.', 'error');
      $this->assertVotes($id, $votes, NULL);
      $this->drupalGet($path);
      $assert->statusMessageNotExists();
      $this->assertVotes($id, $votes, NULL);
      // Next round: the vote is there and only its removal comes too late.
      $idea->set('status', 'open')->save();
      $voting->vote($id, $uid);
      $this->drupalGet($path);
    }

    // Hidden meanwhile: the answer is the one for every hidden idea.
    $this->assertVotes($id, 1, 'Remove vote');
    $idea->setUnpublished()->save();
    $this->submitForm([], 'Remove vote');
    $assert->statusCodeEquals(403);
    $this->assertTrue($voting->hasVoted($id, $uid));

    // Moderators do not vote unless they have that permission too.
    $idea->setPublished()->save();
    $this->drupalLogin($this->moderator);
    $this->drupalGet($path);
    $this->assertVotes($id, 1, NULL);

    // With it they do, but not on a hidden idea, which takes no votes.
    $this->drupalLogin($this->drupalCreateUser(['administer ideas', 'vote on ideas']));
    $this->drupalGet($path);
    $this->assertVotes($id, 1, 'Vote');
    $idea->setUnpublished()->save();
    $this->drupalGet($path);
    $assert->statusCodeEquals(200);
    $this->assertVotes($id, 1, NULL);
  }

  /**
   * Asserts the number of votes on the page and the only button to vote.
   */
  protected function assertVotes(int $id, int $votes, ?string $button): void {
    $this->assertSame((string) $votes, $this->assertSession()->elementExists('css', "[data-idea-votes='$id']")->getHtml());
    $values = [];
    foreach ($this->getSession()->getPage()->findAll('css', 'form input[type="submit"]') as $input) {
      $values[] = $input->getAttribute('value');
    }
    $this->assertSame($button === NULL ? [] : [$button], $values);
  }

}
