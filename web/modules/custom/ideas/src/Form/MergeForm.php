<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVotes;

/**
 * Merges a duplicate into another idea.
 */
class MergeForm extends FormBase {

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected IdeaVotes $votes,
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
    $form_state->set('idea_id', $idea->id());
    $form['description'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('The votes for %title move to the idea you choose, and its address will lead there. This cannot be undone.', ['%title' => $idea->label()]),
    ];
    $form['target'] = [
      '#type' => 'select',
      '#title' => $this->t('Merge into'),
      '#options' => $this->getTargets((int) $idea->id()),
      '#empty_option' => $this->t('- Select -'),
      '#required' => TRUE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Merge'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $storage = $this->entityTypeManager->getStorage('idea');
    $idea = $storage->load($form_state->get('idea_id'));
    $target = $storage->load($form_state->getValue('target'));
    if ($idea && $target && $this->votes->merge($idea, $target)) {
      $this->messenger()->addStatus($this->t('The idea has been merged.'));
      $form_state->setRedirectUrl($target->toUrl());
    }
    else {
      $this->messenger()->addError($this->t('The idea was not merged: one of the two ideas has just been merged or deleted.'));
    }
  }

  /**
   * Gets the ideas that can be chosen.
   *
   * @return string[]
   *   The titles, keyed by ID. Duplicates tend to have the same title, these
   *   get their ID added.
   */
  protected function getTargets(int $idea_id): array {
    // There can be many ideas, and only the titles are needed.
    $titles = $this->database->select('idea', 'i')
      ->fields('i', ['id', 'title'])
      ->condition('i.id', $idea_id, '<>')
      ->isNull('i.merged_into')
      ->orderBy('i.title')
      ->orderBy('i.id')
      ->execute()
      ->fetchAllKeyed();
    $uses = array_count_values($titles);
    foreach ($titles as $id => $title) {
      if ($uses[$title] > 1) {
        $titles[$id] = "$title ($id)";
      }
    }
    return $titles;
  }

}
