<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableRedirectResponse;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Http\Exception\CacheableAccessDeniedHttpException;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\ideas\Form\VoteForm;
use Drupal\ideas\Idea;
use Drupal\ideas\IdeaStorage;
use Drupal\ideas\Status;
use Symfony\Component\HttpFoundation\Request;

/**
 * Builds the public board and individual idea pages.
 */
final class IdeaController extends ControllerBase {

  public function __construct(protected IdeaStorage $storage) {}

  /**
   * Displays the selected page of ideas.
   */
  public function board(Request $request): array {
    $filter = $request->query->all()['status'] ?? '';
    $status = is_string($filter) ? Status::tryFrom($filter) : NULL;
    $build['#cache'] = [
      'tags' => ['ideas_list'],
      'contexts' => ['url.query_args:status', 'url.query_args:page', 'user.permissions'],
    ];
    if ($this->currentUser()->hasPermission('create ideas')) {
      $build['add'] = Link::createFromRoute($this->t('Add idea'), 'ideas.add')->toRenderable();
    }
    $links = ['all' => ['title' => $this->t('All'), 'url' => Url::fromRoute('ideas.board')]];
    foreach (Status::options() as $value => $label) {
      $links[$value] = [
        'title' => $label,
        'url' => Url::fromRoute('ideas.board', [], ['query' => ['status' => $value]]),
      ];
    }
    $build['filters'] = [
      '#theme' => 'links',
      '#links' => $links,
      '#attributes' => ['class' => ['inline']],
      '#set_active_class' => TRUE,
    ];
    $build['ideas'] = [
      '#type' => 'table',
      '#header' => [$this->t('Title'), $this->t('Status'), $this->t('Votes')],
      '#empty' => $this->t('No ideas found.'),
    ];
    foreach ($this->storage->board($status) as $row) {
      $build['ideas'][] = [
        'title' => Link::createFromRoute($row->title, 'ideas.view', ['idea' => $row->id])->toRenderable(),
        'status' => ['#markup' => Status::from($row->status)->label()],
        'votes' => $this->voteCount((int) $row->id, (int) $row->votes),
      ];
    }
    $build['pager'] = ['#type' => 'pager'];
    return $build;
  }

  /**
   * Checks access before any title or idea content is rendered.
   */
  public function access(Idea $idea, AccountInterface $account): AccessResult {
    return AccessResult::allowedIf($idea->canView($account))
      ->cachePerPermissions()->addCacheTags(['ideas:' . $idea->id]);
  }

  /**
   * Displays an idea or follows a chain of merged ideas.
   */
  public function view(Idea $idea): array|CacheableRedirectResponse {
    $account = $this->currentUser();
    if ($idea->mergedInto !== NULL) {
      return $this->redirectMerged($idea, $account);
    }
    $build = [
      '#title' => ['#plain_text' => $idea->title],
      '#cache' => [
        'tags' => ['ideas:' . $idea->id, 'ideas_votes'],
        'contexts' => ['user', 'user.permissions'],
      ],
      'description' => [
        '#type' => 'container',
        'text' => ['#plain_text' => $idea->description],
      ],
      'status' => [
        '#type' => 'item',
        '#title' => $this->t('Status'),
        '#markup' => $idea->status->label(),
      ],
      'votes' => [
        '#type' => 'item',
        '#title' => $this->t('Votes'),
        'count' => $this->voteCount($idea->id, $this->storage->countVotes($idea->id)),
      ],
    ];
    if (!$idea->published) {
      $build['unpublished'] = ['#type' => 'item', '#markup' => $this->t('Unpublished')];
    }
    if ($idea->canVote($account)) {
      $build['vote'] = $this->formBuilder()->getForm(VoteForm::class, $idea);
    }
    $params = ['idea' => $idea->id];
    $links = [
      'board' => ['title' => $this->t('All ideas'), 'url' => Url::fromRoute('ideas.board')],
    ];
    if ($idea->canEdit($account)) {
      $links['edit'] = ['title' => $this->t('Edit'), 'url' => Url::fromRoute('ideas.edit', $params)];
    }
    if ($account->hasPermission('administer ideas')) {
      $links['merge'] = ['title' => $this->t('Merge'), 'url' => Url::fromRoute('ideas.merge', $params)];
    }
    $build['links'] = [
      '#theme' => 'links',
      '#links' => $links,
      '#attributes' => ['class' => ['inline']],
    ];
    return $build;
  }

  /**
   * Checks visibility at each hop and expires the redirect if any hop changes.
   */
  private function redirectMerged(Idea $idea, AccountInterface $account): CacheableRedirectResponse {
    $metadata = CacheableMetadata::createFromObject($this->access($idea, $account));
    while ($idea->mergedInto !== NULL) {
      $idea = $this->storage->load($idea->mergedInto);
      $access = $this->access($idea, $account);
      $metadata->addCacheableDependency($access);
      if (!$access->isAllowed()) {
        throw new CacheableAccessDeniedHttpException($metadata);
      }
    }
    $url = Url::fromRoute('ideas.view', ['idea' => $idea->id], ['absolute' => TRUE])->toString(TRUE);
    $response = new CacheableRedirectResponse($url->getGeneratedUrl());
    $response->addCacheableDependency($metadata);
    $response->addCacheableDependency($url);
    return $response;
  }

  /**
   * Renders just the number, with a stable attribute on both pages.
   */
  private function voteCount(int $id, int $count): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#attributes' => ['data-idea-votes' => $id],
      '#value' => (string) $count,
    ];
  }

}
