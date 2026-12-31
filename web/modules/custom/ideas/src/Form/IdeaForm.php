<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\IdeaBoard;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Creates ideas and edits existing submissions.
 */
final class IdeaForm extends FormBase {

  public function __construct(protected IdeaBoard $board) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_idea_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?string $id = NULL): array {
    if ($id === NULL && !$this->board->canCreate()) {
      throw new AccessDeniedHttpException();
    }
    if ($id !== NULL) {
      $form_state->set('id', (int) $id);
      $idea = $this->board->load((int) $id, 'edit');
      $form['version'] = ['#type' => 'hidden', '#default_value' => (string) $idea->version];
      $form['#cache']['tags'][] = "idea:$id";
    }
    $form['#cache']['contexts'] = ['user', 'user.permissions'];
    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Title'),
      '#required' => TRUE,
      '#maxlength' => 255,
      '#default_value' => $idea->title ?? '',
    ];
    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#required' => TRUE,
      '#default_value' => $idea->description ?? '',
    ];
    if (isset($idea) && $this->board->canModerate()) {
      $form['status'] = [
        '#type' => 'select',
        '#title' => $this->t('Status'),
        '#required' => TRUE,
        '#options' => $this->board->statuses(),
        '#default_value' => $idea->status,
      ];
      $form['published'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Published'),
        '#default_value' => $idea->published,
      ];
    }
    $form['save'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $input = $form_state->getUserInput();
    if (isset($form['version'])) {
      if (($input['version'] ?? NULL) !== $form['version']['#default_value']) {
        $form_state->setErrorByName('title', $this->t('This idea has changed. Reload the page before saving.'));
      }
    }
    elseif (!is_string($input['form_build_id'] ?? NULL) || $input['form_build_id'] === '') {
      $form_state->setErrorByName('title', $this->t('Reload the form and try again.'));
    }
    if (is_array($form_state->getValue('status'))) {
      $form_state->setErrorByName('status', $this->t('Select one status.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $values = $form_state->getValues();
    // Drupal may have generated a new build ID while processing this POST.
    $values['form_build_id'] = $form_state->getUserInput()['form_build_id'] ?? NULL;
    $id = $this->board->save($values, $form_state->get('id'));
    $form_state->setRedirect('ideas.view', ['id' => $id]);
  }

}
