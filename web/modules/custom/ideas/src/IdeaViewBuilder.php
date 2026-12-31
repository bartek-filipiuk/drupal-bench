<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Shows an idea with its number of votes.
 */
class IdeaViewBuilder extends EntityViewBuilder {

  use StringTranslationTrait;

  /**
   * {@inheritdoc}
   */
  public function buildComponents(array &$build, array $entities, array $displays, $view_mode): void {
    parent::buildComponents($build, $entities, $displays, $view_mode);
    foreach ($entities as $key => $idea) {
      $build[$key]['votes'] = [
        '#type' => 'inline_template',
        '#template' => '<div>{{ label }}: <span data-idea-votes="{{ id }}">{{ votes }}</span></div>',
        '#context' => [
          'label' => $this->t('Votes'),
          'id' => $idea->id(),
          'votes' => $idea->get('votes')->value,
        ],
        '#weight' => 10,
      ];
    }
  }

}
