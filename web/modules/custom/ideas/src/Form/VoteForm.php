<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVoting;

/**
 * The button to vote on an idea or to take the vote back.
 *
 * Only for people who may vote on the idea, which the caller checks.
 */
class VoteForm extends FormBase {

  public function __construct(protected IdeaVoting $voting) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_vote_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\ideas\Entity\Idea|null $idea
   *   The idea to vote on.
   *
   * @return array<string, mixed>
   *   The form with one button.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Idea $idea = NULL): array {
    assert($idea !== NULL);
    $form_state->set('idea_id', (int) $idea->id());
    $voted = $this->voting->hasVoted((int) $idea->id(), (int) $this->currentUser()->id());
    $form['#cache']['contexts'][] = 'user';
    $form['button'] = [
      '#type' => 'submit',
      '#name' => $voted ? 'unvote' : 'vote',
      '#value' => $voted ? $this->t('Remove vote') : $this->t('Vote'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Not the triggering element: the form is built again for this request, and
    // when the vote has changed since the page was opened, it has the other
    // button. Core then takes that one as pressed.
    $input = $form_state->getUserInput();
    $arguments = [$form_state->get('idea_id'), (int) $this->currentUser()->id()];
    $done = match (TRUE) {
      isset($input['vote']) => $this->voting->vote(...$arguments),
      isset($input['unvote']) => $this->voting->unvote(...$arguments),
      default => TRUE,
    };
    if (!$done) {
      $this->messenger()->addError($this->t('Voting on this idea is closed.'));
    }
  }

}
