<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Entity\Idea;

/**
 * The form to add and edit an idea.
 *
 * Which fields it shows follows from field access.
 *
 * @see \Drupal\ideas\IdeaAccessControlHandler::checkFieldAccess()
 */
class IdeaForm extends ContentEntityForm {

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form with the fields of the idea.
   */
  public function form(array $form, FormStateInterface $form_state): array {
    assert($this->entity instanceof Idea);
    // Sent back with the form, for the check that nobody saved meanwhile.
    // @see \Drupal\Core\Entity\Plugin\Validation\Constraint\EntityChangedConstraintValidator
    $form['changed'] = [
      '#type' => 'hidden',
      '#default_value' => $this->entity->getChangedTime(),
    ];
    return parent::form($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    assert($this->entity instanceof Idea);
    $result = parent::save($form, $form_state);
    if ($this->entity->get('merged_into')->isEmpty()) {
      $this->messenger()->addStatus($this->t('The idea has been saved.'));
    }
    else {
      // A merged idea has no edit form, so the merge came after the validation.
      // @see \Drupal\ideas\Entity\Idea::preSave()
      $this->messenger()->addWarning($this->t('The idea has been merged into another one meanwhile. Your changes to its title, description and status have not been saved.'));
    }
    $form_state->setRedirectUrl($this->entity->toUrl());
    return $result;
  }

}
