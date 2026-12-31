<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;

/**
 * The form to add and edit an idea.
 *
 * Field access decides who gets the status and published fields.
 *
 * @see \Drupal\ideas\IdeaAccessControlHandler::checkFieldAccess()
 */
class IdeaForm extends ContentEntityForm {

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    /** @var \Drupal\ideas\Entity\Idea $idea */
    $idea = $this->entity;
    if (!$idea->isNew()) {
      // Core then refuses to overwrite what somebody else saved meanwhile.
      // @see \Drupal\Core\Entity\Plugin\Validation\Constraint\EntityChangedConstraint
      $form['changed'] = [
        '#type' => 'hidden',
        '#default_value' => $idea->getChangedTime(),
      ];
    }
    return parent::form($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('The idea %title has been saved.', ['%title' => $this->entity->label()]));
    $form_state->setRedirectUrl($this->entity->toUrl());
    return $result;
  }

}
