<?php

declare(strict_types=1);

namespace Drupal\ideas\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\Entity\IdeaInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Renders the public Ideas board listing.
 */
final class IdeaBoardController extends ControllerBase {

  /**
   * Number of ideas shown per board page.
   */
  private const int ITEMS_PER_PAGE = 20;

  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->currentUser = $current_user;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('current_user'),
    );
  }

  /**
   * Builds the public ideas board page.
   *
   * Always shows only published, unmerged ideas for all roles so moderators
   * see the same public board as visitors (moderation lives at
   * /admin/content/ideas).
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The current HTTP request.
   *
   * @return array<string, mixed>
   *   A render array for the ideas board.
   */
  public function board(Request $request): array {
    $query_params = $request->query->all();
    $raw_status = $query_params['status'] ?? NULL;
    // Treat non-scalar ?status[] params as an unknown status -> empty 200.
    $status_param = match (TRUE) {
      $raw_status === NULL => NULL,
      is_string($raw_status) => $raw_status,
      default => '__invalid__',
    };
    $filter = Idea::parseStatusFilter($status_param);

    $cacheability = (new CacheableMetadata())
      ->addCacheTags(['idea_list'])
      ->addCacheContexts([
        'user.permissions',
        'user.roles:authenticated',
        'url.query_args:status',
        'url.query_args.pagers:0',
      ]);

    $filters = [];
    $all_url = Url::fromRoute('ideas.board')->toString(TRUE);
    $cacheability->addCacheableDependency($all_url);
    $filters[] = [
      'key' => 'all',
      'label' => $this->t('All'),
      'url' => $all_url->getGeneratedUrl(),
      'active' => !$filter['active'],
    ];

    foreach (Idea::allowedStatuses() as $status_key => $status_label) {
      $filter_url = Url::fromRoute('ideas.board', [], [
        'query' => ['status' => $status_key],
      ])->toString(TRUE);
      $cacheability->addCacheableDependency($filter_url);
      $filters[] = [
        'key' => $status_key,
        'label' => $status_label,
        'url' => $filter_url->getGeneratedUrl(),
        'active' => $filter['active'] && $filter['status'] === $status_key,
      ];
    }

    $can_create = $this->currentUser->hasPermission('create ideas')
      || $this->currentUser->hasPermission('administer ideas');
    $add_url = NULL;
    if ($can_create) {
      $generated_add = Url::fromRoute('entity.idea.add_form')->toString(TRUE);
      $cacheability->addCacheableDependency($generated_add);
      $add_url = $generated_add->getGeneratedUrl();
    }

    $items = [];
    $pager = NULL;

    if (!($filter['active'] && $filter['status'] === NULL)) {
      $storage = $this->entityTypeManager->getStorage('idea');
      $query = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('published', 1)
        ->notExists('merged_into');

      if ($filter['status'] !== NULL) {
        $query->condition('status', $filter['status']);
      }

      $ids = array_values($query
        ->sort('vote_count', 'DESC')
        ->sort('created', 'DESC')
        ->sort('id', 'DESC')
        ->pager(self::ITEMS_PER_PAGE, 0)
        ->execute());

      if ($ids !== []) {
        $loaded = $storage->loadMultiple($ids);
        foreach ($ids as $id) {
          $idea = $loaded[$id] ?? NULL;
          if (!$idea instanceof IdeaInterface) {
            continue;
          }
          $cacheability->addCacheableDependency($idea);
          $idea_url = $idea->toUrl('canonical')->toString(TRUE);
          $cacheability->addCacheableDependency($idea_url);

          $items[] = [
            'id' => (int) $idea->id(),
            'title' => $idea->getTitle(),
            'url' => $idea_url->getGeneratedUrl(),
            'status_key' => $idea->getStatus(),
            'status_label' => $idea->getStatusLabel(),
            'vote_count' => $idea->getVoteCount(),
          ];
        }
      }

      $pager = ['#type' => 'pager'];
    }

    $build = [
      '#theme' => 'ideas_board',
      '#items' => $items,
      '#filters' => $filters,
      '#can_create' => $can_create,
      '#add_url' => $add_url,
      '#pager' => $pager,
      '#attached' => [
        'library' => ['ideas/board'],
      ],
    ];
    $cacheability->applyTo($build);

    return $build;
  }

}
