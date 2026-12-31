<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaMerger;

/**
 * The form to merge an idea into another one.
 */
class MergeForm extends FormBase {

  use AutowireTrait;

  public function __construct(
    protected readonly Connection $database,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly IdeaMerger $merger,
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
    $form_state->set('idea', $idea);
    $form['help'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('The votes for %title move to the other idea, and its address will lead there. This cannot be undone.', ['%title' => $idea->label()]),
    ];
    $form['target'] = [
      '#type' => 'select',
      '#title' => $this->t('Merge into'),
      '#options' => $this->getOptions($idea),
      '#empty_option' => $this->t('- Select -'),
      '#required' => TRUE,
    ];
    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Merge'),
    ];
    return $form;
  }

  /**
   * Gets the ideas to choose from: all others that are not merged themselves.
   */
  protected function getOptions(Idea $idea): array {
    // Only the titles, because loading every idea would be slow.
    $rows = $this->database->select('idea', 'i')
      ->fields('i', ['id', 'title', 'published'])
      ->condition('id', $idea->id(), '<>')
      ->isNull('merged_into')
      ->orderBy('title')
      ->orderBy('id')
      ->execute()
      ->fetchAll();

    // Duplicates often have the same title. Those need the ID as well.
    $same_title = array_count_values(array_map(fn ($row) => $row->title, $rows));
    $published = $hidden = [];
    foreach ($rows as $row) {
      $label = $same_title[$row->title] > 1 ? "$row->title ($row->id)" : $row->title;
      if ($row->published) {
        $published[$row->id] = $label;
      }
      else {
        $hidden[$row->id] = $label;
      }
    }
    // Votes that move to a hidden idea disappear from the board, so make it
    // clear which ones these are.
    if ($hidden) {
      $published[(string) $this->t('Not published')] = $hidden;
    }
    return $published;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    /** @var \Drupal\ideas\Entity\Idea $idea */
    $idea = $form_state->get('idea');
    /** @var \Drupal\ideas\Entity\Idea|null $target */
    $target = $this->entityTypeManager->getStorage('idea')->load($form_state->getValue('target'));
    if (!$target || !$this->merger->merge($idea, $target)) {
      $this->messenger()->addError($this->t('The ideas could not be merged, because one of them has just been merged or deleted.'));
      $form_state->setRebuild();
      return;
    }
    $this->messenger()->addStatus($this->t('%title has been merged into this idea.', ['%title' => $idea->label()]));
    $form_state->setRedirectUrl($target->toUrl());
  }

}
