<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVotes;

/**
 * The button to vote for an idea.
 *
 * Voting and taking the vote back are two forms with their own IDs. With one
 * form, a double click on 'Vote' would take the vote back at once: the second
 * request builds the form for somebody who voted already.
 */
class VoteForm extends FormBase {

  public function __construct(protected IdeaVotes $votes) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_vote_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Idea $idea = NULL): array {
    $form_state->set('idea_id', (int) $idea->id());
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->buttonLabel(),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->changeVote($form_state->get('idea_id'), (int) $this->currentUser()->id())) {
      $this->messenger()->addError($this->t('The votes for this idea cannot be changed any more.'));
    }
  }

  /**
   * The text on the button.
   */
  protected function buttonLabel(): TranslatableMarkup {
    return $this->t('Vote');
  }

  /**
   * Does what the button says.
   *
   * @return bool
   *   FALSE when the votes cannot be changed any more.
   */
  protected function changeVote(int $idea_id, int $uid): bool {
    return $this->votes->add($idea_id, $uid);
  }

}
