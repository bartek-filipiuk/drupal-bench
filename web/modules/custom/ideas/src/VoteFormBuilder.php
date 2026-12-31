<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Security\Attribute\TrustedCallback;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Form\RemoveVoteForm;
use Drupal\ideas\Form\VoteForm;

/**
 * Lazy builder for the vote button of the current user.
 */
class VoteFormBuilder {

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly FormBuilderInterface $formBuilder,
    protected readonly AccountInterface $currentUser,
    protected readonly IdeaVotes $votes,
  ) {}

  /**
   * Builds the button that the current user needs, or nothing.
   */
  #[TrustedCallback]
  public function build(int|string $id): array {
    $build = [];
    /** @var \Drupal\ideas\Entity\Idea|null $idea */
    $idea = $this->entityTypeManager->getStorage('idea')->load($id);
    if (!$idea) {
      return $build;
    }
    $access = $idea->access('vote', $this->currentUser, TRUE);
    $cacheability = CacheableMetadata::createFromObject($access)->addCacheableDependency($idea);
    if ($access->isAllowed()) {
      $cacheability->addCacheContexts(['user']);
      $form = $this->votes->hasVoted($idea, $this->currentUser) ? RemoveVoteForm::class : VoteForm::class;
      $build['form'] = $this->formBuilder->getForm($form, $idea);
    }
    $cacheability->applyTo($build);
    return $build;
  }

}
