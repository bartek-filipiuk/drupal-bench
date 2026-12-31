<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVotes;

/**
 * The button to vote for an idea.
 *
 * Taking the vote back is another form with another address. With one form for
 * both, a click on a button of an outdated page could do the opposite.
 */
class VoteForm extends FormBase {

  use AutowireTrait;

  public function __construct(
    protected readonly IdeaVotes $votes,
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
  public function buildForm(array $form, FormStateInterface $form_state, ?Idea $idea = NULL): array {
    $form_state->set('idea', $idea);
    // The form is shown on the page of the idea.
    $form['#action'] = $this->getActionUrl($idea)->toString();
    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->getButtonLabel(),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    /** @var \Drupal\ideas\Entity\Idea $idea */
    $idea = $form_state->get('idea');
    if (!$this->changeVote($idea)) {
      $this->messenger()->addError($this->t('It is not possible to vote on this idea any more.'));
    }
    $form_state->setRedirectUrl($idea->toUrl());
  }

  /**
   * Gets the address of the form.
   */
  protected function getActionUrl(Idea $idea): Url {
    return Url::fromRoute('entity.idea.vote_form', ['idea' => $idea->id()]);
  }

  /**
   * Gets the text of the button.
   */
  protected function getButtonLabel(): TranslatableMarkup {
    return $this->t('Vote');
  }

  /**
   * Gives or takes back the vote of the current user.
   */
  protected function changeVote(Idea $idea): bool {
    return $this->votes->add($idea, $this->currentUser());
  }

}
