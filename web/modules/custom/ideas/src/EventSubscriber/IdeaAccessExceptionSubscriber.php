<?php

declare(strict_types=1);

namespace Drupal\ideas\EventSubscriber;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Entity\IdeaInterface;
use Drupal\ideas\Service\IdeaMergeManager;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Converts 403 to cacheable 404 for unpublished ideas on HTML idea routes.
 */
final class IdeaAccessExceptionSubscriber implements EventSubscriberInterface {

  /**
   * HTML Idea routes where unpublished ideas must appear as 404.
   */
  private const array IDEA_ROUTES = [
    'entity.idea.canonical',
    'entity.idea.edit_form',
    'entity.idea.merge_form',
  ];

  public function __construct(
    private readonly AccountInterface $currentUser,
    private readonly IdeaMergeManager $mergeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::EXCEPTION => ['onException', 60],
    ];
  }

  /**
   * Rewrites AccessDeniedHttpException to CacheableNotFoundHttpException.
   */
  public function onException(ExceptionEvent $event): void {
    $exception = $event->getThrowable();
    if (!$exception instanceof AccessDeniedHttpException) {
      return;
    }

    $request = $event->getRequest();
    $route_name = $request->attributes->get('_route');
    if (!in_array($route_name, self::IDEA_ROUTES, TRUE)) {
      return;
    }

    $idea = $request->attributes->get('idea');
    if (!$idea instanceof IdeaInterface) {
      return;
    }

    if ($this->currentUser->hasPermission('administer ideas')) {
      return;
    }

    $convert_to_404 = FALSE;
    $chain = [$idea];

    if (!$idea->isPublished()) {
      $convert_to_404 = TRUE;
    }
    elseif ($route_name === 'entity.idea.canonical' && $idea->isMerged()) {
      ['target' => $target, 'chain' => $chain] = $this->mergeManager->resolveChain($idea);
      if ($target === NULL || !$target->isPublished()) {
        $convert_to_404 = TRUE;
      }
    }

    if (!$convert_to_404) {
      return;
    }

    $cacheability = (new CacheableMetadata())
      ->addCacheContexts(['user.permissions']);
    if ($exception instanceof CacheableDependencyInterface) {
      $cacheability->addCacheableDependency($exception);
    }
    foreach ($chain as $item) {
      $cacheability->addCacheableDependency($item);
    }

    $event->setThrowable(new CacheableNotFoundHttpException($cacheability));
  }

}
