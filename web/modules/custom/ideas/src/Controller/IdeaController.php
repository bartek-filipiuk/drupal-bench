<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Form\VoteForm;
use Symfony\Component\HttpFoundation\Request;

/**
 * The pages of ideas.
 */
class IdeaController extends ControllerBase {

  /**
   * Shows an idea with its number of votes and the button to vote.
   *
   * @return array<string, mixed>
   *   The page.
   */
  public function view(Idea $idea, Request $request): array {
    $build = [
      'idea' => $this->entityTypeManager()->getViewBuilder('idea')->view($idea),
      'votes' => [
        '#type' => 'container',
        'label' => ['#plain_text' => $this->t('Votes:') . ' '],
        'number' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#attributes' => ['data-idea-votes' => $idea->id()],
          '#value' => $idea->get('votes')->value,
        ],
      ],
    ];

    $access = $idea->access('vote', return_as_object: TRUE);
    if ($access->isAllowed()) {
      // Not a lazy builder: BigPipe would leave the button out of the first
      // response.
      $build['vote'] = $this->formBuilder()->getForm(VoteForm::class, $idea);
    }
    elseif ($request->request->get('form_id') === 'ideas_vote_form' && $this->currentUser()->isAuthenticated()) {
      // Sent from a page that was opened before voting was closed. Without the
      // form nothing handles the request, and nothing would say so.
      $this->messenger()->addError($this->t('Voting on this idea is closed.'));
    }

    CacheableMetadata::createFromObject($idea)
      ->addCacheableDependency($access)
      ->applyTo($build);
    return $build;
  }

}
