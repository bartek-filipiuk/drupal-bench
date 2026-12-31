<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\ideas\IdeaInterface;
use Drupal\ideas\IdeaMerger;

/**
 * Merges a duplicate into another idea.
 */
class IdeaMergeForm extends FormBase {

  public function __construct(
    protected readonly Connection $database,
    protected readonly IdeaMerger $merger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_merge';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?IdeaInterface $idea = NULL): array {
    $form_state->set('idea', $idea);
    $form['help'] = [
      '#type' => 'item',
      '#title' => $idea->label(),
      '#markup' => $this->t('The votes for this idea move to the other one, and its address leads there. This can not be undone.'),
    ];
    $form['target'] = [
      '#type' => 'select',
      '#title' => $this->t('Merge into'),
      '#options' => $this->getTargetOptions((int) $idea->id()),
      '#empty_option' => $this->t('- Select -'),
      '#required' => TRUE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Merge'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $idea = $form_state->get('idea');
    $target_id = (int) $form_state->getValue('target');
    if ($this->merger->merge((int) $idea->id(), $target_id)) {
      $this->messenger()->addStatus($this->t('%title has been merged into this idea.', ['%title' => $idea->label()]));
      $form_state->setRedirectUrl(Url::fromRoute('entity.idea.canonical', ['idea' => $target_id]));
    }
    else {
      $this->messenger()->addError($this->t('Nothing was merged, because one of the ideas has just been merged or deleted.'));
      $form_state->setRedirectUrl(Url::fromRoute('entity.idea.collection'));
    }
  }

  /**
   * Returns the ideas to choose from.
   *
   * Read from the table, because there can be too many to load them all.
   */
  protected function getTargetOptions(int $source_id): array {
    $ideas = $this->database->select('idea', 'i')
      ->fields('i', ['id', 'title', 'status'])
      ->condition('id', $source_id, '<>')
      ->isNull('merged_into')
      ->orderBy('title')
      ->orderBy('id')
      ->execute()
      ->fetchAllAssoc('id');

    // Duplicates tend to have the same title.
    $same_title = array_count_values(array_map(static fn (object $idea): string => mb_strtolower($idea->title), $ideas));
    $options = $hidden = [];
    foreach ($ideas as $id => $idea) {
      $label = $same_title[mb_strtolower($idea->title)] > 1 ? $idea->title . ' (' . $id . ')' : $idea->title;
      if ($idea->status) {
        $options[$id] = $label;
      }
      else {
        $hidden[$id] = $label;
      }
    }
    if ($hidden) {
      $options[(string) $this->t('Not published')] = $hidden;
    }
    return $options;
  }

}
