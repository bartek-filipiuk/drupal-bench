<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\ideas\Form\RemoveVoteForm;
use Drupal\ideas\Form\VoteForm;
use Drupal\ideas\IdeaInterface;
use Drupal\ideas\IdeaStatus;
use Drupal\ideas\IdeaVotes;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The board and the page of an idea.
 */
class IdeaController extends ControllerBase {

  /**
   * The number of ideas on one page of the board.
   */
  protected const int PAGE_SIZE = 20;

  public function __construct(
    protected readonly Connection $database,
    protected readonly IdeaVotes $votes,
  ) {}

  /**
   * Lists the published ideas, those with the most votes first.
   */
  public function board(Request $request): array {
    $status = NULL;
    if ($value = $request->query->getString('status')) {
      $status = IdeaStatus::tryFrom($value) ?? throw new NotFoundHttpException();
    }

    $query = $this->database->select('idea', 'i')
      ->extend(PagerSelectExtender::class)
      ->limit(self::PAGE_SIZE)
      ->element(0);
    $query->leftJoin('idea_vote', 'v', '[v].[idea_id] = [i].[id]');
    $query->fields('i', ['id', 'created']);
    $query->addExpression('COUNT([v].[uid])', 'votes');
    $query->condition('i.status', 1)
      ->isNull('i.merged_into')
      ->groupBy('i.id')
      ->groupBy('i.created')
      ->orderBy('votes', 'DESC')
      ->orderBy('i.created', 'DESC')
      // For ideas from the same second.
      ->orderBy('i.id', 'DESC');
    if ($status) {
      $query->condition('i.state', $status->value);
    }
    $votes = $query->execute()->fetchAllKeyed(0, 2);

    $rows = [];
    foreach ($this->entityTypeManager()->getStorage('idea')->loadMultiple(array_keys($votes)) as $id => $idea) {
      $rows[] = [
        $idea->toLink(),
        $idea->getStatus()->label(),
        ['data' => $votes[$id], 'data-idea-votes' => $id],
      ];
    }

    $build = [
      'filter' => $this->buildFilter($status),
      'ideas' => [
        '#type' => 'table',
        '#header' => [$this->t('Idea'), $this->t('Status'), $this->t('Votes')],
        '#rows' => $rows,
        '#empty' => $this->t('There are no ideas here yet.'),
      ],
      'pager' => ['#type' => 'pager'],
    ];
    (new CacheableMetadata())
      ->addCacheTags($this->entityTypeManager()->getDefinition('idea')->getListCacheTags())
      ->addCacheContexts(['url.query_args:status', 'url.query_args.pagers'])
      ->applyTo($build);
    return $build;
  }

  /**
   * Shows an idea, or leads to the one it was merged into.
   */
  public function view(IdeaInterface $idea): array|Response {
    if ($target = $idea->getMergeTarget()) {
      $url = $target->toUrl()->setAbsolute()->toString(TRUE);
      $response = new LocalRedirectResponse($url->getGeneratedUrl(), Response::HTTP_MOVED_PERMANENTLY);
      return $response
        ->addCacheableDependency($url)
        ->addCacheableDependency($idea)
        ->addCacheableDependency($target);
    }

    $id = (int) $idea->id();
    $account = $this->currentUser();
    $may_vote = $idea->access('vote', $account, TRUE);
    $build = [
      'idea' => $this->entityTypeManager()->getViewBuilder('idea')->view($idea),
      'votes' => [
        '#type' => 'inline_template',
        '#template' => '<div>{{ label }} <span data-idea-votes="{{ id }}">{{ votes }}</span></div>',
        '#context' => [
          'label' => $this->t('Votes:'),
          'id' => $id,
          'votes' => $this->votes->count($id),
        ],
      ],
    ];
    $cacheability = CacheableMetadata::createFromObject($may_vote)->addCacheableDependency($idea);
    if ($may_vote->isAllowed()) {
      $has_voted = $this->votes->has($id, (int) $account->id());
      $build['vote'] = $this->formBuilder()->getForm($has_voted ? RemoveVoteForm::class : VoteForm::class, $idea);
      $cacheability->addCacheContexts(['user']);
    }
    $cacheability->applyTo($build);
    return $build;
  }

  /**
   * Checks access to the address of an idea.
   *
   * The address of a merged idea works for everybody who may view the idea it
   * leads to, unless the merged idea is hidden itself.
   */
  public function access(IdeaInterface $idea, AccountInterface $account): AccessResultInterface {
    $target = $idea->getMergeTarget();
    if (!$target) {
      return $idea->access('view', $account, TRUE);
    }
    return AccessResult::allowedIf($idea->isPublished())
      ->addCacheableDependency($idea)
      ->orIf(AccessResult::allowedIfHasPermission($account, 'administer ideas'))
      ->andIf($target->access('view', $account, TRUE));
  }

  /**
   * Builds the links that filter the board by status.
   */
  protected function buildFilter(?IdeaStatus $current): array {
    $links = [
      'all' => ['title' => $this->t('All'), 'url' => Url::fromRoute('entity.idea.collection')],
    ];
    foreach (IdeaStatus::cases() as $status) {
      $links[$status->value] = [
        'title' => $status->label(),
        'url' => Url::fromRoute('entity.idea.collection', [], ['query' => ['status' => $status->value]]),
      ];
    }
    $links[$current->value ?? 'all']['attributes']['aria-current'] = 'page';
    return [
      '#theme' => 'links',
      '#links' => $links,
      '#attributes' => ['class' => ['inline']],
    ];
  }

}
