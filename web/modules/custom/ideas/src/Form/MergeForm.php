<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\IdeaStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Merges a duplicate into an existing idea.
 */
final class MergeForm extends FormBase {

  public function __construct(
    protected IdeaStorage $storage,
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
  public function buildForm(array $form, FormStateInterface $form_state, ?int $id = NULL): array {
    $idea = $this->storage->load($id);
    if (!$idea || $idea->mergedInto !== NULL) {
      throw new NotFoundHttpException();
    }
    $form_state->set('source', $id);
    $form['notice'] = [
      '#markup' => $this->t('Merging %title moves its votes and redirects its address. This cannot be undone.', ['%title' => $idea->title]),
    ];
    $options = $this->storage->destinations($id);
    $counts = array_count_values($options);
    foreach ($options as $key => $title) {
      if ($counts[$title] > 1) {
        $options[$key] = "$title (#$key)";
      }
    }
    $form['target'] = [
      '#type' => 'select',
      '#title' => $this->t('Merge into'),
      '#required' => TRUE,
      '#options' => $options,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['merge'] = [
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
    if (!$this->storage->merge($form_state->get('source'), $target)) {
      $this->messenger()->addError($this->t('One of these ideas is no longer available for merging.'));
      $form_state->setRedirect('ideas.board');
      return;
    }
    $form_state->setRedirect('ideas.view', ['id' => $target]);
  }

}
