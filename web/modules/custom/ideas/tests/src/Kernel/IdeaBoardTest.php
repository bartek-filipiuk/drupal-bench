<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheTagsChecksumInterface;
use Drupal\Core\Cache\DatabaseCacheTagsChecksum;
use Drupal\Core\Form\FormState;
use Drupal\Core\Http\Exception\CacheableAccessDeniedHttpException;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\ideas\Controller\IdeaController;
use Drupal\ideas\Form\IdeaForm;
use Drupal\ideas\Form\MergeForm;
use Drupal\ideas\IdeaBoard;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Tests the ideas lifecycle with real Drupal accounts and storage.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
final class IdeaBoardTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'ideas'];

  /**
   * The board under test.
   */
  private IdeaBoard $board;

  /**
   * A contributor with voting rights.
   */
  private UserInterface $author;

  /**
   * A moderator without separate viewer or voter privileges.
   */
  private UserInterface $moderator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('user');
    $this->installSchema('ideas', ['ideas', 'ideas_vote']);
    $this->author = $this->setUpCurrentUser([], ['view ideas', 'create ideas', 'vote on ideas']);
    $this->moderator = $this->createUser(['administer ideas']);
    $this->board = $this->container->get(IdeaBoard::class);
  }

  /**
   * Checks escaped output and the cache dependencies of both counters.
   */
  public function testRendering(): void {
    $id = $this->board->save(['title' => '<i>Title</i>', 'description' => '<script>alert(1)</script>']);
    $this->setCurrentUser($this->createUser(['view ideas']));
    $controller = IdeaController::create($this->container);
    $listing = $controller->board(Request::create('/ideas'));
    $detail = $controller->view((string) $id);
    $this->assertContains('ideas_list', $listing['#cache']['tags']);
    $this->assertContains('url.query_args:status', $listing['#cache']['contexts']);
    $this->assertContains("idea:$id", $detail['#cache']['tags']);
    $this->assertContains('user', $detail['#cache']['contexts']);
    $renderer = $this->container->get('renderer');
    $list_html = (string) $renderer->renderInIsolation($listing);
    $detail_html = (string) $renderer->renderInIsolation($detail);
    $this->assertStringContainsString('&lt;i&gt;Title&lt;/i&gt;', $list_html);
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $detail_html);
    foreach ([$list_html, $detail_html] as $html) {
      $this->assertStringContainsString('data-idea-votes="' . $id . '">0<', $html);
    }
  }

  /**
   * An invalidation during a cold render must also expire its late cache write.
   */
  public function testConcurrentInvalidation(): void {
    $source = $this->board->save(['title' => 'A', 'description' => 'Text']);
    $target = $this->board->save(['title' => 'B', 'description' => 'Text']);
    $this->setCurrentUser($this->moderator);
    $this->board->merge($source, $target);
    $reader = $this->container->get(CacheTagsChecksumInterface::class);
    $reader->reset();
    $this->board->listing();
    $this->board->load($source);
    $other = new DatabaseCacheTagsChecksum($this->container->get('database'));
    $tags = ['ideas_list', "idea:$source", "idea:$target"];
    $other->invalidateTags($tags);
    foreach ($tags as $tag) {
      $checksum = $reader->getCurrentChecksum([$tag]);
      $this->assertFalse($other->isValid($checksum, [$tag]), $tag);
    }
  }

  /**
   * A submitted title cannot imitate the label of another merge option.
   */
  public function testMergeLabels(): void {
    $source = $this->board->save(['title' => 'Source', 'description' => 'Text']);
    $first = $this->board->save(['title' => 'A', 'description' => 'Text']);
    $second = $this->board->save(['title' => 'A', 'description' => 'Text']);
    $lookalike = $this->board->save(['title' => "A (#$first)", 'description' => 'Text']);
    $this->setCurrentUser($this->moderator);
    $form = $this->container->get('form_builder')->getForm(MergeForm::class, (string) $source);
    $options = $form['target']['#options'];
    $this->assertSame("A (#$first)", $options[$first]);
    $this->assertSame("A (#$second)", $options[$second]);
    $this->assertSame("A (#$first) (#$lookalike)", $options[$lookalike]);
  }

  /**
   * Rejects array-shaped values for single-choice moderation controls.
   */
  public function testMalformedChoices(): void {
    $values = ['title' => 'Title', 'description' => 'Text'];
    $target = $this->board->save($values);
    $id = $this->board->save($values);
    $this->setCurrentUser($this->moderator);
    $builder = $this->container->get('form_builder');
    $merge = (new FormState())->setValues(['target' => [$target]]);
    $builder->submitForm(MergeForm::class, $merge, (string) $id);
    $this->assertArrayHasKey('target', $merge->getErrors());
    $edit = (new FormState())->setValues($values + ['status' => ['planned'], 'version' => '1']);
    $builder->submitForm(IdeaForm::class, $edit, (string) $id);
    $this->assertArrayHasKey('status', $edit->getErrors());
    $this->assertSame('open', $this->board->load($id, 'edit')->status);
  }

  /**
   * Checks write grants independently of viewing, ownership and moderation.
   */
  public function testPermissions(): void {
    $id = $this->board->save(['title' => 'A', 'description' => 'B']);
    $this->author->set('roles', [$this->createRole(['view ideas'])])->save();
    $this->assertFalse($this->board->canCreate());
    $this->assertSame($id, (int) $this->board->load($id, 'edit')->id);

    $this->createRole(['view ideas', 'create ideas', 'vote on ideas', 'administer ideas'], 'anonymous');
    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertFalse($this->board->canModerate());
    $this->assertFalse($this->board->canCreate());
    $this->assertFalse($this->board->canVote($this->board->load($id)));

    $this->setCurrentUser($this->moderator);
    $this->assertFalse($this->board->canCreate());
    $this->assertFalse($this->board->canVote($this->board->load($id, 'edit')));
    foreach (['view ideas', 'administer ideas'] as $access) {
      $this->setCurrentUser($this->createUser([$access, 'create ideas']));
      $this->assertTrue($this->board->canCreate());
      $this->assertFalse($this->board->canVote($this->board->load($id)));
      $this->setCurrentUser($this->createUser([$access, 'vote on ideas']));
      $this->assertFalse($this->board->canCreate());
      $this->assertTrue($this->board->canVote($this->board->load($id)));
    }

    $this->setCurrentUser($this->createUser(['create ideas']));
    $this->assertFalse($this->board->canCreate());
    $this->setCurrentUser($this->createUser(['vote on ideas']));
    $this->expectException(CacheableNotFoundHttpException::class);
    $this->board->vote($id, TRUE);
  }

  /**
   * Retries share a result but different forms and authors remain independent.
   */
  public function testCreateRetry(): void {
    $builder = $this->container->get('form_builder');
    $values = ['title' => 'A', 'description' => 'B'];
    $input = $values + ['form_build_id' => $builder->getForm(IdeaForm::class)['#build_id']];
    for ($i = 0; $i < 2; $i++) {
      $state = (new FormState())->setValues($input);
      $builder->submitForm(IdeaForm::class, $state);
      $this->assertSame([], $state->getErrors());
    }
    $ideas = $this->board->listing();
    $this->assertCount(1, $ideas);
    $id = (int) $ideas[0]->id;
    $this->assertSame($id, $this->board->save($input));
    $this->assertNotSame($id, $this->board->save(['title' => 'C'] + $input));
    $fresh = $values + ['form_build_id' => $builder->getForm(IdeaForm::class)['#build_id']];
    $this->assertNotSame($id, $this->board->save($fresh));
    $this->setCurrentUser($this->createUser(['view ideas', 'create ideas']));
    $this->assertNotSame($id, $this->board->save($input));

    $this->setCurrentUser($this->moderator);
    $this->board->save($values + ['version' => 1, 'published' => 0, 'status' => 'open'], $id);
    $this->setCurrentUser($this->author);
    $this->expectException(CacheableNotFoundHttpException::class);
    $this->board->save($input);
  }

  /**
   * An outdated moderation form must not silently republish an idea.
   */
  public function testStaleModeration(): void {
    $values = ['title' => 'A', 'description' => 'B', 'status' => 'open'];
    $id = $this->board->save($values);
    $this->setCurrentUser($this->moderator);
    $builder = $this->container->get('form_builder');
    $values['version'] = $builder->getForm(IdeaForm::class, (string) $id)['version']['#value'];
    $edit = (new FormState())->setValues($values + ['published' => NULL]);
    $builder->submitForm(IdeaForm::class, $edit, (string) $id);
    $this->assertSame([], $edit->getErrors());
    $this->setCurrentUser($this->createUser(['administer ideas']));
    $stale = $values + ['published' => 1];
    $state = (new FormState())->setValues($stale);
    $builder->submitForm(IdeaForm::class, $state, (string) $id);
    $this->assertNotEmpty($state->getErrors());
    $this->assertSame(0, (int) $this->board->load($id)->published);
    // A concurrent edit can also land between validation and submission.
    $this->expectException(ConflictHttpException::class);
    $this->board->save($stale, $id);
  }

  /**
   * Checks that an author's stale edit cannot undo moderation.
   */
  public function testEditing(): void {
    $id = $this->board->save(['title' => 'A', 'description' => 'B']);
    $changes = ['title' => 'Łódź', 'description' => '<script>', 'status' => 'done', 'published' => 0];
    $this->board->save($changes + ['version' => 1], $id);
    $idea = $this->board->load($id);
    $this->assertSame('open', $idea->status);
    $this->assertSame('<script>', $idea->description);
    $this->assertTrue($this->board->canEdit($idea));
    $this->setCurrentUser($this->createUser(['view ideas']));
    $this->assertFalse($this->board->canEdit($idea));
    $this->assertFalse($this->board->canVote($idea));
    $this->setCurrentUser($this->moderator);
    $this->assertFalse($this->board->canVote($idea));
    $this->board->save($changes + ['version' => $idea->version], $id);
    $this->assertSame('done', $this->board->load($id)->status);
    $this->assertSame([], $this->board->listing());
    $this->setCurrentUser($this->author);
    $this->expectException(CacheableNotFoundHttpException::class);
    $this->board->save($changes, $id);
  }

  /**
   * Checks ranking ties, paging, vote privacy and idempotent writes.
   */
  public function testVoting(): void {
    for ($i = 1; $i <= 21; $i++) {
      $id = $this->board->save(['title' => "Idea $i", 'description' => 'Text']);
      $first ??= $id;
    }
    $this->board->vote($first, TRUE);
    $this->board->vote($first, TRUE);
    $this->assertTrue($this->board->voted($first));
    $page = $this->board->listing('open');
    $this->assertCount(20, $page);
    $this->assertSame($first, (int) $page[0]->id);
    $this->assertSame(1, (int) $page[0]->votes);
    $this->assertSame($id, (int) $page[1]->id);
    $this->assertSame(0, (int) $page[1]->votes);
    $this->assertSame(['id', 'title', 'status', 'votes'], array_keys((array) $page[0]));
    $this->assertSame([], $this->board->listing('invalid'));
    $this->board->vote($first, FALSE);
    $this->board->vote($first, FALSE);
    $this->assertSame(0, $this->board->countVotes($first));
    $this->setCurrentUser($this->moderator);
    $values = ['title' => 'A', 'description' => 'B', 'published' => 1];
    $this->board->save($values + ['status' => 'planned', 'version' => 1], $first);
    $this->setCurrentUser($this->author);
    $this->board->vote($first, TRUE);
    $this->setCurrentUser($this->moderator);
    foreach (['done', 'declined'] as $status) {
      $this->board->save($values + ['status' => $status, 'version' => $this->board->load($first)->version], $first);
      $this->setCurrentUser($this->author);
      $this->assertFalse($this->board->canVote($this->board->load($first)));
      $this->assertFalse($this->board->canEdit($this->board->load($first)));
      $this->assertSame(1, $this->board->countVotes($first));
      $this->setCurrentUser($this->moderator);
    }
    $this->setCurrentUser($this->author);
    $this->expectException(CacheableAccessDeniedHttpException::class);
    $this->board->vote($first, FALSE);
  }

  /**
   * Checks vote union, account removal and visibility along a redirect chain.
   */
  public function testMerge(): void {
    $a = $this->board->save(['title' => 'A', 'description' => 'Text']);
    $b = $this->board->save(['title' => 'B', 'description' => 'Text']);
    $c = $this->board->save(['title' => 'C', 'description' => 'Text']);
    $this->board->vote($a, TRUE);
    $this->board->vote($b, TRUE);
    $other = $this->createUser(['view ideas', 'vote on ideas']);
    $this->setCurrentUser($other);
    $this->assertFalse($this->board->voted($a));
    $this->board->vote($a, TRUE);
    $this->setCurrentUser($this->moderator);
    $this->board->merge($a, $b);
    $this->board->merge($b, $c);
    $this->assertSame(0, $this->board->countVotes($a));
    $this->assertSame(0, $this->board->countVotes($b));
    $this->assertSame(2, $this->board->countVotes($c));
    $this->assertCount(1, $this->board->listing());
    $this->author->delete();
    $this->assertSame(1, $this->board->countVotes($c));
    $this->setCurrentUser($other);
    $this->assertTrue($this->board->voted($c));
    $cache = new CacheableMetadata();
    $this->assertSame($c, (int) $this->board->load($a, 'view', $cache)->id);
    $this->assertContains("idea:$c", $cache->getCacheTags());
    $this->setCurrentUser($this->moderator);
    $this->board->save([
      'title' => 'Secret',
      'description' => 'Text',
      'status' => 'open',
      'published' => 0,
      'version' => 1,
    ], $c);
    $this->setCurrentUser($other);
    foreach ([$a, $c, $c + 1] as $id) {
      try {
        $this->board->load($id);
        $this->fail("Idea $id should not be visible.");
      }
      catch (CacheableNotFoundHttpException $e) {
        $this->assertContains("idea:$id", $e->getCacheTags());
        if ($id === $a) {
          $this->assertContains("idea:$c", $e->getCacheTags());
        }
      }
    }
  }

  /**
   * A merged source is ineligible as a future destination.
   */
  public function testCycle(): void {
    $a = $this->board->save(['title' => 'A', 'description' => 'Text']);
    $b = $this->board->save(['title' => 'B', 'description' => 'Text']);
    $this->setCurrentUser($this->moderator);
    $this->board->merge($a, $b);
    $this->expectException(CacheableAccessDeniedHttpException::class);
    $this->board->merge($b, $a);
  }

}
