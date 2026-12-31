<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVotes;
use Drupal\user\UserInterface;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests that the rules hold in JSON:API, which the mobile app uses.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeasJsonApiTest extends IdeasBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['basic_auth', 'jsonapi'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
  }

  /**
   * Hidden ideas cannot be read, found or guessed.
   */
  public function testReading(): void {
    $shown = $this->createIdea('Dark mode', [], 2);
    $hidden = $this->createIdea('Secret plan', ['published' => FALSE]);

    foreach ([NULL, $this->user] as $account) {
      $response = $this->request('GET', '', $account);
      $this->assertSame(200, $response->getStatusCode());
      $body = (string) $response->getBody();
      $this->assertStringNotContainsString('Secret plan', $body);
      $this->assertStringNotContainsString($hidden->uuid(), $body);
      $data = Json::decode($body)['data'];
      $this->assertCount(1, $data);
      $this->assertSame(2, $data[0]['attributes']['votes']);

      $response = $this->request('GET', '/' . $hidden->uuid(), $account);
      // Basic authentication asks anonymous visitors to log in.
      $this->assertSame($account ? 403 : 401, $response->getStatusCode());
      $this->assertStringNotContainsString('Secret plan', (string) $response->getBody());

      $response = $this->request('GET', '?filter[title]=Secret%20plan', $account);
      $this->assertStringNotContainsString($hidden->uuid(), (string) $response->getBody());
      $response = $this->request('GET', '?filter[title]=Dark%20mode', $account);
      $this->assertCount(1, Json::decode((string) $response->getBody())['data']);
    }

    $response = $this->request('GET', '', $this->moderator);
    $this->assertCount(2, Json::decode((string) $response->getBody())['data']);

    // The number is up to date here too.
    \Drupal::service(IdeaVotes::class)->add((int) $shown->id(), 7);
    $response = $this->request('GET', '/' . $shown->uuid());
    $this->assertSame(3, Json::decode((string) $response->getBody())['data']['attributes']['votes']);
  }

  /**
   * A merged idea does not give away a hidden target.
   */
  public function testMergedIdea(): void {
    $idea = $this->createIdea('Dark mode');
    $target = $this->createIdea('Night mode');
    \Drupal::service(IdeaVotes::class)->merge($idea, $target);
    $path = '/' . $idea->uuid() . '?include=merged_into';
    $this->assertStringContainsString('Night mode', (string) $this->request('GET', $path)->getBody());
    $target->setUnpublished()->save();
    $body = (string) $this->request('GET', '/' . $idea->uuid())->getBody();
    $this->assertStringContainsString('Dark mode', $body);
    $this->assertStringNotContainsString($target->uuid(), $body);
  }

  /**
   * Writing follows the same rules as the forms.
   */
  public function testWriting(): void {
    $text = ['title' => 'Dark mode', 'description' => 'For the night.'];
    $this->assertSame(403, $this->write('POST', $text, $this->moderator, NULL, ['votes' => 99])->getStatusCode());
    $this->assertSame(403, $this->write('POST', $text, $this->user, NULL, ['status' => 'planned'])->getStatusCode());
    $created = ['created' => '2040-01-01T00:00:00+00:00'];
    $this->assertSame(403, $this->write('POST', $text, $this->user, NULL, $created)->getStatusCode());
    $this->assertSame(403, $this->write('POST', $text, $this->drupalCreateUser(['view ideas']))->getStatusCode());
    $this->assertSame(422, $this->write('POST', ['title' => 'No description'], $this->user)->getStatusCode());

    $this->assertSame(201, $this->write('POST', $text, $this->user)->getStatusCode());
    $other = $this->drupalCreateUser(['view ideas', 'create ideas']);
    $idea = Idea::load(1);
    $this->assertEquals($this->user->id(), $idea->getOwnerId());
    $this->assertTrue($idea->isPublished());
    $this->assertSame('open', $idea->getStatus()->value);

    $this->assertSame(200, $this->write('PATCH', ['title' => 'Night mode'], $this->user, $idea)->getStatusCode());
    $this->assertSame(403, $this->write('PATCH', ['title' => 'Mine'], $other, $idea)->getStatusCode());
    $this->assertSame(403, $this->write('PATCH', ['status' => 'done'], $this->user, $idea)->getStatusCode());
    $this->assertSame(403, $this->write('PATCH', ['published' => FALSE], $this->user, $idea)->getStatusCode());
    $this->assertSame(403, $this->request('DELETE', '/' . $idea->uuid(), $this->user)->getStatusCode());
    $this->assertSame(422, $this->write('PATCH', ['status' => 'nonsense'], $this->moderator, $idea)->getStatusCode());
    $this->assertSame(200, $this->write('PATCH', ['status' => 'done'], $this->moderator, $idea)->getStatusCode());
    $this->assertSame(403, $this->write('PATCH', ['title' => 'Too late'], $this->user, $idea)->getStatusCode());

    $idea = \Drupal::entityTypeManager()->getStorage('idea')->loadUnchanged(1);
    $this->assertSame('Night mode', $idea->label());
    $this->assertSame('done', $idea->getStatus()->value);
  }

  /**
   * Writes an idea.
   */
  protected function write(string $method, array $attributes, UserInterface $account, ?Idea $idea = NULL, array $more = []): ResponseInterface {
    $data = ['type' => 'idea--idea', 'attributes' => $attributes + $more];
    if ($idea) {
      $data['id'] = $idea->uuid();
    }
    return $this->request($method, $idea ? '/' . $idea->uuid() : '', $account, ['data' => $data]);
  }

  /**
   * Sends a request to the resource of the ideas.
   */
  protected function request(string $method, string $path, ?UserInterface $account = NULL, ?array $body = NULL): ResponseInterface {
    // A cache tag is invalidated once per request, but this test is one long
    // request for the site.
    $this->refreshVariables();
    $options = [
      RequestOptions::HTTP_ERRORS => FALSE,
      RequestOptions::HEADERS => [
        'Accept' => 'application/vnd.api+json',
        'Content-Type' => 'application/vnd.api+json',
      ],
    ];
    if ($account) {
      $options[RequestOptions::AUTH] = [$account->getAccountName(), $account->passRaw];
    }
    if ($body) {
      $options[RequestOptions::BODY] = Json::encode($body);
    }
    return $this->getHttpClient()->request($method, $this->buildUrl('/jsonapi/idea/idea') . $path, $options);
  }

}
