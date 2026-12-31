<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\ideas\Entity\Idea;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that the rules for ideas also apply to the mobile app.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaJsonApiTest extends IdeasKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['jsonapi', 'serialization', 'file'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installConfig(['jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Tests reading.
   */
  public function testRead(): void {
    $idea = $this->createIdea('Visible');
    $hidden = $this->createIdea('Secret plan', ['status' => 0]);
    $merged = $this->createIdea('Merged');
    $this->vote($idea, $this->member);
    $this->merge($merged, $hidden);

    foreach ([new AnonymousUserSession(), $this->author, $this->member] as $account) {
      [, $document, $content] = $this->request($account, 'GET', '');
      $this->assertSame([$idea->uuid()], array_column($document['data'], 'id'));
      $this->assertSame(1, $document['data'][0]['attributes']['votes']);
      $this->assertStringNotContainsString($hidden->uuid(), $content);

      foreach ([$hidden, $merged] as $other) {
        [$status, , $content] = $this->request($account, 'GET', '/' . $other->uuid());
        $this->assertSame(403, $status);
        $this->assertStringNotContainsString('Secret plan', $content);
      }

      // Filters do not find hidden ideas either.
      [$status, $document] = $this->request($account, 'GET', '?filter[title]=Secret%20plan');
      $this->assertSame(200, $status);
      $this->assertSame([], $document['data']);
      $this->assertArrayNotHasKey('meta', $document);
      [$status] = $this->request($account, 'GET', '?filter[merged_into.title]=Secret%20plan');
      $this->assertSame(403, $status);
    }

    [, $document] = $this->request($this->member, 'GET', '?filter[state]=open');
    $this->assertCount(1, $document['data']);
    // The number is up to date after a vote.
    $this->vote($idea, $this->author);
    [, $document] = $this->request($this->member, 'GET', '/' . $idea->uuid());
    $this->assertSame(2, $document['data']['attributes']['votes']);
    $this->assertArrayNotHasKey('merged_into', $document['data']['relationships']);

    [, $document] = $this->request($this->moderator, 'GET', '');
    $this->assertCount(3, $document['data']);
  }

  /**
   * Tests writing.
   */
  public function testWrite(): void {
    $attributes = ['title' => 'From the app', 'description' => 'Text'];
    [$status] = $this->request(new AnonymousUserSession(), 'POST', '', ['attributes' => $attributes]);
    $this->assertSame(403, $status);
    [$status] = $this->request($this->author, 'POST', '', ['attributes' => ['title' => 'No description']]);
    $this->assertSame(422, $status);
    foreach (['state' => 'done', 'status' => FALSE, 'votes' => 5, 'created' => '2030-01-01T00:00:00+00:00'] as $name => $value) {
      [$status] = $this->request($this->author, 'POST', '', ['attributes' => $attributes + [$name => $value]]);
      $this->assertSame(403, $status, $name);
    }
    $this->assertEmpty(Idea::loadMultiple());

    [$status, $document] = $this->request($this->author, 'POST', '', ['attributes' => $attributes]);
    $this->assertSame(201, $status);
    $uuid = $document['data']['id'];
    $idea = Idea::load($document['data']['attributes']['drupal_internal__id']);
    $this->assertSame($this->author->id(), $idea->getOwnerId());
    $this->assertTrue($idea->isPublished());

    $patch = ['id' => $uuid, 'attributes' => ['title' => 'Changed']];
    [$status] = $this->request($this->member, 'PATCH', '/' . $uuid, $patch);
    $this->assertSame(403, $status);
    [$status] = $this->request($this->author, 'PATCH', '/' . $uuid, $patch);
    $this->assertSame(200, $status);
    $this->assertSame('Changed', $this->reload($idea)->label());

    foreach (['state' => 'planned', 'status' => FALSE] as $name => $value) {
      $patch = ['id' => $uuid, 'attributes' => [$name => $value]];
      [$status] = $this->request($this->author, 'PATCH', '/' . $uuid, $patch);
      $this->assertSame(403, $status, $name);
    }
    foreach ([$this->author, $this->moderator] as $account) {
      $other = $this->createIdea('Other');
      $patch = [
        'id' => $uuid,
        'relationships' => ['merged_into' => ['data' => ['type' => 'idea--idea', 'id' => $other->uuid()]]],
      ];
      [$status] = $this->request($account, 'PATCH', '/' . $uuid, $patch);
      $this->assertSame(403, $status);
      $this->assertFalse($this->reload($idea)->isMerged());
    }

    $patch = ['id' => $uuid, 'attributes' => ['state' => 'planned']];
    [$status] = $this->request($this->moderator, 'PATCH', '/' . $uuid, $patch);
    $this->assertSame(200, $status);
    $patch = ['id' => $uuid, 'attributes' => ['title' => 'Too late']];
    [$status] = $this->request($this->author, 'PATCH', '/' . $uuid, $patch);
    $this->assertSame(403, $status);
    [$status] = $this->request($this->author, 'DELETE', '/' . $uuid);
    $this->assertSame(403, $status);
    $this->assertSame('Changed', $this->reload($idea)->label());
  }

  /**
   * Sends a request to the JSON:API resource of the ideas.
   *
   * @return array
   *   The status code, the decoded document and the raw content.
   */
  protected function request(AccountInterface $account, string $method, string $path, ?array $data = NULL): array {
    $this->setCurrentUser($account);
    $this->resetStaticCaches();
    $content = $data ? Json::encode(['data' => ['type' => 'idea--idea'] + $data]) : NULL;
    $request = Request::create('/jsonapi/idea/idea' . $path, $method, server: [
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ], content: $content);
    $response = $this->container->get('http_kernel')->handle($request);
    $content = (string) $response->getContent();
    return [$response->getStatusCode(), Json::decode($content), $content];
  }

}
