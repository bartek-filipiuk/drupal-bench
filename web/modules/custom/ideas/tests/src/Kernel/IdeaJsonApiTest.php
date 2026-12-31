<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaMerger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests that JSON:API follows the same rules as the pages.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaJsonApiTest extends IdeasKernelTestBase {

  private const URL = '/jsonapi/idea/idea';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['file', 'jsonapi', 'serialization'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
  }

  /**
   * Tests reading.
   */
  public function testRead(): void {
    $visible = $this->createIdea('Visible');
    $hidden = $this->createIdea('Hidden');
    $hidden->setUnpublished()->save();
    $merged = $this->createIdea('Merged');
    $into_hidden = $this->createIdea('Into hidden');
    $merger = $this->container->get(IdeaMerger::class);
    $merger->merge($merged, $visible);
    $merger->merge($into_hidden, $hidden);
    $this->votes()->add($visible, $this->member);

    // Moderators first: their answer must not be cached for others.
    $this->setCurrentUser($this->moderator);
    $this->assertEqualsCanonicalizing(['Visible', 'Hidden', 'Merged', 'Into hidden'], $this->getTitles());
    $this->assertSame(['Hidden'], $this->getTitles(['filter' => ['title' => 'Hidden']]));

    $this->setCurrentUser($this->author);
    foreach ([[], ['sort' => 'title'], ['filter' => ['title' => ['operator' => '<>', 'value' => 'x']]]] as $query) {
      $this->assertSame(['Visible'], $this->getTitles($query));
      $this->assertStringNotContainsString('omitted', $this->request('GET', self::URL, $query)->getContent());
    }
    $this->assertSame([], $this->getTitles(['filter' => ['title' => 'Hidden']]));
    $this->assertSame([], $this->getTitles(['filter' => ['merged_into.title' => 'Hidden']]));

    foreach ([$hidden, $into_hidden] as $idea) {
      $response = $this->request('GET', self::URL . '/' . $idea->uuid());
      $this->assertSame(403, $response->getStatusCode());
      $this->assertStringNotContainsStringIgnoringCase('hidden', $response->getContent());
    }

    // There is no trace of who voted.
    $response = $this->request('GET', self::URL . '/' . $visible->uuid());
    $this->assertSame(200, $response->getStatusCode());
    $this->assertStringNotContainsString($this->member->uuid(), $response->getContent());
    $this->assertStringNotContainsString('vote', $this->request('GET', '/jsonapi')->getContent());
  }

  /**
   * Tests writing.
   */
  public function testWrite(): void {
    $values = ['title' => 'From the app', 'description' => 'Text'];
    foreach ([$this->author, $this->moderator] as $account) {
      $this->setCurrentUser($account);
      $this->assertSame(403, $this->write('POST', $values + ['status' => 'planned']));
      $this->assertSame(403, $this->write('POST', $values + ['published' => FALSE]));
    }
    $this->setCurrentUser($this->createUser(['view ideas']));
    $this->assertSame(403, $this->write('POST', $values));

    $this->setCurrentUser($this->author);
    $this->assertSame(422, $this->write('POST', ['title' => 'No description']));
    $this->assertSame(201, $this->write('POST', $values));
    $idea = Idea::load(1);
    $this->assertEquals($this->author->id(), $idea->getOwnerId());
    $this->assertTrue($idea->isPublished());

    $this->assertSame(200, $this->write('PATCH', ['title' => 'Changed'], $idea));
    $this->assertSame(403, $this->write('PATCH', ['status' => 'done'], $idea));
    $this->assertSame(403, $this->write('PATCH', ['published' => FALSE], $idea));
    $this->assertSame(403, $this->write('DELETE', [], $idea));
    $this->setCurrentUser($this->member);
    $this->assertSame(403, $this->write('PATCH', ['title' => 'Not mine'], $idea));

    // Moderators change everything, but merging is more than setting a field.
    $this->setCurrentUser($this->moderator);
    $other = $this->createIdea('Other');
    $merged_into = ['merged_into' => ['data' => ['type' => 'idea--idea', 'id' => $other->uuid()]]];
    $this->assertSame(403, $this->write('PATCH', [], $idea, $merged_into));
    $this->assertSame(422, $this->write('PATCH', ['status' => 'nonsense'], $idea));
    $this->assertSame(200, $this->write('PATCH', ['status' => 'planned'], $idea));

    $this->setCurrentUser($this->author);
    $this->assertSame(403, $this->write('PATCH', ['title' => 'Too late'], $idea));
    $this->assertSame('Changed', $this->reload($idea)->label());
  }

  /**
   * Gets the titles in the collection.
   */
  private function getTitles(array $query = []): array {
    $response = $this->request('GET', self::URL, $query);
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    return array_map(fn ($item) => $item['attributes']['title'], Json::decode($response->getContent())['data']);
  }

  /**
   * Sends an idea.
   */
  private function write(string $method, array $attributes, ?Idea $idea = NULL, array $relationships = []): int {
    $data = array_filter([
      'type' => 'idea--idea',
      'id' => $idea?->uuid(),
      'attributes' => $attributes,
      'relationships' => $relationships,
    ]);
    return $this->request($method, self::URL . ($idea ? '/' . $idea->uuid() : ''), [], ['data' => $data])->getStatusCode();
  }

  /**
   * Sends a request as the current user.
   */
  private function request(string $method, string $path, array $query = [], array $body = []): Response {
    $this->resetRequestState();
    $url = $path . ($query ? '?' . http_build_query($query) : '');
    $request = Request::create($url, $method, content: $body ? Json::encode($body) : NULL);
    $request->headers->set('Accept', 'application/vnd.api+json');
    if ($body) {
      $request->headers->set('Content-Type', 'application/vnd.api+json');
    }
    return $this->container->get('http_kernel')->handle($request);
  }

}
