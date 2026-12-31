<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\IdeaBoard;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Adds or removes the current account's vote.
 */
final class VoteForm extends FormBase {

  public function __construct(protected IdeaBoard $board) {}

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
    $voted = $this->board->voted($id);
    $form['vote_action'] = [
      '#type' => 'hidden',
      '#default_value' => $voted ? 'remove' : 'add',
    ];
    $form['vote'] = [
      '#type' => 'submit',
      '#value' => $voted ? $this->t('Remove vote') : $this->t('Vote'),
      '#button_type' => $voted ? 'secondary' : 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = $form_state->get('id');
    $add = match ($form_state->getValue('vote_action')) {
      'add' => TRUE,
      'remove' => FALSE,
      default => throw new BadRequestHttpException(),
    };
    $this->board->vote($id, $add);
    $form_state->setRedirect('ideas.view', ['id' => $id]);
  }

}
