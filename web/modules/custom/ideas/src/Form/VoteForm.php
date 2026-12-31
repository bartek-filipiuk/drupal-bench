<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\IdeaOperations;

/**
 * Casts or removes the signed-in user's vote.
 */
final class VoteForm extends FormBase {

  public function __construct(
    protected IdeaOperations $operations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_vote_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $id = NULL): array {
    $form_state->set('idea_id', $id);
    $voted = $this->operations->hasVoted($id);
    $form['#cache']['contexts'][] = 'user';
    $form['vote'] = [
      '#type' => 'hidden',
      '#default_value' => $voted ? '0' : '1',
    ];
    $form['submit'] = [
      '#type' => 'submit',
      '#value' => $voted ? $this->t('Remove vote') : $this->t('Vote'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = $form_state->get('idea_id');
    $this->operations->setVote($id, $form_state->getValue('vote') === '1');
    $form_state->setRedirect('entity.idea.canonical', ['idea' => $id]);
  }

}
