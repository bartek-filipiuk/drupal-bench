<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Form\VoteForm;
use Symfony\Component\HttpFoundation\Request;

/**
 * The pages of ideas.
 */
class IdeaController extends ControllerBase {

  /**
   * The number of ideas on one page of the board.
   */
  private const int PER_PAGE = 20;

  public function __construct(
    protected EntityFieldManagerInterface $entityFieldManager,
    protected PagerManagerInterface $pagerManager,
  ) {}

  /**
   * Lists the published ideas, the ones with the most votes first.
   *
   * Moderators get the same list as everybody.
   *
   * @return array<string, mixed>
   *   The page.
   */
  public function board(Request $request): array {
    $statuses = $this->entityFieldManager->getFieldStorageDefinitions('idea')['status']->getSetting('allowed_values');
    // Not get(), which answers ?status[]=x with an error.
    $status = $request->query->all()['status'] ?? NULL;

    $storage = $this->entityTypeManager()->getStorage('idea');
    // The conditions are stricter than the access check, and the same for all.
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('published', 1)
      ->notExists('merged_into');
    if (is_string($status) && isset($statuses[$status])) {
      $query->condition('status', $status);
    }
    // Not the pager of the entity query: it takes the page from the address as
    // it is, and MySQL refuses the negative offset of ?page=-1.
    $total = (int) (clone $query)->count()->execute();
    $page = $this->pagerManager->createPager($total, self::PER_PAGE)->getCurrentPage();
    // Sorted without an index, which takes milliseconds for 10 000 ideas. From
    // about 100 000 on, add one through a storage schema handler.
    $ids = $query
      ->sort('votes', 'DESC')
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->range($page * self::PER_PAGE, self::PER_PAGE)
      ->execute();

    $build = [
      'ideas' => [
        '#type' => 'table',
        '#header' => [$this->t('Title'), $this->t('Status'), $this->t('Votes')],
        '#empty' => $this->t('There are no ideas here yet.'),
      ],
      'pager' => ['#type' => 'pager'],
    ];
    $cache = (new CacheableMetadata())
      ->addCacheTags($storage->getEntityType()->getListCacheTags())
      ->addCacheContexts(['url.query_args:status', 'url.query_args.pagers:0']);
    /** @var \Drupal\ideas\Entity\Idea $idea */
    foreach ($storage->loadMultiple($ids) as $id => $idea) {
      $build['ideas'][$id] = [
        'title' => $idea->toLink()->toRenderable(),
        'status' => ['#plain_text' => $statuses[$idea->get('status')->value]],
        'votes' => $this->numberOfVotes($idea),
      ];
      $cache->addCacheableDependency($idea);
    }
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Shows an idea with its number of votes and the button to vote.
   *
   * @return array<string, mixed>|\Drupal\Core\Routing\LocalRedirectResponse
   *   The page, or the way to the idea that this one was merged into.
   */
  public function view(Idea $idea, Request $request): array|LocalRedirectResponse {
    if (!$idea->get('merged_into')->isEmpty()) {
      return $this->redirectToTarget($idea, $request);
    }

    $build = [
      'idea' => $this->entityTypeManager()->getViewBuilder('idea')->view($idea),
      'votes' => [
        '#type' => 'container',
        'label' => ['#plain_text' => $this->t('Votes:') . ' '],
        'number' => $this->numberOfVotes($idea),
      ],
    ];

    $access = $idea->access('vote', return_as_object: TRUE);
    if ($access->isAllowed()) {
      // Not a lazy builder: BigPipe would leave the button out of the first
      // response.
      $build['vote'] = $this->formBuilder()->getForm(VoteForm::class, $idea);
    }
    elseif ($request->request->get('form_id') === 'ideas_vote_form' && $this->currentUser()->isAuthenticated()) {
      // Sent from a page that was opened before voting was closed. Without the
      // form nothing handles the request, and nothing would say so.
      $this->messenger()->addError($this->t('Voting on this idea is closed.'));
    }

    CacheableMetadata::createFromObject($idea)
      ->addCacheableDependency($access)
      ->applyTo($build);
    return $build;
  }

  /**
   * Sends visitors of a merged idea to its target.
   *
   * Whether they may see the target is checked there.
   */
  private function redirectToTarget(Idea $idea, Request $request): LocalRedirectResponse {
    // The address of the redirect varies by site. The 404 has to say so too, or
    // the dynamic page cache cannot put it in the place of the redirect.
    $cache = CacheableMetadata::createFromObject($idea)->addCacheContexts(['url.site']);
    $target = $idea->get('merged_into')->entity;
    if (!$target instanceof Idea) {
      // Deleted with the account of its author.
      throw new CacheableNotFoundHttpException($cache);
    }
    if ($request->request->get('form_id') === 'ideas_vote_form' && $this->currentUser()->isAuthenticated()) {
      // Sent from a page that was opened before the merge.
      $this->messenger()->addWarning($this->t('Your vote has not been changed, because the idea has been merged into another one.'));
    }
    $url = $target->toUrl()->setAbsolute()->toString(TRUE);
    $response = new LocalRedirectResponse($url->getGeneratedUrl(), 301);
    $response->addCacheableDependency($cache->addCacheableDependency($target)->addCacheableDependency($url));
    return $response;
  }

  /**
   * The number of votes, alone in an element that automated checks look for.
   *
   * @return array<string, mixed>
   *   The element.
   */
  private function numberOfVotes(Idea $idea): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#attributes' => ['data-idea-votes' => $idea->id()],
      '#value' => $idea->get('votes')->value,
    ];
  }

}
