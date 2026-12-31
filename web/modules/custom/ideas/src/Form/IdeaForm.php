<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\IdeaOperations;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates and edits an idea using its field widgets.
 */
final class IdeaForm extends ContentEntityForm {

  /**
   * The board's write operations.
   */
  protected IdeaOperations $operations;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->operations = $container->get(IdeaOperations::class);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): void {
    if ($this->entity->isNew()) {
      $this->entity->save();
    }
    elseif (!$this->operations->update($this->entity)) {
      $this->messenger()->addError($this->t('This idea can no longer be edited.'));
    }
    $form_state->setRedirectUrl($this->entity->toUrl());
  }

}
