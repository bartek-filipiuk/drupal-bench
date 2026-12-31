<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Idea;
use Drupal\ideas\IdeaStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Casts or withdraws the signed-in account's own vote.
 */
final class VoteForm extends FormBase {

  public function __construct(protected IdeaStorage $storage) {}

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
    $form_state->set('idea_id', $idea->id);
    $voted = $this->storage->countVotes($idea->id, (int) $this->currentUser()->id());
    // Preserve the intended operation if a user resubmits an old page.
    $form['operation'] = [
      '#type' => 'hidden',
      '#default_value' => $voted ? 'remove' : 'add',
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
    $operation = $form_state->getValue('operation');
    if (!in_array($operation, ['add', 'remove'], TRUE)
      || !$this->storage->setVote($id, $this->currentUser(), $operation === 'add')) {
      throw new AccessDeniedHttpException();
    }
    $form_state->setRedirect('ideas.view', ['idea' => $id]);
  }

}
