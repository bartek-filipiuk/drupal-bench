<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;

/**
 * The form to add and to edit an idea.
 *
 * Who gets to see 'Status' and 'Published' is up to the field access.
 */
class IdeaForm extends ContentEntityForm {

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    if ($this->entity->isNew()) {
      // A new idea is always open and published.
      $form['status']['#access'] = FALSE;
      $form['published']['#access'] = FALSE;
    }
    else {
      // Sent to the browser and back to notice that somebody else saved the
      // idea in the meantime.
      // @see \Drupal\Core\Entity\Plugin\Validation\Constraint\EntityChangedConstraint
      $form['changed'] = [
        '#type' => 'hidden',
        '#default_value' => $this->entity->getChangedTime(),
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('The idea has been saved.'));
    $form_state->setRedirectUrl($this->entity->toUrl());
    return $result;
  }

}
