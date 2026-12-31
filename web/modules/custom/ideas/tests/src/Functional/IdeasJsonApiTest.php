<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Url;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVoting;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\jsonapi\Functional\JsonApiRequestTestTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that JSON:API follows the same rules as the pages.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeasJsonApiTest extends BrowserTestBase {

  use JsonApiRequestTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ideas', 'jsonapi'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A person who posts ideas.
   */
  protected UserInterface $author;

  /**
   * A moderator who may also create ideas and view users.
   */
  protected UserInterface $moderator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    Role::load('anonymous')->grantPermissions(['view ideas'])->save();
    $this->author = $this->drupalCreateUser(['view ideas', 'create ideas', 'access user profiles']);
    // Filters that go through a user need access to users as well.
    $this->moderator = $this->drupalCreateUser(['administer ideas', 'create ideas', 'access user profiles']);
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
   * Sends a request as the person who is logged in.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The path below /jsonapi/idea/idea, with the query string.
   * @param array<string, mixed>|null $data
   *   The value of `data` in the body.
   *
   * @return array{int, string}
   *   The status code and the body.
   */
  protected function api(string $method, string $path = '', ?array $data = NULL): array {
    $options = [RequestOptions::HEADERS => ['Accept' => 'application/vnd.api+json']];
    if ($method !== 'GET') {
      $options[RequestOptions::HEADERS]['Content-Type'] = 'application/vnd.api+json';
      $options[RequestOptions::HEADERS]['X-CSRF-Token'] = $this->drupalGet('session/token');
    }
    if ($data !== NULL) {
      $options[RequestOptions::BODY] = Json::encode(['data' => ['type' => 'idea--idea'] + $data]);
    }
    $response = $this->request($method, Url::fromUri($this->baseUrl . '/jsonapi/idea/idea' . $path), $options);
    return [$response->getStatusCode(), (string) $response->getBody()];
  }

  /**
   * Changes attributes or relationships of an idea and returns the status code.
   *
   * @param \Drupal\ideas\Entity\Idea $idea
   *   The idea.
   * @param array<string, mixed> $attributes
   *   The attributes to send.
   * @param array<string, mixed> $relationships
   *   The relationships to send.
   */
  protected function patch(Idea $idea, array $attributes, array $relationships = []): int {
    return $this->api('PATCH', '/' . $idea->uuid(), array_filter([
      'id' => $idea->uuid(),
      'attributes' => $attributes,
      'relationships' => $relationships,
    ]))[0];
  }

  /**
   * Lists the titles in a collection.
   *
   * @return string[]
   *   The titles in the order of the response.
   */
  protected function titles(string $query = ''): array {
    [$status, $body] = $this->api('GET', $query);
    $this->assertSame(200, $status, $body);
    return array_column(array_column(Json::decode($body)['data'], 'attributes'), 'title');
  }

  /**
   * A new idea takes a title and a description, nothing else.
   */
  public function testPost(): void {
    $valid = ['title' => 'From the app', 'description' => 'Some text'];
    $other = $this->createIdea();
    $references = [
      'uid' => ['data' => ['type' => 'user--user', 'id' => $this->moderator->uuid()]],
      'merged_into' => ['data' => ['type' => 'idea--idea', 'id' => $other->uuid()]],
    ];

    $this->assertSame(403, $this->api('POST', '', ['attributes' => $valid])[0], 'anonymous');
    foreach ([$this->author, $this->moderator] as $account) {
      $this->drupalLogin($account);
      foreach (['status' => 'done', 'published' => FALSE, 'votes' => 5, 'created' => '2020-01-01T00:00:00+00:00'] as $name => $value) {
        $this->assertSame(403, $this->api('POST', '', ['attributes' => $valid + [$name => $value]])[0], $name);
      }
      foreach ($references as $name => $value) {
        $this->assertSame(403, $this->api('POST', '', ['attributes' => $valid, 'relationships' => [$name => $value]])[0], $name);
      }
    }

    $this->drupalLogin($this->author);
    foreach (['title', 'description'] as $name) {
      foreach (['', '   ', "\u{00A0}"] as $blank) {
        $this->assertSame(422, $this->api('POST', '', ['attributes' => [$name => $blank] + $valid])[0], $name);
      }
      $this->assertSame(422, $this->api('POST', '', ['attributes' => array_diff_key($valid, [$name => 0])])[0], "no $name");
    }
    $this->assertSame(422, $this->api('POST', '', ['attributes' => ['title' => str_repeat('a', 256)] + $valid])[0]);
    $this->assertCount(1, Idea::loadMultiple());

    [$status, $body] = $this->api('POST', '', ['attributes' => $valid]);
    $this->assertSame(201, $status, $body);
    $data = Json::decode($body)['data'];
    $this->assertSame('open', $data['attributes']['status']);
    $this->assertTrue($data['attributes']['published']);
    $this->assertSame(0, $data['attributes']['votes']);
    $idea = Idea::load($data['attributes']['drupal_internal__id']);
    $this->assertSame($this->author->id(), $idea?->getOwnerId());
  }

  /**
   * Changing follows the edit form; deleting is for nobody.
   */
  public function testPatchAndDelete(): void {
    $target = $this->createIdea(['title' => 'Target']);
    $idea = $this->createIdea();
    $merge = ['merged_into' => ['data' => ['type' => 'idea--idea', 'id' => $target->uuid()]]];
    $owner = ['uid' => ['data' => ['type' => 'user--user', 'id' => $this->moderator->uuid()]]];

    $this->drupalLogin($this->author);
    $this->assertSame(200, $this->patch($idea, ['title' => 'New title']));
    $this->assertSame(422, $this->patch($idea, ['title' => '   ']));
    foreach (['status' => 'done', 'published' => FALSE, 'votes' => 5] as $name => $value) {
      $this->assertSame(403, $this->patch($idea, ['title' => 'No', $name => $value]), $name);
    }
    $this->assertSame(403, $this->patch($idea, [], $merge));
    $this->assertSame(403, $this->patch($idea, [], $owner));
    $this->assertSame(403, $this->api('PATCH', '/' . $idea->uuid() . '/relationships/merged_into', ['id' => $target->uuid()])[0]);
    $not_editable = [
      'planned' => ['status' => 'planned'],
      'hidden' => ['published' => FALSE],
      'merged' => ['merged_into' => $target->id()],
    ];
    foreach ($not_editable as $state => $values) {
      $this->assertSame(403, $this->patch($this->createIdea($values), ['title' => 'No']), $state);
    }

    $this->drupalLogin($this->moderator);
    $this->assertSame(200, $this->patch($idea, ['status' => 'planned', 'published' => FALSE]));
    $this->assertSame(422, $this->patch($idea, ['status' => 'bogus']));
    $this->assertSame(422, $this->patch($idea, ['status' => NULL]));
    $this->assertSame(422, $this->patch($idea, ['published' => NULL]));
    $this->assertSame(403, $this->patch($idea, ['votes' => 5]));
    $this->assertSame(403, $this->patch($idea, [], $merge));
    $this->assertSame(403, $this->patch($idea, [], $owner));
    $this->assertSame(403, $this->api('DELETE', '/' . $idea->uuid())[0]);

    $stored = \Drupal::entityTypeManager()->getStorage('idea')->loadUnchanged($idea->id());
    $this->assertInstanceOf(Idea::class, $stored);
    $this->assertSame('New title', $stored->label());
    $this->assertSame('planned', $stored->get('status')->value);
    $this->assertFalse($stored->isPublished());
    $this->assertEquals(0, $stored->get('votes')->value);
    $this->assertTrue($stored->get('merged_into')->isEmpty());
    $this->assertSame($this->author->id(), $stored->getOwnerId());
  }

  /**
   * Hidden and merged ideas do not leak, whoever filled the cache before.
   */
  public function testRead(): void {
    $public = $this->createIdea(['title' => 'Public']);
    $hidden = $this->createIdea(['title' => 'Secret', 'published' => FALSE]);
    $merged = $this->createIdea(['title' => 'Duplicate', 'merged_into' => $public->id()]);
    $this->createIdea(['title' => 'Duplicate of a secret', 'merged_into' => $hidden->id()]);

    $this->drupalLogin($this->moderator);
    $this->assertEqualsCanonicalizing(['Public', 'Secret', 'Duplicate', 'Duplicate of a secret'], $this->titles());
    $this->assertSame(['Secret'], $this->titles('?filter[title]=Secret'));
    $this->assertCount(4, $this->titles('?filter[uid.id]=' . $this->author->uuid()));

    foreach ([$this->author, NULL] as $account) {
      $account ? $this->drupalLogin($account) : $this->drupalLogout();
      foreach (['', '?sort=title', '?sort=-votes', '?sort=merged_into.title'] as $query) {
        $this->assertSame(['Public'], $this->titles($query), $query);
      }
      $filters = [
        'title]=Secret',
        'title]=Duplicate',
        'merged_into.title]=Secret',
        'merged_into.title]=Public',
        'published]=0',
      ];
      foreach ($filters as $filter) {
        $this->assertSame([], $this->titles('?filter[' . $filter), $filter);
      }
      [$status, $body] = $this->api('GET', '?filter[uid.id]=' . $this->author->uuid());
      $this->assertSame(403, $status, $body);

      [$status, $body] = $this->api('GET', '/' . $hidden->uuid());
      $this->assertSame(403, $status);
      $this->assertStringNotContainsString('Secret', $body);

      // A link to a merged idea still tells the app where to go.
      [$status, $body] = $this->api('GET', '/' . $merged->uuid());
      $this->assertSame(200, $status);
      $relationships = Json::decode($body)['data']['relationships'];
      $this->assertSame($public->uuid(), $relationships['merged_into']['data']['id']);
      $this->assertSame($account !== NULL, isset($relationships['uid']), 'The author is only shown to the author.');
    }

    // Without the permission there is nothing at all.
    $this->drupalLogin($this->drupalCreateUser(['create ideas']));
    $this->assertSame([], $this->titles());
    $this->assertSame(403, $this->api('GET', '/' . $public->uuid())[0]);
  }

  /**
   * The app sees a merge at once, and can still follow an old link.
   */
  public function testMerge(): void {
    $voting = $this->container->get(IdeaVoting::class);
    $ideas = [];
    foreach (['A', 'B', 'C'] as $title) {
      $ideas[] = $this->createIdea(['title' => $title]);
    }
    [$a, $b, $c] = $ideas;
    $voting->vote((int) $a->id(), (int) $this->moderator->id());
    $read = function (Idea $idea, string $query = ''): array {
      [$status, $body] = $this->api('GET', '/' . $idea->uuid() . $query);
      $this->assertSame(200, $status, $body);
      return Json::decode($body);
    };

    // The answers are in the cache before each merge.
    $this->assertSame(1, $read($a)['data']['attributes']['votes']);
    $this->assertSame(['A', 'B', 'C'], $this->titles('?sort=title'));
    $rest = ['A', 'B', 'C'];
    foreach ([[$a, $b], [$b, $c]] as [$source, $target]) {
      $this->assertTrue($voting->merge((int) $source->id(), (int) $target->id()));
      array_shift($rest);
      $this->assertSame($rest, $this->titles('?sort=title'));
      $data = $read($a)['data'];
      $this->assertSame(0, $data['attributes']['votes']);
      $this->assertSame($target->uuid(), $data['relationships']['merged_into']['data']['id']);
      $this->assertSame(1, $read($target)['data']['attributes']['votes']);
    }

    $this->drupalLogin($this->author);
    $this->assertSame(403, $this->patch($a, ['title' => 'No']));
    $this->drupalLogin($this->moderator);
    $this->assertSame(403, $this->patch($a, ['title' => 'No']));
    $this->assertSame(200, $this->patch($c, ['published' => FALSE, 'title' => 'Secret']));

    // A hidden target is an id and nothing more.
    $this->drupalLogin($this->author);
    $body = (string) json_encode($read($a, '?include=merged_into'));
    $this->assertStringContainsString($c->uuid(), $body);
    $this->assertStringNotContainsString('Secret', $body);
  }

  /**
   * The number of votes is there to read, the votes themselves are not.
   */
  public function testVotes(): void {
    $idea = $this->createIdea();
    $this->createIdea(['title' => 'Nobody wants this']);
    $id = (int) $idea->id();
    $voter = $this->drupalCreateUser(['view ideas']);
    $voting = $this->container->get(IdeaVoting::class);
    $path = '/' . $idea->uuid();

    // Both the anonymous answer and the one of a session are cached before.
    foreach ([NULL, $this->moderator] as $account) {
      $account && $this->drupalLogin($account);
      foreach (['vote' => 1, 'unvote' => 0] as $action => $votes) {
        $this->api('GET', $path);
        $this->titles('?sort=-votes');
        $this->assertTrue($voting->$action($id, (int) $voter->id()));
        [$status, $body] = $this->api('GET', $path);
        $this->assertSame(200, $status);
        $this->assertSame($votes, Json::decode($body)['data']['attributes']['votes']);
        $this->assertStringNotContainsString($voter->uuid(), $body);
        $this->assertSame($votes ? ['Dark mode'] : [], $this->titles('?filter[votes]=1'));
      }
    }

    // Whoever may edit the idea cannot set the number.
    $voting->vote($id, (int) $voter->id());
    $this->assertSame(403, $this->patch($idea, ['votes' => 99]));
    $this->assertSame(200, $this->patch($idea, ['title' => 'Darker mode']));
    $this->assertSame(1, Json::decode($this->api('GET', $path)[1])['data']['attributes']['votes']);

    $response = $this->request('GET', Url::fromUri($this->baseUrl . '/jsonapi'), []);
    $links = array_keys(Json::decode((string) $response->getBody())['links']);
    $this->assertSame(['idea--idea'], array_values(preg_grep('/idea|vote/', $links)));
  }

}
