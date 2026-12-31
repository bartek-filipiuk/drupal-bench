<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ideas\IdeaInterface;
use Drupal\ideas\IdeaVotes;

/**
 * A form that is only a button to change the own vote.
 *
 * There is one form for each button, and the page of an idea only has the one
 * that fits. So a button on an outdated page does nothing, instead of the
 * opposite of what it says.
 */
abstract class VoteFormBase extends FormBase {

  public function __construct(
    protected readonly IdeaVotes $votes,
  ) {}

  /**
   * Returns the text of the button.
   */
  abstract protected function getButtonText(): TranslatableMarkup;

  /**
   * Changes the vote.
   *
   * @return bool
   *   FALSE if the votes of the idea can not be changed.
   */
  abstract protected function changeVote(int $idea_id, int $uid): bool;

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?IdeaInterface $idea = NULL): array {
    $form_state->set('idea', $idea);
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->getButtonText(),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $idea = $form_state->get('idea');
    if (!$this->changeVote((int) $idea->id(), (int) $this->currentUser()->id())) {
      $this->messenger()->addError($this->t('Votes on this idea can not be changed any more.'));
    }
    $form_state->setRedirectUrl($idea->toUrl());
  }

}
