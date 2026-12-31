<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityViewBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Builds the page of an idea.
 */
class IdeaViewBuilder extends EntityViewBuilder {

  /**
   * The votes.
   */
  protected IdeaVotes $votes;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = parent::createInstance($container, $entity_type);
    $instance->votes = $container->get(IdeaVotes::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildComponents(array &$build, array $entities, array $displays, $view_mode): void {
    parent::buildComponents($build, $entities, $displays, $view_mode);

    $votes = $this->votes->count(array_map(fn ($idea) => $idea->id(), $entities));
    foreach ($entities as $key => $idea) {
      $build[$key]['votes'] = [
        '#type' => 'container',
        '#weight' => 20,
        'label' => ['#markup' => $this->t('Votes:') . ' '],
        'number' => static::buildNumber($idea->id(), $votes[$idea->id()]),
      ];
      if ($view_mode === 'full') {
        // The rest of the page is the same for everybody and stays cached.
        $build[$key]['vote_form'] = [
          '#lazy_builder' => [VoteFormBuilder::class . ':build', [$idea->id()]],
          '#create_placeholder' => TRUE,
          '#weight' => 30,
        ];
      }
    }
  }

  /**
   * Builds the element with the number of votes.
   */
  public static function buildNumber(int|string $id, int $votes): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#attributes' => ['data-idea-votes' => $id],
      '#value' => $votes,
    ];
  }

}
