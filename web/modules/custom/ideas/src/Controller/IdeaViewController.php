<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Entity\Controller\EntityViewController;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\ideas\Entity\Idea;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shows an idea.
 */
class IdeaViewController extends EntityViewController {

  /**
   * Shows an idea, or leads to the one it was merged into.
   */
  public function viewOrRedirect(Idea $idea): array|Response {
    $target = $idea->getMergedInto();
    if (!$target) {
      return $this->view($idea);
    }
    $url = $target->toUrl()->setAbsolute()->toString(TRUE);
    $response = new LocalRedirectResponse($url->getGeneratedUrl(), Response::HTTP_MOVED_PERMANENTLY);
    return $response->addCacheableDependency($url)
      ->addCacheableDependency($idea)
      ->addCacheableDependency($target);
  }

}
