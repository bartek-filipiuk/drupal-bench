<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableRedirectResponse;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\ideas\Service\IdeaMergeManager;
use Drupal\ideas\Service\IdeaVoteManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Renders an individual Idea page or redirects merged ideas to their target.
 */
final class IdeaViewController extends ControllerBase {

  public function __construct(
    private readonly IdeaVoteManager $voteManager,
    private readonly IdeaMergeManager $mergeManager,
    AccountInterface $current_user,
  ) {
    $this->currentUser = $current_user;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('ideas.vote_manager'),
      $container->get('ideas.merge_manager'),
      $container->get('current_user'),
    );
  }

  /**
   * Returns the page title for an Idea canonical route.
   *
   * Defense-in-depth: never return titles of unpublished ideas or ideas merged
   * into unpublished targets for non-moderators (e.g. in breadcrumbs).
   */
  public function title(IdeaInterface $idea): string {
    $is_moderator = $this->currentUser->hasPermission('administer ideas');

    if (!$idea->isPublished() && !$is_moderator) {
      return '';
    }

    if ($idea->isMerged()) {
      ['target' => $target] = $this->mergeManager->resolveChain($idea);
      if ($target === NULL || (!$target->isPublished() && !$is_moderator)) {
        return '';
      }
    }

    return $idea->getTitle();
  }

  /**
   * Renders an Idea detail page or returns a cacheable 302 redirect if merged.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\RedirectResponse
   *   Render array for unmerged ideas, or a redirect response.
   */
  public function view(IdeaInterface $idea, Request $request): array|RedirectResponse {
    if ($idea->isMerged()) {
      ['target' => $target, 'chain' => $chain] = $this->mergeManager->resolveChain($idea);

      $cacheability = (new CacheableMetadata())
        ->addCacheContexts(['user.permissions', 'user.roles:authenticated']);
      foreach ($chain as $item) {
        $cacheability->addCacheableDependency($item);
      }

      if ($target === NULL || (!$target->isPublished() && !$this->currentUser->hasPermission('administer ideas'))) {
        throw new CacheableNotFoundHttpException($cacheability);
      }

      $generated_url = $target->toUrl('canonical')->toString(TRUE);
      $cacheability->addCacheableDependency($generated_url);

      $response = new CacheableRedirectResponse($generated_url->getGeneratedUrl(), 302);
      $response->addCacheableDependency($cacheability);
      return $response;
    }

    // Handle stale vote POSTs after voting closed so users see clear feedback
    // instead of a silent reload; GET requests never enter this branch.
    $posted_form_id = $request->request->all()['form_id'] ?? NULL;
    if (
      $request->isMethod('POST')
      && $this->currentUser->isAuthenticated()
      && $posted_form_id === 'ideas_vote_form'
      && !$this->voteManager->canVote($idea, $this->currentUser)
    ) {
      $this->messenger()->addError($this->t('Voting is no longer available for this idea.'));
      return new RedirectResponse($idea->toUrl('canonical')->toString(), 303);
    }

    $cacheability = (new CacheableMetadata())
      ->addCacheableDependency($idea)
      ->addCacheContexts(['user.permissions', 'user.roles:authenticated']);

    // Keep per-user vote forms and owner-dependent edit links out of the outer
    // response via lazy builders for authenticated visitors, and omit both
    // completely for anonymous visitors so PageCache stays HIT.
    $vote_form = NULL;
    $edit_link = NULL;
    if ($this->currentUser->isAuthenticated()) {
      if ($this->voteManager->canVote($idea, $this->currentUser)) {
        $vote_form = [
          '#lazy_builder' => ['ideas.lazy_builder:buildVoteForm', [(int) $idea->id()]],
          '#create_placeholder' => TRUE,
        ];
      }

      if ($this->currentUser->hasPermission('administer ideas')) {
        $edit_link = [
          '#type' => 'link',
          '#title' => $this->t('Edit'),
          '#url' => $idea->toUrl('edit-form'),
          '#attributes' => [
            'class' => ['ideas-action-link'],
          ],
        ];
      }
      elseif ($idea->isOpen() && $this->currentUser->hasPermission('create ideas')) {
        $edit_link = [
          '#lazy_builder' => ['ideas.lazy_builder:buildEditLink', [(int) $idea->id()]],
          '#create_placeholder' => TRUE,
        ];
      }
    }

    $merge_access = $idea->access('merge', $this->currentUser, TRUE);
    $cacheability->addCacheableDependency($merge_access);
    $merge_url = NULL;
    if ($merge_access->isAllowed()) {
      $generated_merge = Url::fromRoute('entity.idea.merge_form', ['idea' => $idea->id()])->toString(TRUE);
      $cacheability->addCacheableDependency($generated_merge);
      $merge_url = $generated_merge->getGeneratedUrl();
    }

    $board_url = NULL;
    if ($this->currentUser->hasPermission('view ideas') || $this->currentUser->hasPermission('administer ideas')) {
      $generated_board = Url::fromRoute('ideas.board')->toString(TRUE);
      $cacheability->addCacheableDependency($generated_board);
      $board_url = $generated_board->getGeneratedUrl();
    }

    $build = [
      '#theme' => 'idea_detail',
      '#idea_id' => (int) $idea->id(),
      '#description' => $idea->getDescription(),
      '#status_key' => $idea->getStatus(),
      '#status_label' => $idea->getStatusLabel(),
      '#is_published' => $idea->isPublished(),
      '#vote_count' => $idea->getVoteCount(),
      '#vote_form' => $vote_form,
      '#edit_link' => $edit_link,
      '#merge_url' => $merge_url,
      '#board_url' => $board_url,
      '#attached' => [
        'library' => ['ideas/board'],
      ],
    ];
    $cacheability->applyTo($build);

    return $build;
  }

}
