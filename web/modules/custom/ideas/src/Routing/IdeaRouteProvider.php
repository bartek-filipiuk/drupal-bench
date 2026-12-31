<?php

declare(strict_types=1);

namespace Drupal\ideas\Routing;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\DefaultHtmlRouteProvider;
use Drupal\ideas\Controller\IdeaViewController;
use Symfony\Component\Routing\Route;

/**
 * Provides the routes of ideas.
 */
class IdeaRouteProvider extends DefaultHtmlRouteProvider {

  /**
   * {@inheritdoc}
   */
  protected function getCanonicalRoute(EntityTypeInterface $entity_type): ?Route {
    $route = parent::getCanonicalRoute($entity_type);
    if ($route) {
      $defaults = $route->getDefaults();
      unset($defaults['_entity_view']);
      $route->setDefaults(['_controller' => IdeaViewController::class . '::viewOrRedirect'] + $defaults);
      // The vote button has to be in the HTML itself, not to be put there by
      // JavaScript.
      $route->setOption('_no_big_pipe', TRUE);
    }
    return $route;
  }

}
