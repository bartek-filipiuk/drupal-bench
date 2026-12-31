<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Behat\Mink\Element\NodeElement;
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
    $this->drupalPlaceBlock('local_actions_block');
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
      foreach ([$path, "$path/edit", "$path/merge"] as $hidden) {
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
   * Merging: who may, what the field takes, and where everybody ends up.
   */
  public function testMerge(): void {
    $assert = $this->assertSession();
    $voting = $this->container->get(IdeaVoting::class);
    $voter = $this->drupalCreateUser(['view ideas', 'vote on ideas']);
    $source = $this->createIdea(['title' => 'Duplicate']);
    $path = 'ideas/' . $source->id();
    $voting->vote((int) $source->id(), (int) $voter->id());
    $target = $this->createIdea(['title' => 'Dup, "B" (two)']);
    $namesake = $this->createIdea(['title' => 'Duplicate <em>']);
    $twins = [$this->createIdea(['title' => 'A & B'])->id(), $this->createIdea(['title' => 'A & B'])->id()];
    $merged = $this->createIdea(['title' => 'Merged before', 'merged_into' => $twins[0]]);
    // Titles that look like ids: the number is the one of another idea.
    $year = $this->createIdea(['title' => (string) $target->id()]);
    $second = $this->createIdea(['title' => "Dark mode ({$target->id()})"]);

    foreach ([$this->author, $voter, NULL] as $account) {
      $account ? $this->drupalLogin($account) : $this->drupalLogout();
      $this->drupalGet($path);
      $assert->linkNotExists('Merge');
      $this->drupalGet("$path/merge");
      $assert->statusCodeEquals(403);
    }

    $this->drupalLogin($this->moderator);
    $this->drupalGet($path);
    $this->clickLink('Merge');
    $assert->addressEquals("$path/merge");
    $assert->pageTextContains('Duplicate');
    $refused = [
      '   ' => 'Merge into field is required',
      (string) $source->id() => 'no other idea',
      "Duplicate ({$source->id()})" => 'no other idea',
      (string) $merged->id() => 'no other idea',
      'Merged before' => 'no other idea',
      '99999999999999999999' => 'no other idea',
      '-1' => 'no other idea',
      'Dup' => 'no other idea',
      "Not a title ({$target->id()}) at all" => 'no other idea',
      'A & B' => "\"A & B ($twins[0])\", \"A & B ($twins[1])\"",
    ];
    foreach ($refused as $input => $message) {
      $this->submitForm(['Merge into' => $input], 'Merge');
      $assert->addressEquals("$path/merge");
      $assert->statusMessageContains($message, 'error');
    }
    $this->assertNull(Idea::load($source->id())?->get('merged_into')->target_id);

    // Every line is one merge: what is typed, and the idea it means. The
    // quotes are what the suggestions put around a title with a comma.
    $accepted = [
      'the bare id' => [(string) $target->id(), $target],
      'title' => ['Dup, "B" (two)', $target],
      'title and id' => ["A & B ($twins[1])", Idea::load($twins[1])],
      'suggestion' => ['"Dup, ""B"" (two) (' . $target->id() . ')"', $target],
      'title like an id' => ["{$target->id()} ({$year->id()})", $year],
      'title that ends like an id' => ["Dark mode ({$target->id()})", $second],
      // The idea itself is no candidate, so its title is not ambiguous.
      'title of the idea itself' => ['Duplicate <em>', $namesake],
    ];
    foreach ($accepted as $case => [$input, $expected]) {
      $idea = $this->createIdea(['title' => 'Duplicate <em>']);
      $this->drupalGet('ideas/' . $idea->id() . '/merge');
      $this->submitForm(['Merge into' => $input], 'Merge');
      $this->assertInstanceOf(Idea::class, $expected);
      $assert->addressEquals('ideas/' . $expected->id());
      $assert->statusMessageContains('Duplicate <em> has been merged into this idea.', 'status');
      $stored = \Drupal::entityTypeManager()->getStorage('idea')->loadUnchanged($idea->id());
      $this->assertInstanceOf(Idea::class, $stored);
      $this->assertSame($expected->id(), $stored->get('merged_into')->target_id, $case);
    }

    // A title of the greatest length fits, with its id.
    $long = $this->createIdea(['title' => str_repeat('ab', 127) . 'c']);
    $this->drupalGet("$path/merge");
    $this->submitForm(['Merge into' => $long->label() . " ({$long->id()})"], 'Merge');
    $assert->addressEquals('ideas/' . $long->id());
    $this->assertSame('1', $assert->elementExists('css', "[data-idea-votes='{$long->id()}']")->getHtml());

    // The address leads on, and nothing can be done with the idea any more.
    $this->drupalGet($path);
    $assert->addressEquals('ideas/' . $long->id());
    foreach (['edit', 'merge'] as $page) {
      $this->drupalGet("$path/$page");
      $assert->statusCodeEquals(403);
    }
    $this->drupalLogin($voter);
    $this->drupalGet('ideas/' . $long->id());
    $this->assertVotes((int) $long->id(), 1, 'Remove vote');
  }

  /**
   * An id in parentheses only counts after the title of that idea.
   */
  public function testMergeByTitleAndId(): void {
    $assert = $this->assertSession();
    $source = $this->createIdea(['title' => 'Dark']);
    $path = 'ideas/' . $source->id() . '/merge';
    $dup = $this->createIdea(['title' => 'Dup']);
    $like = $this->createIdea(['title' => "Dup ({$dup->id()})"]);
    $this->createIdea(['title' => 'Light', 'merged_into' => $dup->id()]);
    $this->drupalLogin($this->moderator);

    // The title of a merged idea, of the idea itself and of none at all.
    foreach (['Light', 'Dark', 'Foo'] as $title) {
      $this->assertMergeRefused($path, "$title ({$dup->id()})", 'There is no other idea');
    }
    // One idea has this title, and it is what is suggested for the other one.
    $both = "\"Dup ({$dup->id()})\", \"{$like->label()} ({$like->id()})\"";
    $this->assertMergeRefused($path, (string) $like->label(), $both);
    $assert->statusMessageContains('Enter only the number', 'error');

    // More ideas than the message lists.
    for ($i = 0; $i < 7; $i++) {
      $this->createIdea(['title' => 'Twin']);
    }
    $this->assertMergeRefused($path, 'Twin', 'Enter only the number');
    $this->assertSame(5, substr_count($assert->elementExists('css', '[aria-label="Error message"]')->getText(), '"Twin ('));

    $ways = [[$dup, (string) $dup->id()], [$like, (string) $like->id()], [$dup, " dup  ({$dup->id()}) "]];
    // As the suggestions write them: with quotes, other spaces, or as they are.
    $matcher = $this->container->get('entity.autocomplete_matcher');
    foreach (['Odd, "quoted"', 'Odd  double   spaces', ' Odd space', 'Odd <b>html</b> &amp; more'] as $title) {
      $idea = $this->createIdea(['title' => $title]);
      $suggested = array_column($matcher->getMatches('idea', 'ideas_merge_target', ['entity' => $source], $title), 'value');
      $this->assertCount(1, $suggested);
      $ways[] = [$idea, $suggested[0]];
      $ways[] = [$idea, "$title ({$idea->id()})"];
    }
    foreach ($ways as [$target, $input]) {
      $idea = $this->createIdea(['title' => 'Duplicate']);
      $this->drupalGet('ideas/' . $idea->id() . '/merge');
      $this->submitForm(['Merge into' => $input], 'Merge');
      $assert->addressEquals('ideas/' . $target->id());
    }
  }

  /**
   * Asserts that nothing is merged and what the message says.
   */
  protected function assertMergeRefused(string $path, string $input, string $message): void {
    $this->drupalGet($path);
    $this->submitForm(['Merge into' => $input], 'Merge');
    $this->assertSession()->addressEquals($path);
    $this->assertSession()->statusMessageContains($message, 'error');
    $this->assertSession()->statusMessageNotExists('status');
    $this->assertEquals(0, \Drupal::entityQuery('idea')->accessCheck(FALSE)->condition('title', 'Dark')->exists('merged_into')->count()->execute());
  }

  /**
   * The suggestions leave out what cannot be chosen.
   */
  public function testMergeSuggestions(): void {
    $source = $this->createIdea(['title' => 'Dark one']);
    $target = $this->createIdea(['title' => 'Dark two', 'published' => FALSE]);
    $this->createIdea(['title' => 'Dark three', 'merged_into' => $target->id()]);
    $this->drupalLogin($this->moderator);
    $this->drupalGet('ideas/' . $source->id() . '/merge');
    $path = (string) $this->assertSession()->fieldExists('Merge into')->getAttribute('data-autocomplete-path');
    $url = $this->getAbsoluteUrl($path) . '&q=dark';
    $this->assertSame(["Dark two ({$target->id()})"], array_column((array) json_decode($this->drupalGet($url), TRUE), 'value'));

    // With the address of a moderator others still see no hidden idea.
    $this->drupalLogin($this->drupalCreateUser(['view ideas']));
    $this->assertSame(["Dark one ({$source->id()})"], array_column((array) json_decode($this->drupalGet($url), TRUE), 'value'));
  }

  /**
   * Pages opened before the merge change nothing on the merged idea.
   */
  public function testPagesFromBeforeTheMerge(): void {
    $assert = $this->assertSession();
    $voting = $this->container->get(IdeaVoting::class);
    $voter = $this->drupalCreateUser(['view ideas', 'vote on ideas', 'create ideas']);
    $uid = (int) $voter->id();
    $this->drupalLogin($voter);
    foreach (['Vote' => 0, 'Remove vote' => 1] as $button => $votes) {
      [$source, $target] = [$this->createIdea(), $this->createIdea()];
      $votes && $voting->vote((int) $source->id(), $uid);
      $this->drupalGet('ideas/' . $source->id());
      $voting->merge((int) $source->id(), (int) $target->id());
      $this->submitForm([], $button);
      $assert->addressEquals('ideas/' . $target->id());
      $assert->statusMessageContains('Your vote has not been changed', 'warning');
      $this->assertVotes((int) $target->id(), $votes, $button);
      $this->assertFalse($voting->hasVoted((int) $source->id(), $uid));
    }

    $forms = [
      [$voter, 'edit', 'Save'],
      [$this->moderator, 'edit', 'Save'],
      [$this->moderator, 'merge', 'Merge'],
    ];
    foreach ($forms as [$account, $page, $button]) {
      [$source, $target, $other] = [$this->createIdea(['uid' => $uid]), $this->createIdea(), $this->createIdea()];
      $this->drupalLogin($account);
      $this->drupalGet("ideas/{$source->id()}/$page");
      $voting->merge((int) $source->id(), (int) $target->id());
      $this->submitForm($page === 'edit' ? ['Title' => 'Too late'] : ['Merge into' => $other->id()], $button);
      $assert->statusCodeEquals(403);
      $stored = \Drupal::entityTypeManager()->getStorage('idea')->loadUnchanged($source->id());
      $this->assertInstanceOf(Idea::class, $stored);
      $this->assertSame('Dark mode', $stored->label());
      $this->assertSame($target->id(), $stored->get('merged_into')->target_id);
    }
  }

  /**
   * The order, pages and filters of the board, the same for moderators.
   */
  public function testBoard(): void {
    $assert = $this->assertSession();
    $this->drupalGet('ideas');
    $assert->statusCodeEquals(200);
    $assert->elementTextEquals('css', 'h1', 'Ideas');
    $assert->pageTextContains('There are no ideas here yet.');

    $title = '<em>Dark</em> & light';
    $first = $this->createIdea(['title' => $title, 'votes' => 3, 'created' => 500, 'status' => 'done'])->id();
    $oldest = $this->createIdea(['votes' => 1, 'created' => 1000])->id();
    $newest = $this->createIdea(['votes' => 1, 'created' => 2000])->id();
    $same_time = $this->createIdea(['votes' => 1, 'created' => 2000, 'status' => 'declined'])->id();
    $between = $this->createIdea(['votes' => 1, 'created' => 1500])->id();
    $planned = [];
    for ($i = 0; $i < 21; $i++) {
      array_unshift($planned, $this->createIdea(['status' => 'planned', 'created' => 100])->id());
    }
    $this->createIdea(['title' => 'Hidden idea', 'votes' => 9, 'published' => FALSE]);
    $this->createIdea(['title' => 'Merged idea', 'votes' => 9, 'merged_into' => $first]);
    $all = [$first, $same_time, $newest, $between, $oldest, ...$planned];

    foreach ([NULL, $this->moderator] as $account) {
      if ($account) {
        $this->drupalLogin($account);
      }
      $this->assertBoard(array_slice($all, 0, 20));
      $assert->pageTextNotContains('Hidden idea');
      $assert->pageTextNotContains('Merged idea');
      $this->assertBoard(array_slice($all, 20), ['page' => 1]);
    }
    $this->drupalLogout();

    $this->assertBoard([$first], ['status' => 'done']);
    $row = $assert->elementExists('css', 'tbody tr');
    $this->assertSame("$title Done 3", $row->getText());
    $this->assertSame('3', $assert->elementExists('css', "[data-idea-votes='$first']", $row)->getHtml());
    $this->clickLink($title);
    $assert->addressEquals("ideas/$first");

    $this->assertBoard([$newest, $between, $oldest], ['status' => 'open']);
    $this->assertBoard([$same_time], ['status' => 'declined']);
    $this->assertBoard(array_slice($planned, 0, 20), ['status' => 'planned']);
    $this->clickLink('Next page');
    $this->assertSame([$planned[20]], $this->idsOnBoard());

    // Whatever the address says, there is a board.
    foreach (['bogus', '', 'Open', '0', ['planned']] as $status) {
      $this->assertBoard(array_slice($all, 0, 20), ['status' => $status]);
    }
    foreach (['-1', 'x', ''] as $page) {
      $this->assertBoard(array_slice($all, 0, 20), ['page' => $page]);
    }
    $this->assertBoard(array_slice($all, 20), ['page' => '999999999999999999999']);
  }

  /**
   * Who may open the board and who is offered to add an idea there.
   */
  public function testBoardAccess(): void {
    $assert = $this->assertSession();
    $this->drupalGet('ideas');
    $assert->statusCodeEquals(200);
    $assert->linkNotExists('Add idea');

    $this->drupalLogin($this->author);
    $this->drupalGet('ideas');
    $this->clickLink('Add idea');
    $assert->addressEquals('ideas/add');

    Role::load('anonymous')->revokePermission('view ideas')->save();
    $this->createIdea();
    foreach ([$this->drupalCreateUser(), NULL] as $account) {
      $account ? $this->drupalLogin($account) : $this->drupalLogout();
      $this->drupalGet('ideas');
      $assert->statusCodeEquals(403);
      $assert->pageTextNotContains('Dark mode');
    }
  }

  /**
   * Opens the board and asserts its ideas in their order.
   *
   * @param array<int|string|null> $ids
   *   The expected ids.
   * @param array<string, mixed> $query
   *   The query of the address.
   */
  protected function assertBoard(array $ids, array $query = []): void {
    $this->drupalGet('ideas', ['query' => $query]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSame($ids, $this->idsOnBoard(), (string) json_encode($query));
  }

  /**
   * The ids of the ideas on the page.
   *
   * @return array<string|null>
   *   The ids from top to bottom.
   */
  protected function idsOnBoard(): array {
    return array_map(
      static fn (NodeElement $element): ?string => $element->getAttribute('data-idea-votes'),
      $this->getSession()->getPage()->findAll('css', '[data-idea-votes]'),
    );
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
