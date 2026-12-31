<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\ParamConverter\ParamConverterInterface;
use Symfony\Component\Routing\Route;

/**
 * Loads the same idea for route access checks and page or form building.
 */
final class IdeaConverter implements ParamConverterInterface {

  public function __construct(protected IdeaStorage $storage) {}

  /**
   * {@inheritdoc}
   */
  public function applies($definition, $name, Route $route): bool {
    return ($definition['type'] ?? NULL) === 'ideas';
  }

  /**
   * {@inheritdoc}
   */
  public function convert($value, $definition, $name, array $defaults): ?Idea {
    return $this->storage->load((int) $value);
  }

}
