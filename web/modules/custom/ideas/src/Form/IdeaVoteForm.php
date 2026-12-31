<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\ideas\Service\IdeaVoteManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * CSRF-protected, double-click-safe voting form for Idea detail pages.
 */
final class IdeaVoteForm extends FormBase {

  public function __construct(
    private readonly IdeaVoteManager $voteManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('ideas.vote_manager'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_vote_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?IdeaInterface $idea = NULL): array {
    if (!$idea instanceof IdeaInterface || !$this->voteManager->canVote($idea, $this->currentUser())) {
      return [];
    }

    $idea_id = (int) $idea->id();
    $has_voted = $this->voteManager->hasVoted($idea_id, $this->currentUser());

    $form['idea_id'] = [
      '#type' => 'value',
      '#value' => $idea_id,
    ];

    // Use #default_value (not #value) so a double-clicked stale POST preserves
    // the original 'vote'/'unvote' intent instead of toggling the opposite way.
    $form['vote_intent'] = [
      '#type' => 'hidden',
      '#default_value' => $has_voted ? 'unvote' : 'vote',
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $has_voted ? $this->t('Remove vote') : $this->t('Vote'),
      '#attributes' => [
        'class' => [
          'ideas-vote-button',
          $has_voted ? 'ideas-vote-button--active' : 'ideas-vote-button--idle',
        ],
      ],
    ];

    $form['#cache'] = [
      'contexts' => ['user', 'user.permissions'],
      'tags' => $idea->getCacheTags(),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $idea_id = (int) $form_state->getValue('idea_id');
    $raw_intent = $form_state->getValue('vote_intent');
    $intent = is_string($raw_intent) ? $raw_intent : '';

    $idea = $this->entityTypeManager->getStorage('idea')->loadUnchanged($idea_id);
    if (!$idea instanceof IdeaInterface || !$this->voteManager->canVote($idea, $this->currentUser())) {
      $this->messenger()->addError($this->t('Voting is no longer available for this idea.'));
      $form_state->setRedirect('entity.idea.canonical', ['idea' => $idea_id]);
      return;
    }

    if ($intent === 'vote') {
      $this->voteManager->vote($idea, $this->currentUser());
    }
    elseif ($intent === 'unvote') {
      $this->voteManager->unvote($idea, $this->currentUser());
    }

    $form_state->setRedirect('entity.idea.canonical', ['idea' => $idea_id]);
  }

}
