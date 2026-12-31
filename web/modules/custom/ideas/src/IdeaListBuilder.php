<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Builds the board: the published ideas, most votes first.
 */
class IdeaListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  protected $limit = 20;

  /**
   * The database connection.
   */
  protected Connection $database;

  /**
   * The request stack.
   */
  protected RequestStack $requestStack;

  /**
   * The votes.
   */
  protected IdeaVotes $votes;

  /**
   * The number of votes of the ideas on this page, keyed by idea ID.
   *
   * @var int[]
   */
  protected array $numbers = [];

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = parent::createInstance($container, $entity_type);
    $instance->database = $container->get('database');
    $instance->requestStack = $container->get('request_stack');
    $instance->votes = $container->get(IdeaVotes::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function load(): array {
    $ideas = parent::load();
    $this->numbers = $this->votes->count(array_keys($ideas));
    return $ideas;
  }

  /**
   * {@inheritdoc}
   *
   * An entity query cannot sort by the number of votes.
   */
  protected function getEntityIds(): array {
    $query = $this->database->select('idea', 'i')
      ->extend(PagerSelectExtender::class)
      ->limit($this->limit)
      ->element(0);
    $query->fields('i', ['id'])
      ->condition('i.published', 1)
      ->isNull('i.merged_into');

    // Not InputBag::get(), which throws an exception for ?status[]=.
    $status = $this->requestStack->getCurrentRequest()->query->all()['status'] ?? '';
    if ($status !== '') {
      $status = is_string($status) ? IdeaStatus::tryFrom($status) : NULL;
      if (!$status) {
        return [];
      }
      $query->condition('i.status', $status->value);
    }

    $query->addExpression('(SELECT COUNT(*) FROM {idea_vote} [v] WHERE [v].[idea] = [i].[id])', 'votes');
    return $query->orderBy('votes', 'DESC')
      ->orderBy('i.created', 'DESC')
      ->orderBy('i.id', 'DESC')
      ->execute()
      ->fetchCol();
  }

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'title' => $this->t('Title'),
      'status' => $this->t('Status'),
      'votes' => $this->t('Votes'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    /** @var \Drupal\ideas\Entity\Idea $entity */
    return [
      'title' => ['data' => $entity->toLink()->toRenderable()],
      'status' => $entity->getStatus()->label(),
      'votes' => ['data' => IdeaViewBuilder::buildNumber($entity->id(), $this->numbers[$entity->id()])],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function render(): array {
    $build['filter'] = [
      '#theme' => 'links',
      '#links' => [
        'all' => [
          'title' => $this->t('All'),
          'url' => Url::fromRoute('entity.idea.collection', [], ['set_active_class' => TRUE]),
        ],
      ],
      '#attributes' => ['class' => ['inline']],
    ];
    foreach (IdeaStatus::cases() as $status) {
      $build['filter']['#links'][$status->value] = [
        'title' => $status->label(),
        'url' => Url::fromRoute('entity.idea.collection', [], [
          'query' => ['status' => $status->value],
          'set_active_class' => TRUE,
        ]),
      ];
    }
    $build += parent::render();
    $build['table']['#cache']['contexts'][] = 'url.query_args:status';
    $build['table']['#cache']['contexts'][] = 'url.query_args.pagers:0';
    return $build;
  }

}
