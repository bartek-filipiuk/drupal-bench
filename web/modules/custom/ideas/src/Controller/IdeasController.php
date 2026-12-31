<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableRedirectResponse;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\ideas\Form\VoteForm;
use Drupal\ideas\Idea;
use Drupal\ideas\IdeaStorage;
use Symfony\Component\HttpFoundation\Request;

/**
 * Builds the public board and individual idea pages.
 */
final class IdeasController extends ControllerBase {

  public function __construct(
    private readonly IdeaStorage $storage,
  ) {}

  /**
   * Displays the board with status filters and a pager.
   */
  public function board(Request $request): array {
    $statuses = Idea::statuses();
    $status = $request->query->get('status');
    if (!isset($statuses[$status])) {
      $status = NULL;
    }

    $build['#cache'] = [
      'tags' => ['ideas:board'],
      'contexts' => ['url.query_args:status', 'url.query_args:page', 'user.permissions'],
    ];
    if ($this->currentUser()->hasPermission('create ideas')) {
      $build['add'] = Link::createFromRoute($this->t('Add idea'), 'ideas.add')->toRenderable();
      $build['add']['#attributes']['class'][] = 'button';
    }
    $links = [
      'all' => ['title' => $this->t('All'), 'url' => Url::fromRoute('ideas.board')],
    ];
    foreach ($statuses as $key => $label) {
      $links[$key] = [
        'title' => $label,
        'url' => Url::fromRoute('ideas.board', [], ['query' => ['status' => $key]]),
      ];
    }
    $build['filters'] = [
      '#theme' => 'links',
      '#links' => $links,
      '#heading' => ['text' => $this->t('Filter by status'), 'class' => ['visually-hidden']],
      '#attributes' => ['class' => ['links', 'inline']],
      '#set_active_class' => TRUE,
    ];

    $rows = [];
    foreach ($this->storage->board($status) as $row) {
      $rows[] = [
        Link::createFromRoute($row->title, 'ideas.view', ['id' => $row->id]),
        $statuses[$row->status],
        ['data' => $this->votes((int) $row->id, (int) $row->votes)],
      ];
    }
    $build['ideas'] = [
      '#type' => 'table',
      '#header' => [$this->t('Title'), $this->t('Status'), $this->t('Votes')],
      '#rows' => $rows,
      '#empty' => $this->t('No ideas found.'),
    ];
    $build['pager'] = ['#type' => 'pager'];
    return $build;
  }

  /**
   * Shows an idea or redirects directly to its final visible destination.
   */
  public function view(int $id): array|CacheableRedirectResponse {
    $account = $this->currentUser();
    // Visibility, the edit link and vote action depend on the current account.
    $cache = (new CacheableMetadata())->setCacheContexts(['user', 'user.permissions']);
    $current = $id;
    do {
      $cache->addCacheTags(["ideas:$current"]);
      $idea = $this->storage->load($current);
      if (!$idea || !$idea->canView($account)) {
        throw new CacheableNotFoundHttpException($cache);
      }
      $current = $idea->mergedInto;
    } while ($current !== NULL);

    if ($idea->id !== $id) {
      $url = Url::fromRoute('ideas.view', ['id' => $idea->id], ['absolute' => TRUE]);
      $generated = $url->toString(TRUE);
      $cache->addCacheContexts(['url.query_args:destination'])->addCacheableDependency($generated);
      $response = new CacheableRedirectResponse($generated->getGeneratedUrl());
      $response->addCacheableDependency($cache);
      return $response;
    }

    $build = ['#title' => $idea->title];
    $cache->applyTo($build);
    if (!$idea->published) {
      $build['unpublished'] = ['#markup' => $this->t('Unpublished')];
    }
    $build['details'] = [
      '#type' => 'inline_template',
      '#template' => '<p>{{ description|nl2br }}</p>
        <dl>
          <dt>{{ "Status"|t }}</dt><dd>{{ status }}</dd>
          <dt>{{ "Votes"|t }}</dt><dd>{{ votes }}</dd>
        </dl>',
      '#context' => [
        'description' => $idea->description,
        'status' => Idea::statuses()[$idea->status],
        'votes' => $this->votes($id, $this->storage->countVotes($id)),
      ],
    ];
    if ($idea->canVote($account)) {
      $build['vote'] = $this->formBuilder()->getForm(VoteForm::class, $id);
    }

    $links = [
      'board' => ['title' => $this->t('All ideas'), 'url' => Url::fromRoute('ideas.board')],
    ];
    if ($idea->canEdit($account)) {
      $links['edit'] = ['title' => $this->t('Edit'), 'url' => Url::fromRoute('ideas.edit', ['id' => $id])];
    }
    if ($account->hasPermission('administer ideas')) {
      $links['merge'] = ['title' => $this->t('Merge'), 'url' => Url::fromRoute('ideas.merge', ['id' => $id])];
    }
    $build['links'] = [
      '#theme' => 'links',
      '#links' => $links,
      '#attributes' => ['class' => ['links', 'inline']],
    ];
    return $build;
  }

  /**
   * Builds the same machine-readable count in both views.
   */
  private function votes(int $id, int $count): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#attributes' => ['data-idea-votes' => $id],
      '#value' => (string) $count,
    ];
  }

}
