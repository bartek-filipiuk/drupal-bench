<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Idea;
use Drupal\ideas\IdeaStorage;

/**
 * Merges a duplicate into a moderator-selected idea.
 */
final class MergeForm extends FormBase {

  public function __construct(protected IdeaStorage $storage) {}

  /**
   * Prevents moderators from changing the destination of an existing redirect.
   */
  public function access(Idea $idea): AccessResult {
    return AccessResult::allowedIf($idea->mergedInto === NULL)
      ->addCacheTags(['ideas:' . $idea->id]);
  }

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
    $form_state->set('source', $idea->id);
    $form['source'] = [
      '#type' => 'item',
      '#markup' => $this->t('Votes for %title will move to the selected idea. Each account will count once.', ['%title' => $idea->title]),
    ];
    $targets = $this->storage->mergeTargets($idea->id);
    foreach ($targets as $id => $title) {
      $targets[$id] = $this->t('@title (#@id)', ['@title' => $title, '@id' => $id]);
    }
    $form['target'] = [
      '#type' => 'select',
      '#title' => $this->t('Merge into'),
      '#options' => $targets,
      '#required' => TRUE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['merge'] = [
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
    $source = $form_state->get('source');
    $target = (int) $form_state->getValue('target');
    if (!$this->storage->merge($source, $target)) {
      $this->messenger()->addError($this->t('These ideas can no longer be merged.'));
      $form_state->setRedirect('ideas.view', ['idea' => $source]);
      return;
    }
    $form_state->setRedirect('ideas.view', ['idea' => $target]);
  }

}
