<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaOperations;

/**
 * Lets a moderator select a surviving idea without JavaScript.
 */
final class MergeForm extends FormBase {

  public function __construct(
    protected Connection $database,
    protected IdeaOperations $operations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_merge_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Idea $idea = NULL): array {
    $form_state->set('source', $idea->id());
    $options = $this->database->select('ideas_idea', 'i')
      ->fields('i', ['id', 'title'])
      ->isNull('merged_into')
      ->condition('id', $idea->id(), '<>')
      ->orderBy('title')
      ->execute()->fetchAllKeyed();
    $frequency = array_count_values($options);
    foreach ($options as $id => $title) {
      if ($frequency[$title] > 1) {
        $options[$id] = "$title (#$id)";
      }
    }
    $form['#cache']['tags'][] = 'idea_list';
    $form['target'] = [
      '#type' => 'select',
      '#title' => $this->t('Merge into'),
      '#options' => $options,
      '#required' => TRUE,
      '#description' => $this->t('Move votes from %title to the selected idea and redirect visitors there. Each account will count once.', ['%title' => $idea->label()]),
    ];
    $form['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Merge'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $target = (int) $form_state->getValue('target');
    if ($this->operations->merge((int) $form_state->get('source'), $target)) {
      $form_state->setRedirect('entity.idea.canonical', ['idea' => $target]);
    }
    else {
      $this->messenger()->addError($this->t('One of these ideas is no longer available for merging.'));
      $form_state->setRedirect('entity.idea.collection');
    }
  }

}
