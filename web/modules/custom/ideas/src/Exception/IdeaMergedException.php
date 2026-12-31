<?php

declare(strict_types=1);

namespace Drupal\ideas\Exception;

use Drupal\Core\Entity\EntityStorageException;

/**
 * Thrown when attempting to save an Idea that has already been merged.
 */
final class IdeaMergedException extends EntityStorageException {}
