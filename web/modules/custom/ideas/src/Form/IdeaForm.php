<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;

/**
 * Adds and edits ideas.
 */
class IdeaForm extends ContentEntityForm {

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    if ($this->entity->isNew()) {
      // A new idea is always published and open, whoever posts it.
      $form['state']['#access'] = FALSE;
      $form['status']['#access'] = FALSE;
    }
    // Sent to the client and back to notice when somebody else saved the idea
    // meanwhile.
    // @see \Drupal\Core\Entity\Plugin\Validation\Constraint\EntityChangedConstraintValidator
    $form['changed'] = [
      '#type' => 'hidden',
      '#default_value' => $this->entity->getChangedTime(),
    ];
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
