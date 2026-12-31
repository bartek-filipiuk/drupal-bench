<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Url;
use Drupal\ideas\Form\VoteForm;
use Drupal\ideas\IdeaBoard;
use Symfony\Component\HttpFoundation\Request;

/**
 * Displays the public board and individual ideas.
 */
final class IdeaController extends ControllerBase {

  public function __construct(private IdeaBoard $ideas) {}

  /**
   * Ranks published ideas with optional status filtering.
   */
  public function board(Request $request): array {
    $status = $request->query->all()['status'] ?? NULL;
    $statuses = $this->ideas->statuses();
    $build['#attached']['library'][] = 'ideas/board';
    $build['#cache'] = [
      'tags' => ['ideas_list'],
      'contexts' => ['user.permissions', 'user.roles:authenticated', 'url.query_args:status', 'url.query_args:page'],
    ];
    if ($this->ideas->canCreate()) {
      $build['add'] = [
        '#type' => 'link',
        '#title' => $this->t('Add idea'),
        '#url' => Url::fromRoute('ideas.add'),
        '#attributes' => ['class' => ['button', 'button--primary']],
      ];
    }
    $filters = [];
    foreach (['' => $this->t('All')] + $statuses as $key => $label) {
      $filters[$key] = ['title' => $label];
      if (($key === '' ? NULL : $key) === $status) {
        $filters[$key]['attributes']['aria-current'] = 'true';
      }
      else {
        $filters[$key]['url'] = Url::fromRoute('ideas.board', $key ? ['status' => $key] : []);
      }
    }
    $build['filters'] = [
      '#theme' => 'links',
      '#links' => $filters,
      '#attributes' => ['class' => ['ideas-links']],
    ];
    $rows = [];
    foreach ($this->ideas->listing(is_array($status) ? '' : $status) as $idea) {
      $rows[] = [
        ['data' => Link::createFromRoute($idea->title, 'ideas.view', ['id' => $idea->id])],
        $statuses[$idea->status],
        ['data' => $this->counter((int) $idea->id, (int) $idea->votes)],
      ];
    }
    $build['ideas'] = [
      '#type' => 'table',
      '#attributes' => ['class' => ['ideas-board']],
      '#header' => [$this->t('Title'), $this->t('Status'), $this->t('Votes')],
      '#rows' => $rows,
      '#empty' => $this->t('No ideas found.'),
    ];
    $build['pager'] = ['#type' => 'pager'];
    return $build;
  }

  /**
   * Shows an idea or redirects to its current destination.
   */
  public function view(string $id): array|LocalRedirectResponse {
    $cache = new CacheableMetadata();
    $idea = $this->ideas->load((int) $id, 'view', $cache);
    if ($idea->id != $id) {
      $url = Url::fromRoute('ideas.view', ['id' => $idea->id])->toString();
      $redirect = new LocalRedirectResponse($url);
      $redirect->addCacheableDependency($cache);
      return $redirect;
    }
    $build['#attached']['library'][] = 'ideas/board';
    $build['#title'] = [
      '#plain_text' => $idea->title,
      '#prefix' => '<span class="ideas-text">',
      '#suffix' => '</span>',
    ];
    $cache->applyTo($build);
    $links = ['board' => ['title' => $this->t('All ideas'), 'url' => Url::fromRoute('ideas.board')]];
    if ($this->ideas->canEdit($idea)) {
      $links['edit'] = ['title' => $this->t('Edit'), 'url' => Url::fromRoute('ideas.edit', ['id' => $id])];
    }
    if ($this->ideas->canModerate()) {
      $links['merge'] = ['title' => $this->t('Merge'), 'url' => Url::fromRoute('ideas.merge', ['id' => $id])];
    }
    $build['links'] = [
      '#theme' => 'links',
      '#links' => $links,
      '#attributes' => ['class' => ['ideas-links']],
    ];
    $build['details'] = [
      '#type' => 'inline_template',
      '#template' => '<p><strong>{{ status }}</strong> · {% trans %}Votes{% endtrans %} {{ votes }}</p><p class="ideas-text">{{ description|nl2br }}</p>',
      '#context' => [
        'status' => $this->ideas->statuses()[$idea->status],
        'votes' => $this->counter((int) $id, $this->ideas->countVotes((int) $id)),
        'description' => $idea->description,
      ],
    ];
    if ($this->ideas->canVote($idea)) {
      $build['vote'] = $this->formBuilder()->getForm(VoteForm::class, (int) $id);
    }
    return $build;
  }

  /**
   * Renders the total without revealing account identifiers.
   */
  private function counter(int $id, int $votes): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'strong',
      '#attributes' => ['data-idea-votes' => $id],
      '#value' => (string) $votes,
    ];
  }

}
