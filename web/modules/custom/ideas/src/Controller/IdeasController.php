<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Link;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Form\RemoveVoteForm;
use Drupal\ideas\Form\VoteForm;
use Drupal\ideas\IdeaStatus;
use Drupal\ideas\IdeaVotes;
use Symfony\Component\HttpFoundation\Request;

/**
 * The board and the page of an idea.
 */
class IdeasController extends ControllerBase {

  /**
   * How many ideas are on one page of the board.
   */
  protected const int PAGE_SIZE = 20;

  public function __construct(
    protected Connection $database,
    protected IdeaVotes $votes,
  ) {}

  /**
   * Lists the published ideas, or those with the status in the address.
   */
  public function board(Request $request): array {
    // An unknown status is ignored, and so is an array.
    $status = $request->query->all()['status'] ?? NULL;
    $status = is_string($status) ? IdeaStatus::tryFrom($status) : NULL;

    $build['#cache'] = [
      'contexts' => ['url.query_args:status', 'user.permissions'],
      'tags' => ['idea_list'],
    ];

    $links = [Link::createFromRoute($this->t('All'), 'ideas.board')];
    foreach (IdeaStatus::cases() as $case) {
      $links[] = Link::createFromRoute($case->label(), 'ideas.board', [], ['query' => ['status' => $case->value]]);
    }
    $build['filter'] = [
      '#theme' => 'item_list',
      '#items' => $links,
      '#attributes' => ['class' => ['inline']],
    ];

    $votes = $this->countVotes($status);
    $rows = [];
    foreach ($this->entityTypeManager()->getStorage('idea')->loadMultiple(array_keys($votes)) as $id => $idea) {
      $rows[] = [
        $idea->toLink(),
        $idea->getStatus()->label(),
        ['data' => $votes[$id], 'data-idea-votes' => $id],
      ];
    }
    $build['ideas'] = [
      '#type' => 'table',
      '#header' => [$this->t('Title'), $this->t('Status'), $this->t('Votes')],
      '#rows' => $rows,
      '#empty' => $this->t('There are no ideas here yet.'),
    ];
    $build['pager'] = ['#type' => 'pager'];
    return $build;
  }

  /**
   * Shows an idea, or leads to the one it was merged into.
   */
  public function view(Idea $idea): array|LocalRedirectResponse {
    if ($idea->isMerged()) {
      return $this->redirectToTarget($idea);
    }

    $build['idea'] = $this->entityTypeManager()->getViewBuilder('idea')->view($idea);

    // The form is not in the build of the idea: that one is cached, and the
    // same for everybody.
    $access = $idea->access('vote', NULL, TRUE);
    if ($access->isAllowed()) {
      $has_voted = $this->votes->hasVoted((int) $idea->id(), (int) $this->currentUser()->id());
      $build['vote'] = $this->formBuilder()->getForm($has_voted ? RemoveVoteForm::class : VoteForm::class, $idea);
      $build['vote']['#cache']['contexts'][] = 'user';
      $build['vote']['#cache']['tags'][] = 'idea:' . $idea->id();
    }
    CacheableMetadata::createFromRenderArray($build)
      ->addCacheableDependency($access)
      ->applyTo($build);
    return $build;
  }

  /**
   * Access to the page of an idea.
   *
   * The address of a merged idea shows nothing of that idea. It only leads to
   * another one, which has its own access check.
   */
  public function viewAccess(Idea $idea, AccountInterface $account): AccessResultInterface {
    if ($idea->isMerged()) {
      return AccessResult::allowedIfHasPermissions($account, ['view ideas', 'administer ideas'], 'OR')
        ->addCacheableDependency($idea);
    }
    return $idea->access('view', $account, TRUE);
  }

  /**
   * Redirects to the idea at the end of the merges.
   */
  protected function redirectToTarget(Idea $idea): LocalRedirectResponse {
    $cacheability = new CacheableMetadata();
    $target = $idea;
    while ($target?->isMerged()) {
      $cacheability->addCacheableDependency($target);
      $target = $target->getMergeTarget();
    }
    if (!$target) {
      throw new CacheableNotFoundHttpException($cacheability);
    }
    $url = $target->toUrl()->toString(TRUE);
    $response = new LocalRedirectResponse($url->getGeneratedUrl(), 301);
    $response->addCacheableDependency($cacheability);
    $response->addCacheableDependency($target);
    $response->addCacheableDependency($url);
    return $response;
  }

  /**
   * Gets the ideas on the current page of the board.
   *
   * The votes are counted here and not stored with the ideas: a stored number
   * would go wrong with several people voting at once.
   *
   * @return int[]
   *   The number of votes, keyed by the ID of the idea, in the order of the
   *   board.
   */
  protected function countVotes(?IdeaStatus $status): array {
    $query = $this->database->select('idea', 'i')->extend(PagerSelectExtender::class);
    $query->leftJoin('idea_vote', 'v', '[v].[idea_id] = [i].[id]');
    $query->fields('i', ['id']);
    $query->addExpression('COUNT([v].[uid])', 'votes');
    $query->condition('i.published', 1)->isNull('i.merged_into');
    if ($status) {
      $query->condition('i.status', $status->value);
    }
    $query->groupBy('i.id')
      ->groupBy('i.created')
      ->orderBy('votes', 'DESC')
      ->orderBy('i.created', 'DESC')
      ->orderBy('i.id', 'DESC')
      ->limit(static::PAGE_SIZE);
    return array_map(intval(...), $query->execute()->fetchAllKeyed());
  }

}
