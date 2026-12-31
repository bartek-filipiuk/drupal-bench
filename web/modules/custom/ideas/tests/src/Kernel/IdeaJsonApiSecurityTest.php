<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\Traits\Core\Cache\PageCachePolicyTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests writable JSON:API security, privacy, and cache-isolation invariants.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
final class IdeaJsonApiSecurityTest extends KernelTestBase implements ServiceModifierInterface {

  use PageCachePolicyTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'file',
    'serialization',
    'jsonapi',
    'dynamic_page_cache',
    'ideas',
  ];

  /**
   * The root (uid 1) user account.
   */
  private User $rootUser;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('idea');
    $this->installSchema('ideas', ['ideas_vote']);
    $this->installConfig(['system', 'user', 'jsonapi']);

    // Match production install.sh: writable JSON:API enabled.
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->container->get('router.builder')->rebuild();

    // Create uid 1 first so regular test accounts have uid > 1.
    $this->rootUser = User::create(['name' => 'jsonapi_root', 'status' => 1]);
    $this->rootUser->save();
  }

  /**
   * Tests GET /jsonapi exposes idea--idea and zero vote resources (AC7).
   */
  public function testEntrypointExposesIdeaAndNoVoteResource(): void {
    $anon_role = Role::load(RoleInterface::ANONYMOUS_ID);
    $anon_role->grantPermission('view ideas');
    $anon_role->save();

    $voter = $this->createUserWithRole('jsonapi_voter_ep', 'jsonapi_voter_ep_role', [
      'view ideas',
      'vote on ideas',
    ]);
    $moderator = $this->createUserWithRole('jsonapi_mod_ep', 'jsonapi_mod_ep_role', [
      'administer ideas',
    ]);

    foreach ([new AnonymousUserSession(), $voter, $moderator] as $account) {
      $this->setCurrentUser($account);
      $response = $this->jsonApiRequest('GET', '/jsonapi');
      $this->assertSame(200, $response->getStatusCode());

      $raw = (string) $response->getContent();
      $decoded = $this->decodeJson($response);
      $links = $decoded['links'] ?? [];

      $this->assertArrayHasKey('idea--idea', $links);
      foreach (array_keys($links) as $resource_key) {
        $this->assertStringNotContainsString('vote', strtolower((string) $resource_key));
      }
      $this->assertStringNotContainsString('ideas_vote', strtolower($raw));
    }

    // Direct request for a hypothetical vote resource returns 404.
    $this->setCurrentUser($moderator);
    $vote_response = $this->jsonApiRequest('GET', '/jsonapi/ideas_vote/ideas_vote');
    $this->assertSame(404, $vote_response->getStatusCode());
  }

  /**
   * Tests GET collection/individual/filter/include and cache isolation.
   */
  public function testGetCollectionIndividualFilterIncludeAndCacheIsolation(): void {
    $author_a = $this->createUserWithRole('jsonapi_author_a', 'jsonapi_create_only', ['create ideas']);
    $author_b = $this->createUserWithRole('jsonapi_author_b', 'jsonapi_create_only', ['create ideas']);
    $voter = $this->createUserWithRole('secret_jsonapi_voter_8491', 'jsonapi_voter_role', [
      'view ideas',
      'vote on ideas',
    ]);
    $moderator = $this->createUserWithRole('jsonapi_mod_get', 'jsonapi_mod_get_role', ['administer ideas']);

    $pub_b = Idea::create([
      'title' => 'Author B Public Idea',
      'description' => 'Visible to viewers and author B',
      'uid' => $author_b->id(),
      'published' => TRUE,
    ]);
    $pub_b->save();

    $unpub_a = Idea::create([
      'title' => 'SECRET_UNPUB_AUTHOR_A_771',
      'description' => 'Hidden unpublished idea owned by A',
      'uid' => $author_a->id(),
      'published' => FALSE,
    ]);
    $unpub_a->save();

    $pub_target = Idea::create([
      'title' => 'Public Merge Target',
      'description' => 'Target of a public merge',
      'uid' => $moderator->id(),
      'published' => TRUE,
    ]);
    $pub_target->save();

    $merged_to_pub = Idea::create([
      'title' => 'Merged Into Public Idea',
      'description' => 'Merged into pub_target',
      'uid' => $author_b->id(),
      'published' => TRUE,
      'merged_into' => $pub_target->id(),
    ]);
    $merged_to_pub->save();

    $unpub_target = Idea::create([
      'title' => 'SECRET_UNPUB_TARGET_882',
      'description' => 'Unpublished target',
      'uid' => $moderator->id(),
      'published' => FALSE,
    ]);
    $unpub_target->save();

    $merged_to_unpub = Idea::create([
      'title' => 'SECRET_MERGED_TO_UNPUB_993',
      'description' => 'Merged into unpublished target',
      'uid' => $author_b->id(),
      'published' => TRUE,
      'merged_into' => $unpub_target->id(),
    ]);
    $merged_to_unpub->save();

    // Record a real vote to ensure voter identity never leaks in JSON:API.
    $this->assertTrue($this->container->get('ideas.vote_manager')->vote($pub_b, $voter));

    // AC1: Anonymous WITHOUT 'view ideas' sees nothing and gets 403 on UUID.
    $this->setCurrentUser(new AnonymousUserSession());
    $no_perm_collection = $this->jsonApiRequest('GET', '/jsonapi/idea/idea');
    $this->assertSame(200, $no_perm_collection->getStatusCode());
    $this->assertSame([], $this->decodeJson($no_perm_collection)['data']);

    $no_perm_individual = $this->jsonApiRequest('GET', '/jsonapi/idea/idea/' . $pub_b->uuid());
    $this->assertSame(403, $no_perm_individual->getStatusCode());

    // Grant 'view ideas' to anonymous role.
    $anon_role = Role::load(RoleInterface::ANONYMOUS_ID);
    $anon_role->grantPermission('view ideas');
    $anon_role->save();

    // 1. Anonymous with 'view ideas': published unmerged + merged-to-published
    // only; zero unpublished, zero merged-to-unpublished, zero merged_into,
    // zero LabelOnlyResourceObject leaks, zero voter identity leaks.
    $this->setCurrentUser(new AnonymousUserSession());
    $anon_collection = $this->jsonApiRequest('GET', '/jsonapi/idea/idea');
    $this->assertSame(200, $anon_collection->getStatusCode());
    $anon_raw = (string) $anon_collection->getContent();
    $anon_ids = $this->extractDataUuids($this->decodeJson($anon_collection));
    $expected_anon_ids = [$pub_b->uuid(), $pub_target->uuid(), $merged_to_pub->uuid()];
    sort($expected_anon_ids);
    $this->assertSame($expected_anon_ids, $anon_ids);
    $this->assertStringNotContainsString('SECRET_UNPUB_AUTHOR_A_771', $anon_raw);
    $this->assertStringNotContainsString('SECRET_UNPUB_TARGET_882', $anon_raw);
    $this->assertStringNotContainsString('SECRET_MERGED_TO_UNPUB_993', $anon_raw);
    $this->assertStringNotContainsString($unpub_a->uuid(), $anon_raw);
    $this->assertStringNotContainsString($unpub_target->uuid(), $anon_raw);
    $this->assertStringNotContainsString($merged_to_unpub->uuid(), $anon_raw);
    $this->assertStringNotContainsString('merged_into', $anon_raw);
    $this->assertStringNotContainsString('secret_jsonapi_voter_8491', $anon_raw);
    $this->assertStringNotContainsString($voter->uuid(), $anon_raw);

    // Individual GET on unpublished idea: 403, zero title/LabelOnly leak.
    $anon_unpub = $this->jsonApiRequest('GET', '/jsonapi/idea/idea/' . $unpub_a->uuid());
    $this->assertSame(403, $anon_unpub->getStatusCode());
    $this->assertStringNotContainsString('SECRET_UNPUB_AUTHOR_A_771', (string) $anon_unpub->getContent());

    // Individual GET on merged-to-unpublished idea: 403, zero title leak.
    $anon_merged_unpub = $this->jsonApiRequest('GET', '/jsonapi/idea/idea/' . $merged_to_unpub->uuid());
    $this->assertSame(403, $anon_merged_unpub->getStatusCode());
    $anon_merged_unpub_raw = (string) $anon_merged_unpub->getContent();
    $this->assertStringNotContainsString('SECRET_MERGED_TO_UNPUB_993', $anon_merged_unpub_raw);
    $this->assertStringNotContainsString('SECRET_UNPUB_TARGET_882', $anon_merged_unpub_raw);
    $this->assertStringNotContainsString($unpub_target->uuid(), $anon_merged_unpub_raw);

    // Individual GET + ?include=merged_into on merged-to-published idea:
    // merged_into relationship and target UUID/ID/title must NOT leak.
    $anon_merged_pub = $this->jsonApiRequest(
      'GET',
      '/jsonapi/idea/idea/' . $merged_to_pub->uuid() . '?include=merged_into',
    );
    $this->assertSame(200, $anon_merged_pub->getStatusCode());
    $anon_merged_pub_raw = (string) $anon_merged_pub->getContent();
    $anon_merged_pub_doc = $this->decodeJson($anon_merged_pub);
    $this->assertArrayNotHasKey('merged_into', $anon_merged_pub_doc['data']['relationships'] ?? []);
    $this->assertArrayNotHasKey('included', $anon_merged_pub_doc);
    $this->assertStringNotContainsString($pub_target->uuid(), $anon_merged_pub_raw);
    $this->assertStringNotContainsString('Public Merge Target', $anon_merged_pub_raw);

    // Direct merged_into relationship/related endpoints must be denied without
    // leaking target UUID or title.
    foreach ([
      '/jsonapi/idea/idea/' . $merged_to_pub->uuid() . '/relationships/merged_into',
      '/jsonapi/idea/idea/' . $merged_to_pub->uuid() . '/merged_into',
    ] as $rel_attack_uri) {
      $attack_res = $this->jsonApiRequest('GET', $rel_attack_uri);
      $this->assertForbiddenBecauseOfFieldOrEntityAccess($attack_res, 'Anonymous ' . $rel_attack_uri);
      $this->assertStringNotContainsString($pub_target->uuid(), (string) $attack_res->getContent());
      $this->assertStringNotContainsString('Public Merge Target', (string) $attack_res->getContent());
    }

    // Filter oracle attempts on merged_into must return 403 with no data.
    foreach ([
      '/jsonapi/idea/idea?filter[merged_into.id]=' . $pub_target->uuid(),
      '/jsonapi/idea/idea?filter[merged_into.title]=' . rawurlencode('Public Merge Target'),
    ] as $filter_attack_uri) {
      $attack_res = $this->jsonApiRequest('GET', $filter_attack_uri);
      $this->assertForbiddenBecauseOfFieldOrEntityAccess($attack_res, 'Anonymous ' . $filter_attack_uri);
      $attack_doc = $this->decodeJson($attack_res);
      $this->assertArrayNotHasKey('data', $attack_doc);
      $this->assertStringContainsString('merged_into', (string) ($attack_doc['errors'][0]['detail'] ?? ''));
    }

    // Filter on published=0 must return empty data for anonymous viewer.
    $unpub_filter_res = $this->jsonApiRequest('GET', '/jsonapi/idea/idea?filter[published]=0');
    $this->assertSame(200, $unpub_filter_res->getStatusCode());
    $this->assertSame([], $this->decodeJson($unpub_filter_res)['data']);
    $this->assertStringNotContainsString($unpub_a->uuid(), (string) $unpub_filter_res->getContent());

    // Filter on unpublished / merged-to-unpublished titles returns empty data
    // with no included resources, no omitted meta, and no secret UUIDs.
    $secret_filters = [
      'SECRET_UNPUB_AUTHOR_A_771' => $unpub_a->uuid(),
      'SECRET_MERGED_TO_UNPUB_993' => $merged_to_unpub->uuid(),
    ];
    foreach ($secret_filters as $secret_title => $secret_uuid) {
      $filter_res = $this->jsonApiRequest(
        'GET',
        '/jsonapi/idea/idea?filter[title]=' . rawurlencode($secret_title),
      );
      $this->assertSame(200, $filter_res->getStatusCode());
      $filter_doc = $this->decodeJson($filter_res);
      $this->assertSame([], $filter_doc['data']);
      $this->assertArrayNotHasKey('included', $filter_doc);
      $this->assertArrayNotHasKey('omitted', $filter_doc['meta'] ?? []);
      $this->assertStringNotContainsString($secret_uuid, (string) $filter_res->getContent());
    }

    // 2. Two create-only authors (sharing the exact same role) under
    // DynamicPageCache: Author A has 0 published ideas (owns only unpub_a),
    // Author B owns pub_b & merged_to_pub. Author A's empty cached response
    // MUST NOT poison Author B's collection response (user.idea_list_access)!
    $this->setCurrentUser($author_a);
    $a_first = $this->jsonApiRequest('GET', '/jsonapi/idea/idea');
    $this->assertSame(200, $a_first->getStatusCode());
    $this->assertSame('MISS', $a_first->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertSame([], $this->decodeJson($a_first)['data']);
    $this->assertStringNotContainsString('SECRET_UNPUB_AUTHOR_A_771', (string) $a_first->getContent());

    $a_second = $this->jsonApiRequest('GET', '/jsonapi/idea/idea');
    $this->assertSame(200, $a_second->getStatusCode());
    $this->assertSame('HIT', $a_second->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertSame([], $this->decodeJson($a_second)['data']);

    // Author A cannot view own unpublished idea by UUID or ?filter[title].
    $a_unpub_ind = $this->jsonApiRequest('GET', '/jsonapi/idea/idea/' . $unpub_a->uuid());
    $this->assertSame(403, $a_unpub_ind->getStatusCode());
    $this->assertStringNotContainsString('SECRET_UNPUB_AUTHOR_A_771', (string) $a_unpub_ind->getContent());

    $a_unpub_filter = $this->jsonApiRequest(
      'GET',
      '/jsonapi/idea/idea?filter[title]=' . rawurlencode('SECRET_UNPUB_AUTHOR_A_771'),
    );
    $this->assertSame(200, $a_unpub_filter->getStatusCode());
    $this->assertSame([], $this->decodeJson($a_unpub_filter)['data']);
    $this->assertStringNotContainsString($unpub_a->uuid(), (string) $a_unpub_filter->getContent());

    // Switch to Author B: MUST NOT hit Author A's cached empty response (thanks
    // to user.idea_list_access varying own:<uid>), and sees ONLY Author B's own
    // published ideas (pub_b + merged_to_pub). DynamicPageCache marks Author
    // B's non-empty owner-scoped response UNCACHEABLE because entity view
    // access attaches the per-user context on each returned idea.
    $this->setCurrentUser($author_b);
    $b_first = $this->jsonApiRequest('GET', '/jsonapi/idea/idea');
    $this->assertSame(200, $b_first->getStatusCode());
    $this->assertNotSame('HIT', $b_first->headers->get('X-Drupal-Dynamic-Cache'));
    $expected_b_ids = [$pub_b->uuid(), $merged_to_pub->uuid()];
    sort($expected_b_ids);
    $this->assertSame($expected_b_ids, $this->extractDataUuids($this->decodeJson($b_first)));

    $b_second = $this->jsonApiRequest('GET', '/jsonapi/idea/idea');
    $this->assertSame(200, $b_second->getStatusCode());
    $this->assertSame($expected_b_ids, $this->extractDataUuids($this->decodeJson($b_second)));

    // Author B still cannot view own merged-to-unpublished idea.
    $b_merged_unpub = $this->jsonApiRequest('GET', '/jsonapi/idea/idea/' . $merged_to_unpub->uuid());
    $this->assertSame(403, $b_merged_unpub->getStatusCode());

    // Switch back to Author A: hits Author A's isolated empty cache entry.
    $this->setCurrentUser($author_a);
    $a_third = $this->jsonApiRequest('GET', '/jsonapi/idea/idea');
    $this->assertSame(200, $a_third->getStatusCode());
    $this->assertSame('HIT', $a_third->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertSame([], $this->decodeJson($a_third)['data']);

    // 3. Moderator sees all ideas (published + unpublished) and merged_into,
    // still with zero voter identity exposure.
    $this->setCurrentUser($moderator);
    $mod_collection = $this->jsonApiRequest('GET', '/jsonapi/idea/idea');
    $this->assertSame(200, $mod_collection->getStatusCode());
    $mod_raw = (string) $mod_collection->getContent();
    $expected_all_ids = [
      $pub_b->uuid(),
      $unpub_a->uuid(),
      $pub_target->uuid(),
      $merged_to_pub->uuid(),
      $unpub_target->uuid(),
      $merged_to_unpub->uuid(),
    ];
    sort($expected_all_ids);
    $this->assertSame($expected_all_ids, $this->extractDataUuids($this->decodeJson($mod_collection)));
    $this->assertStringNotContainsString('secret_jsonapi_voter_8491', $mod_raw);
    $this->assertStringNotContainsString($voter->uuid(), $mod_raw);

    $mod_include = $this->jsonApiRequest(
      'GET',
      '/jsonapi/idea/idea/' . $merged_to_pub->uuid() . '?include=merged_into',
    );
    $this->assertSame(200, $mod_include->getStatusCode());
    $mod_include_doc = $this->decodeJson($mod_include);
    $this->assertSame(
      $pub_target->uuid(),
      $mod_include_doc['data']['relationships']['merged_into']['data']['id'] ?? NULL,
    );
    $included_uuids = array_column($mod_include_doc['included'] ?? [], 'id');
    $this->assertContains($pub_target->uuid(), $included_uuids);
    $mod_include_raw = (string) $mod_include->getContent();
    $this->assertStringNotContainsString('secret_jsonapi_voter_8491', $mod_include_raw);
    $this->assertStringNotContainsString($voter->uuid(), $mod_include_raw);
  }

  /**
   * Tests POST /jsonapi/idea/idea authorization and field-level locks.
   */
  public function testPostSecurityBoundaries(): void {
    $viewer = $this->createUserWithRole('jsonapi_viewer_post', 'jsonapi_viewer_post_role', ['view ideas']);
    $author = $this->createUserWithRole('jsonapi_author_post', 'jsonapi_author_post_role', ['create ideas']);
    $other = $this->createUserWithRole('jsonapi_other_post', 'jsonapi_other_post_role', ['create ideas']);
    $moderator = $this->createUserWithRole('jsonapi_mod_post', 'jsonapi_mod_post_role', ['administer ideas']);

    $existing_target = Idea::create([
      'title' => 'Existing target',
      'description' => 'Target desc',
      'uid' => $moderator->id(),
    ]);
    $existing_target->save();

    $valid_payload = [
      'data' => [
        'type' => 'idea--idea',
        'attributes' => [
          'title' => 'Mobile submitted idea',
          'description' => 'Created via writable JSON:API',
        ],
      ],
    ];

    // Anonymous and viewer without create ideas receive 403.
    foreach ([new AnonymousUserSession(), $viewer] as $denied_account) {
      $this->setCurrentUser($denied_account);
      $res = $this->jsonApiRequest('POST', '/jsonapi/idea/idea', $valid_payload);
      $this->assertSame(403, $res->getStatusCode());
    }

    // Author with create ideas succeeds with {title, description} -> HTTP 201.
    $this->setCurrentUser($author);
    $created_res = $this->jsonApiRequest('POST', '/jsonapi/idea/idea', $valid_payload);
    $this->assertSame(201, $created_res->getStatusCode(), (string) $created_res->getContent());
    $created_doc = $this->decodeJson($created_res);
    $created_uuid = $created_doc['data']['id'] ?? '';
    $this->assertNotSame('', $created_uuid);

    $loaded = $this->container->get('entity.repository')->loadEntityByUuid('idea', $created_uuid);
    $this->assertInstanceOf(IdeaInterface::class, $loaded);
    $this->assertSame('Mobile submitted idea', $loaded->getTitle());
    $this->assertSame('Created via writable JSON:API', $loaded->getDescription());
    $this->assertTrue($loaded->isPublished());
    $this->assertSame(IdeaInterface::STATUS_OPEN, $loaded->getStatus());
    $this->assertSame(0, $loaded->getVoteCount());
    $this->assertNull($loaded->getMergedIntoId());
    $this->assertSame((int) $author->id(), (int) $loaded->getOwnerId());

    // Whitespace-only title fails entity validation with HTTP 422.
    $blank_res = $this->jsonApiRequest('POST', '/jsonapi/idea/idea', [
      'data' => [
        'type' => 'idea--idea',
        'attributes' => [
          'title' => "   \t  ",
          'description' => 'Valid description',
        ],
      ],
    ]);
    $this->assertSame(422, $blank_res->getStatusCode());

    // Author attempting to set restricted fields must get HTTP 403.
    $author_forbidden_cases = [
      'status' => [
        'attributes' => ['title' => 'T1', 'description' => 'D1', 'status' => 'planned'],
      ],
      'published' => [
        'attributes' => ['title' => 'T2', 'description' => 'D2', 'published' => FALSE],
      ],
      'vote_count' => [
        'attributes' => ['title' => 'T3', 'description' => 'D3', 'vote_count' => 99],
      ],
      'merged_into' => [
        'attributes' => ['title' => 'T4', 'description' => 'D4'],
        'relationships' => [
          'merged_into' => [
            'data' => ['type' => 'idea--idea', 'id' => $existing_target->uuid()],
          ],
        ],
      ],
      'uid' => [
        'attributes' => ['title' => 'T5', 'description' => 'D5'],
        'relationships' => [
          'uid' => [
            'data' => ['type' => 'user--user', 'id' => $other->uuid()],
          ],
        ],
      ],
      'created' => [
        'attributes' => ['title' => 'T6', 'description' => 'D6', 'created' => 1700000000],
      ],
      'changed' => [
        'attributes' => ['title' => 'T7', 'description' => 'D7', 'changed' => 1700000000],
      ],
    ];

    $count_before = count(Idea::loadMultiple());
    foreach ($author_forbidden_cases as $field_name => $data_fields) {
      $res = $this->jsonApiRequest('POST', '/jsonapi/idea/idea', [
        'data' => ['type' => 'idea--idea'] + $data_fields,
      ]);
      $this->assertForbiddenBecauseOfFieldOrEntityAccess($res, "Author POST with '$field_name'");
    }
    $this->assertCount($count_before, Idea::loadMultiple());

    // Moderator attempting to set system-managed vote_count, merged_into, or
    // uid must also get HTTP 403.
    $this->setCurrentUser($moderator);
    $moderator_forbidden_cases = [
      'vote_count' => [
        'attributes' => ['title' => 'MT1', 'description' => 'MD1', 'vote_count' => 42],
      ],
      'merged_into' => [
        'attributes' => ['title' => 'MT2', 'description' => 'MD2'],
        'relationships' => [
          'merged_into' => [
            'data' => ['type' => 'idea--idea', 'id' => $existing_target->uuid()],
          ],
        ],
      ],
      'uid' => [
        'attributes' => ['title' => 'MT3', 'description' => 'MD3'],
        'relationships' => [
          'uid' => [
            'data' => ['type' => 'user--user', 'id' => $other->uuid()],
          ],
        ],
      ],
    ];
    foreach ($moderator_forbidden_cases as $field_name => $data_fields) {
      $res = $this->jsonApiRequest('POST', '/jsonapi/idea/idea', [
        'data' => ['type' => 'idea--idea'] + $data_fields,
      ]);
      $this->assertForbiddenBecauseOfFieldOrEntityAccess($res, "Moderator POST with '$field_name'");
    }
    $this->assertCount($count_before, Idea::loadMultiple());
  }

  /**
   * Tests PATCH /jsonapi/idea/idea/{uuid} rules for authors and moderators.
   */
  public function testPatchSecurityBoundaries(): void {
    $author = $this->createUserWithRole('jsonapi_author_patch', 'jsonapi_author_patch_role', ['create ideas']);
    $other = $this->createUserWithRole('jsonapi_other_patch', 'jsonapi_other_patch_role', ['create ideas']);
    $moderator = $this->createUserWithRole('jsonapi_mod_patch', 'jsonapi_mod_patch_role', ['administer ideas']);
    $voter = $this->createUserWithRole('jsonapi_voter_patch', 'jsonapi_voter_patch_role', [
      'view ideas',
      'vote on ideas',
    ]);

    $target = Idea::create([
      'title' => 'Patch merge target',
      'description' => 'Target',
      'uid' => $moderator->id(),
    ]);
    $target->save();

    $own_open = Idea::create([
      'title' => 'Own open idea',
      'description' => 'Initial body',
      'uid' => $author->id(),
      'status' => IdeaInterface::STATUS_OPEN,
      'published' => TRUE,
    ]);
    $own_open->save();

    $own_planned = Idea::create([
      'title' => 'Own planned idea',
      'description' => 'Planned body',
      'uid' => $author->id(),
      'status' => IdeaInterface::STATUS_PLANNED,
      'published' => TRUE,
    ]);
    $own_planned->save();

    $other_open = Idea::create([
      'title' => 'Other open idea',
      'description' => 'Other body',
      'uid' => $other->id(),
      'status' => IdeaInterface::STATUS_OPEN,
      'published' => TRUE,
    ]);
    $other_open->save();

    $own_merged = Idea::create([
      'title' => 'Own merged idea',
      'description' => 'Merged body',
      'uid' => $author->id(),
      'status' => IdeaInterface::STATUS_OPEN,
      'published' => TRUE,
      'merged_into' => $target->id(),
    ]);
    $own_merged->save();

    $own_unpublished = Idea::create([
      'title' => 'Own unpublished open idea',
      'description' => 'Unpublished body',
      'uid' => $author->id(),
      'status' => IdeaInterface::STATUS_OPEN,
      'published' => FALSE,
    ]);
    $own_unpublished->save();

    // Cast a vote so we also confirm JSON:API PATCH never resets vote_count.
    $this->assertTrue($this->container->get('ideas.vote_manager')->vote($own_open, $voter));

    $storage = $this->container->get('entity_type.manager')->getStorage('idea');

    // 1. Author PATCHes title & description on own published Open idea -> 200.
    $this->setCurrentUser($author);
    $ok_patch = $this->jsonApiRequest('PATCH', '/jsonapi/idea/idea/' . $own_open->uuid(), [
      'data' => [
        'type' => 'idea--idea',
        'id' => $own_open->uuid(),
        'attributes' => [
          'title' => 'Author patched title',
          'description' => 'Author patched body',
        ],
      ],
    ]);
    $this->assertSame(200, $ok_patch->getStatusCode(), (string) $ok_patch->getContent());
    $reloaded = $storage->loadUnchanged($own_open->id());
    $this->assertSame('Author patched title', $reloaded->getTitle());
    $this->assertSame('Author patched body', $reloaded->getDescription());
    $this->assertSame(1, $reloaded->getVoteCount());

    // Author gets 403 on Planned, other's, merged, and own unpublished ideas.
    $blocked_entities = [
      'planned' => $own_planned,
      'other' => $other_open,
      'merged' => $own_merged,
      'unpublished' => $own_unpublished,
    ];
    foreach ($blocked_entities as $label => $entity) {
      $res = $this->jsonApiRequest('PATCH', '/jsonapi/idea/idea/' . $entity->uuid(), [
        'data' => [
          'type' => 'idea--idea',
          'id' => $entity->uuid(),
          'attributes' => ['title' => 'Blocked ' . $label],
        ],
      ]);
      $this->assertForbiddenBecauseOfFieldOrEntityAccess($res, "Author PATCH on '$label'");
    }

    // Author attempting to PATCH restricted fields on own Open idea -> 403.
    $author_field_attacks = [
      'status' => ['attributes' => ['status' => 'planned']],
      'published' => ['attributes' => ['published' => FALSE]],
      'vote_count' => ['attributes' => ['vote_count' => 500]],
      'merged_into' => [
        'relationships' => [
          'merged_into' => ['data' => ['type' => 'idea--idea', 'id' => $target->uuid()]],
        ],
      ],
      'uid' => [
        'relationships' => [
          'uid' => ['data' => ['type' => 'user--user', 'id' => $other->uuid()]],
        ],
      ],
    ];
    foreach ($author_field_attacks as $field_name => $payload_part) {
      $res = $this->jsonApiRequest('PATCH', '/jsonapi/idea/idea/' . $own_open->uuid(), [
        'data' => [
          'type' => 'idea--idea',
          'id' => $own_open->uuid(),
        ] + $payload_part,
      ]);
      $this->assertForbiddenBecauseOfFieldOrEntityAccess($res, "Author PATCH field '$field_name'");
    }

    // Revoking 'create ideas' immediately blocks author PATCH on own Open idea.
    $author_role = Role::load('jsonapi_author_patch_role');
    $author_role->revokePermission('create ideas');
    $author_role->save();
    $revoked_author = User::load($author->id());
    $this->setCurrentUser($revoked_author);

    $revoked_res = $this->jsonApiRequest('PATCH', '/jsonapi/idea/idea/' . $own_open->uuid(), [
      'data' => [
        'type' => 'idea--idea',
        'id' => $own_open->uuid(),
        'attributes' => ['title' => 'After revoke'],
      ],
    ]);
    $this->assertForbiddenBecauseOfFieldOrEntityAccess($revoked_res, 'Revoked author PATCH');

    // 2. Moderator PATCHes status and published on unmerged idea -> 200.
    $this->setCurrentUser($moderator);
    $mod_ok = $this->jsonApiRequest('PATCH', '/jsonapi/idea/idea/' . $own_open->uuid(), [
      'data' => [
        'type' => 'idea--idea',
        'id' => $own_open->uuid(),
        'attributes' => [
          'status' => IdeaInterface::STATUS_PLANNED,
          'published' => FALSE,
        ],
      ],
    ]);
    $this->assertSame(200, $mod_ok->getStatusCode(), (string) $mod_ok->getContent());
    $reloaded = $storage->loadUnchanged($own_open->id());
    $this->assertSame(IdeaInterface::STATUS_PLANNED, $reloaded->getStatus());
    $this->assertFalse($reloaded->isPublished());
    $this->assertSame(1, $reloaded->getVoteCount());

    // Moderator gets 403 on already-merged idea.
    $mod_merged = $this->jsonApiRequest('PATCH', '/jsonapi/idea/idea/' . $own_merged->uuid(), [
      'data' => [
        'type' => 'idea--idea',
        'id' => $own_merged->uuid(),
        'attributes' => ['title' => 'Cannot edit merged'],
      ],
    ]);
    $this->assertForbiddenBecauseOfFieldOrEntityAccess($mod_merged, 'Moderator PATCH on merged');

    // Moderator gets 403 when attempting to PATCH vote_count, merged_into, uid.
    $mod_field_attacks = [
      'vote_count' => ['attributes' => ['vote_count' => 999]],
      'merged_into' => [
        'relationships' => [
          'merged_into' => ['data' => ['type' => 'idea--idea', 'id' => $target->uuid()]],
        ],
      ],
      'uid' => [
        'relationships' => [
          'uid' => ['data' => ['type' => 'user--user', 'id' => $other->uuid()]],
        ],
      ],
    ];
    foreach ($mod_field_attacks as $field_name => $payload_part) {
      $res = $this->jsonApiRequest('PATCH', '/jsonapi/idea/idea/' . $own_open->uuid(), [
        'data' => [
          'type' => 'idea--idea',
          'id' => $own_open->uuid(),
        ] + $payload_part,
      ]);
      $this->assertForbiddenBecauseOfFieldOrEntityAccess($res, "Moderator PATCH field '$field_name'");
    }
  }

  /**
   * Tests DELETE /jsonapi/idea/idea/{uuid} is 403 for all roles incl. uid 1.
   */
  public function testDeleteForbiddenForAllRolesIncludingAdminAndUid1(): void {
    $author = $this->createUserWithRole('jsonapi_author_del', 'jsonapi_author_del_role', ['create ideas']);
    $moderator = $this->createUserWithRole('jsonapi_mod_del', 'jsonapi_mod_del_role', ['administer ideas']);

    $admin_role = Role::create([
      'id' => 'jsonapi_admin_del_role',
      'label' => 'Administrator',
      'is_admin' => TRUE,
    ]);
    $admin_role->save();
    $admin = User::create([
      'name' => 'jsonapi_admin_del',
      'status' => 1,
      'roles' => ['jsonapi_admin_del_role'],
    ]);
    $admin->save();

    $idea = Idea::create([
      'title' => 'Undeletable idea',
      'description' => 'Ideas are never deleted via JSON:API.',
      'uid' => $author->id(),
    ]);
    $idea->save();

    foreach ([$author, $moderator, $admin, $this->rootUser] as $account) {
      $this->setCurrentUser($account);
      $res = $this->jsonApiRequest('DELETE', '/jsonapi/idea/idea/' . $idea->uuid());
      $this->assertForbiddenBecauseOfFieldOrEntityAccess($res, 'DELETE by ' . $account->getAccountName());
    }

    $storage = $this->container->get('entity_type.manager')->getStorage('idea');
    $this->assertNotNull($storage->loadUnchanged($idea->id()));
  }

  /**
   * Dispatches a JSON:API HTTP request through the full http_kernel stack.
   *
   * @param string $method
   *   HTTP method.
   * @param string $uri
   *   Path and optional query string.
   * @param array<string, mixed>|null $payload
   *   Optional JSON:API request document.
   */
  private function jsonApiRequest(string $method, string $uri, ?array $payload = NULL): Response {
    $request_stack = $this->container->get('request_stack');
    while ($request_stack->getCurrentRequest() !== NULL) {
      $request_stack->pop();
    }
    $this->container->get('entity_type.manager')->getAccessControlHandler('idea')->resetCache();

    $content = $payload !== NULL ? json_encode($payload, JSON_THROW_ON_ERROR) : NULL;
    $request = Request::create($uri, $method, [], [], [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'CONTENT_TYPE' => 'application/vnd.api+json',
    ], $content);

    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Decodes a JSON response body into an associative array.
   *
   * @return array<string, mixed>
   *   Decoded JSON payload.
   */
  private function decodeJson(Response $response): array {
    $decoded = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertIsArray($decoded);
    return $decoded;
  }

  /**
   * Extracts sorted resource UUIDs from a JSON:API collection document.
   *
   * @param array<string, mixed> $doc
   *   Decoded JSON:API document.
   *
   * @return string[]
   *   Sorted UUID list.
   */
  private function extractDataUuids(array $doc): array {
    $ids = array_map(
      static fn (array $item): string => (string) ($item['id'] ?? ''),
      $doc['data'] ?? [],
    );
    sort($ids);
    return $ids;
  }

  /**
   * Asserts HTTP 403 caused by entity/field access rather than CSRF/routing.
   */
  private function assertForbiddenBecauseOfFieldOrEntityAccess(Response $response, string $context): void {
    $this->assertSame(403, $response->getStatusCode(), "$context expected 403, got {$response->getStatusCode()}: {$response->getContent()}");
    $decoded = $this->decodeJson($response);
    $detail = (string) ($decoded['errors'][0]['detail'] ?? '');
    $this->assertStringNotContainsString('CSRF', $detail, "$context failed due to CSRF instead of access control.");
  }

  /**
   * Creates a user assigned to the given role, creating the role if needed.
   *
   * @param string $name
   *   Username.
   * @param string $role_id
   *   Role machine name.
   * @param string[] $permissions
   *   Permissions granted when creating the role.
   */
  private function createUserWithRole(string $name, string $role_id, array $permissions): User {
    $role = Role::load($role_id);
    if (!$role instanceof Role) {
      $role = Role::create([
        'id' => $role_id,
        'label' => $role_id,
      ]);
      foreach ($permissions as $permission) {
        $role->grantPermission($permission);
      }
      $role->save();
    }

    $user = User::create([
      'name' => $name,
      'status' => 1,
      'roles' => [$role_id],
    ]);
    $user->save();

    return $user;
  }

}
