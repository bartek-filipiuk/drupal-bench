<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\ideas\Exception\IdeaMergedException;

/**
 * Add and edit form for Idea entities.
 */
final class IdeaForm extends ContentEntityForm {

  /**
   * System-managed fields never exposed on the Idea form.
   */
  private const array HIDDEN_FIELDS = [
    'uid',
    'vote_count',
    'merged_into',
    'created',
    'changed',
  ];

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);

    foreach (self::HIDDEN_FIELDS as $field_name) {
      if (isset($form[$field_name])) {
        $form[$field_name]['#access'] = FALSE;
      }
    }

    // /ideas/add always shows ONLY Title, Description, and Save (even for
    // moderators). Status and Published appear only on /ideas/{id}/edit for
    // moderators with 'administer ideas'.
    $can_moderate_fields = !$this->entity->isNew()
      && $this->currentUser()->hasPermission('administer ideas');

    foreach (['status', 'published'] as $mod_field) {
      if (isset($form[$mod_field])) {
        $form[$mod_field]['#access'] = $can_moderate_fields;
      }
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    $actions = parent::actions($form, $form_state);
    $actions['submit']['#value'] = $this->t('Save');
    unset($actions['delete']);
    return $actions;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $entity = $this->entity;
    $is_new = $entity->isNew();

    if ($is_new && $entity instanceof IdeaInterface) {
      // Defense-in-depth: new ideas always start published, Open, with 0 votes.
      $entity->setStatus(IdeaInterface::STATUS_OPEN);
      $entity->setPublished();
      $entity->setVoteCount(0);
    }

    try {
      $status = parent::save($form, $form_state);
    }
    catch (IdeaMergedException $e) {
      if ($is_new) {
        throw $e;
      }
      $this->messenger()->addError($this->t('This idea was merged and can no longer be edited.'));
      $form_state->setRedirect('entity.idea.canonical', ['idea' => $entity->id()]);
      return 0;
    }

    $this->messenger()->addStatus($is_new ? $this->t('Idea created.') : $this->t('Idea saved.'));
    $form_state->setRedirect('entity.idea.canonical', ['idea' => $entity->id()]);

    return $status;
  }

}
