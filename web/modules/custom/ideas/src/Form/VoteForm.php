<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\IdeaStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Casts or removes the signed-in user's vote.
 */
final class VoteForm extends FormBase {

  public function __construct(
    protected IdeaStorage $storage,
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
    $form_state->set('id', $id);
    $voted = $this->storage->countVotes($id, (int) $this->currentUser()->id());
    // Preserve the requested action across a double submit or a stale tab.
    $form['cast'] = ['#type' => 'hidden', '#default_value' => $voted ? '0' : '1'];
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
    $id = $form_state->get('id');
    if (!$this->storage->setVote($id, $this->currentUser(), (bool) $form_state->getValue('cast'))) {
      throw new AccessDeniedHttpException();
    }
    $form_state->setRedirect('ideas.view', ['id' => $id]);
  }

}
