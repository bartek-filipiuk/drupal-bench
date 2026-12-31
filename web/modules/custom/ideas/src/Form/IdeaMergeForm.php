<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\ideas\Service\IdeaMergeManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * No-JS moderator form for merging a duplicate Idea into another Idea.
 */
final class IdeaMergeForm extends FormBase {

  /**
   * Maximum number of merge target options rendered in the no-JS select.
   */
  private const int MAX_OPTIONS = 500;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly IdeaMergeManager $mergeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('entity_type.manager'),
      $container->get('ideas.merge_manager'),
    );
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
  public function buildForm(array $form, FormStateInterface $form_state, ?IdeaInterface $idea = NULL): array {
    if (!$idea instanceof IdeaInterface || $idea->id() === NULL) {
      return [];
    }

    $source_id = (int) $idea->id();
    $form['source_id'] = [
      '#type' => 'value',
      '#value' => $source_id,
    ];

    $form['source_summary'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Merging %title transfers its votes (deduplicated) to the target idea and redirects visitors there.', [
        '%title' => $idea->getTitle(),
      ]),
    ];

    // shortcut: no-JS <select> capped at 500 targets per S3/AC11; add a
    // server-side search step if published ideas exceed 500.
    $rows = $this->database->select('idea', 'i')
      ->fields('i', ['id', 'title'])
      ->condition('i.published', 1)
      ->isNull('i.merged_into')
      ->condition('i.id', $source_id, '<>')
      ->orderBy('i.vote_count', 'DESC')
      ->orderBy('i.created', 'DESC')
      ->orderBy('i.id', 'DESC')
      ->range(0, self::MAX_OPTIONS)
      ->execute()
      ->fetchAll();

    $options = [];
    foreach ($rows as $row) {
      $options[(string) $row->id] = (string) $row->title;
    }

    if ($options === []) {
      $form['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('There are no other published ideas available to merge into.'),
      ];
    }
    else {
      $form['target_id'] = [
        '#type' => 'select',
        '#title' => $this->t('Merge into'),
        '#options' => $options,
        '#empty_option' => $this->t('- Select -'),
        '#required' => TRUE,
      ];

      $form['actions'] = [
        '#type' => 'actions',
      ];
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Merge'),
      ];
    }

    $form['#cache'] = [
      'tags' => array_merge($idea->getCacheTags(), ['idea_list']),
      'contexts' => ['user.permissions'],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $source_id = (int) $form_state->getValue('source_id');
    $raw_target = $form_state->getValue('target_id');
    $target_id = is_numeric($raw_target) ? (int) $raw_target : 0;

    if ($target_id <= 0) {
      $form_state->setErrorByName('target_id', $this->t('Select a valid target idea.'));
      return;
    }

    if ($target_id === $source_id) {
      $form_state->setErrorByName('target_id', $this->t('An idea cannot be merged into itself.'));
      return;
    }

    $storage = $this->entityTypeManager->getStorage('idea');
    $source = $storage->load($source_id);
    $target = $storage->load($target_id);

    if (!$source instanceof IdeaInterface || $source->isMerged()) {
      $form_state->setError($form, $this->t('This idea can no longer be merged.'));
      return;
    }

    if (!$target instanceof IdeaInterface || !$target->isPublished() || $target->isMerged()) {
      $form_state->setErrorByName('target_id', $this->t('The selected target idea must be published and not merged.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $source_id = (int) $form_state->getValue('source_id');
    $target_id = (int) $form_state->getValue('target_id');

    $storage = $this->entityTypeManager->getStorage('idea');
    $source = $storage->load($source_id);
    $target = $storage->load($target_id);

    if (!$source instanceof IdeaInterface || !$target instanceof IdeaInterface) {
      $this->messenger()->addError($this->t('Unable to complete merge because one of the ideas could not be loaded.'));
      return;
    }

    try {
      $this->mergeManager->merge($source, $target);
    }
    catch (\InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
      return;
    }

    $this->messenger()->addStatus($this->t('Merged idea into %target.', [
      '%target' => $target->getTitle(),
    ]));
    $form_state->setRedirect('entity.idea.canonical', ['idea' => $target->id()]);
  }

}
