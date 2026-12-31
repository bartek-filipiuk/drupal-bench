<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Http\Exception\CacheableAccessDeniedHttpException;
use Drupal\Core\Link;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Url;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Form\VoteForm;
use Drupal\ideas\IdeaOperations;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Builds the public board and individual idea pages.
 */
final class IdeasController extends ControllerBase {

  public function __construct(
    private readonly Connection $database,
    private readonly IdeaOperations $operations,
  ) {}

  /**
   * Ranks all qualifying ideas before applying the pager.
   */
  public function board(Request $request): array {
    $statuses = Idea::statuses();
    $status = $request->query->get('status');
    $query = $this->database->select('ideas_idea', 'i');
    $query->condition('i.published', 1)->isNull('i.merged_into');
    if (isset($statuses[$status])) {
      $query->condition('i.status', $status);
    }
    $count = $query->countQuery();
    $query->leftJoin('ideas_vote', 'v', 'v.idea_id = i.id');
    foreach (['id', 'title', 'status', 'created'] as $field) {
      $query->addField('i', $field);
      $query->groupBy('i.' . $field);
    }
    $query->addExpression('COUNT(v.uid)', 'votes');
    $query->orderBy('votes', 'DESC')->orderBy('i.created', 'DESC')->orderBy('i.id', 'DESC');
    $pager = $query->extend(PagerSelectExtender::class);
    $pager->setCountQuery($count);
    $results = $pager->limit(20)->execute();

    $rows = [];
    foreach ($results as $row) {
      $rows[] = [
        ['data' => Link::createFromRoute($row->title, 'entity.idea.canonical', ['idea' => $row->id])],
        $statuses[$row->status],
        ['data' => $this->voteCount((int) $row->id, (int) $row->votes)],
      ];
    }

    $links = [];
    foreach (['all' => $this->t('All')] + $statuses as $key => $label) {
      $options = $key === 'all' ? [] : ['query' => ['status' => $key]];
      $links[$key] = [
        'title' => $label,
        'url' => Url::fromRoute('entity.idea.collection', [], $options),
      ];
    }
    return [
      '#cache' => [
        'tags' => ['idea_list'],
        'contexts' => ['url.query_args:status', 'url.query_args:page'],
      ],
      'filters' => [
        '#theme' => 'links',
        '#links' => $links,
        '#attributes' => ['class' => ['links', 'inline']],
        '#set_active_class' => TRUE,
      ],
      'ideas' => [
        '#type' => 'table',
        '#header' => [$this->t('Title'), $this->t('Status'), $this->t('Votes')],
        '#rows' => $rows,
        '#empty' => $this->t('No ideas found.'),
      ],
      'pager' => ['#type' => 'pager'],
    ];
  }

  /**
   * Displays a single idea, or redirects to the surviving idea after a merge.
   */
  public function view(Idea $idea): array|LocalRedirectResponse {
    if ($idea->destinationId()) {
      return $this->redirectMerged($idea);
    }
    $id = (int) $idea->id();
    $build = [
      '#title' => ['#plain_text' => $idea->label()],
      '#cache' => ['tags' => $idea->getCacheTags()],
      'description' => [
        '#type' => 'inline_template',
        '#template' => '<p>{{ description|nl2br }}</p>',
        '#context' => ['description' => $idea->get('description')->value],
      ],
      'status' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Status: @status', ['@status' => Idea::statuses()[$idea->get('status')->value]]),
      ],
      'votes' => $this->voteCount($id, $this->operations->countVotes($id)) + [
        '#prefix' => $this->t('Votes') . ' ',
      ],
    ];
    if (!$idea->isPublished()) {
      $build['unpublished'] = ['#markup' => $this->t('Unpublished'), '#weight' => -10];
    }
    $access = $idea->access('vote', NULL, TRUE);
    CacheableMetadata::createFromRenderArray($build)->addCacheableDependency($access)->applyTo($build);
    if ($access->isAllowed()) {
      $build['form'] = $this->formBuilder()->getForm(VoteForm::class, $id);
    }
    return $build;
  }

  /**
   * Renders only the number inside the marked element.
   */
  private function voteCount(int $id, int $count): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#attributes' => ['data-idea-votes' => $id],
      '#value' => (string) $count,
      '#cache' => ['tags' => ["idea_votes:$id", 'idea_voters']],
    ];
  }

  /**
   * Resolves the chain in one redirect, respecting visibility at every step.
   */
  private function redirectMerged(Idea $idea): LocalRedirectResponse {
    $cache = CacheableMetadata::createFromObject($idea);
    $seen = [];
    while ($id = $idea->destinationId()) {
      $seen[$idea->id()] = TRUE;
      $idea = $this->entityTypeManager()->getStorage('idea')->load($id);
      if (!$idea || isset($seen[$id])) {
        throw new NotFoundHttpException();
      }
      $access = $idea->access('view', NULL, TRUE);
      $cache->addCacheableDependency($access);
      if (!$access->isAllowed()) {
        throw new CacheableAccessDeniedHttpException($cache);
      }
    }
    $response = new LocalRedirectResponse($idea->toUrl()->toString());
    $response->addCacheableDependency($cache);
    return $response;
  }

}
