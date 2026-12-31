<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\IdeaBoard;

/**
 * Merges duplicate ideas.
 */
final class MergeForm extends FormBase {

  public function __construct(protected IdeaBoard $board) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_merge_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?string $id = NULL): array {
    $form_state->set('id', (int) $id);
    $options = $this->board->targets((int) $id);
    $form['#cache'] = ['tags' => ['ideas_list'], 'contexts' => ['user.permissions']];
    if (!$options) {
      $form['empty'] = ['#markup' => $this->t('There are no other ideas to merge into.')];
      return $form;
    }
    foreach ($options as $key => $title) {
      $options[$key] = "$title (#$key)";
    }
    $form['target'] = [
      '#type' => 'select',
      '#title' => $this->t('Merge into'),
      '#description' => $this->t('Votes will move to the selected idea. This cannot be undone.'),
      '#required' => TRUE,
      '#options' => $options,
    ];
    $form['merge'] = [
      '#type' => 'submit',
      '#value' => $this->t('Merge'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (is_array($form_state->getValue('target'))) {
      $form_state->setErrorByName('target', $this->t('Select one idea to merge into.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $target = (int) $form_state->getValue('target');
    $this->board->merge($form_state->get('id'), $target);
    $form_state->setRedirect('ideas.view', ['id' => $target]);
  }

}
