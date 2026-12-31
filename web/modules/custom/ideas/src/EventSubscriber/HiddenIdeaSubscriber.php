<?php

declare(strict_types=1);

namespace Drupal\ideas\EventSubscriber;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\EventSubscriber\HttpExceptionSubscriberBase;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\ideas\Entity\Idea;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * Answers "not found" instead of "access denied" for hidden ideas.
 *
 * A hidden idea exists only for moderators, so its address must not differ from
 * one that was never used.
 */
class HiddenIdeaSubscriber extends HttpExceptionSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function getHandledFormats(): array {
    return ['html'];
  }

  /**
   * Handles a 403 error.
   */
  public function on403(ExceptionEvent $event): void {
    $idea = $event->getRequest()->attributes->get('idea');
    if (!$idea instanceof Idea || !$idea->isHidden() || $idea->access('view')) {
      return;
    }
    $exception = $event->getThrowable();
    $cacheability = $exception instanceof CacheableDependencyInterface
      ? CacheableMetadata::createFromObject($exception)
      : (new CacheableMetadata())->setCacheMaxAge(0);
    $cacheability->addCacheableDependency($idea->access('view', NULL, TRUE));
    $event->setThrowable(new CacheableNotFoundHttpException($cacheability, '', $exception));
  }

}
