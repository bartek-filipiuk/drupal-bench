<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\ideas\Form\IdeaVoteForm;
use Drupal\ideas\Service\IdeaVoteManager;

/**
 * Lazy builders for per-user elements on Idea detail pages.
 */
final class IdeaLazyBuilder implements TrustedCallbackInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly IdeaVoteManager $voteManager,
    private readonly FormBuilderInterface $formBuilder,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return [
      'buildVoteForm',
      'buildEditLink',
    ];
  }

  /**
   * Builds the per-user voting form for an Idea detail page.
   *
   * @param int $idea_id
   *   The idea entity ID.
   *
   * @return array<string, mixed>
   *   The vote form render array or an empty cacheable render array.
   */
  public function buildVoteForm(int $idea_id): array {
    $idea = $this->entityTypeManager->getStorage('idea')->load($idea_id);
    if (!$idea instanceof IdeaInterface || !$this->voteManager->canVote($idea, $this->currentUser)) {
      return [
        '#cache' => [
          'tags' => ['idea:' . $idea_id],
          'contexts' => ['user.permissions'],
        ],
      ];
    }

    return $this->formBuilder->getForm(IdeaVoteForm::class, $idea);
  }

  /**
   * Builds the owner-dependent Edit link for an authenticated non-moderator.
   *
   * @param int $idea_id
   *   The idea entity ID.
   *
   * @return array<string, mixed>
   *   A link render array when update access is allowed, or an empty cacheable
   *   render array.
   */
  public function buildEditLink(int $idea_id): array {
    $idea = $this->entityTypeManager->getStorage('idea')->load($idea_id);
    if (!$idea instanceof IdeaInterface) {
      return [
        '#cache' => [
          'tags' => ['idea:' . $idea_id],
          'contexts' => ['user.permissions'],
        ],
      ];
    }

    $access = $idea->access('update', $this->currentUser, TRUE);
    $build = [];
    if ($access->isAllowed()) {
      $build = [
        '#type' => 'link',
        '#title' => $this->t('Edit'),
        '#url' => $idea->toUrl('edit-form'),
        '#attributes' => [
          'class' => ['ideas-action-link'],
        ],
      ];
    }

    CacheableMetadata::createFromObject($access)->applyTo($build);
    return $build;
  }

}
