<?php

declare(strict_types=1);

namespace Drupal\ideas;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Url;
use Drupal\ideas\Entity\IdeaInterface;

/**
 * Administrative moderation list builder for Idea entities.
 */
final class IdeaListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  protected $limit = 50;

  /**
   * {@inheritdoc}
   */
  public function load(): array {
    $entities = parent::load();

    $target_ids = [];
    foreach ($entities as $entity) {
      if ($entity instanceof IdeaInterface) {
        $target_id = $entity->getMergedIntoId();
        if ($target_id !== NULL && !isset($entities[$target_id])) {
          $target_ids[$target_id] = $target_id;
        }
      }
    }

    if ($target_ids !== []) {
      // Preload merge targets in one query to avoid N+1 loads in buildRow().
      $this->getStorage()->loadMultiple(array_values($target_ids));
    }

    return $entities;
  }

  /**
   * {@inheritdoc}
   */
  protected function getEntityIds(): array {
    $query = $this->getStorage()->getQuery()
      ->accessCheck(FALSE)
      ->sort($this->entityType->getKey('id'), 'DESC');

    if ($this->limit) {
      $query->pager($this->limit);
    }

    return $query->execute();
  }

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    $header['id'] = $this->t('ID');
    $header['title'] = $this->t('Title');
    $header['status'] = $this->t('Status');
    $header['published'] = $this->t('Published');
    $header['vote_count'] = $this->t('Votes');
    $header['merged_into'] = $this->t('Merged into');
    return $header + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    assert($entity instanceof IdeaInterface);

    $merged_cell = '—';
    if ($entity->isMerged()) {
      $target = $entity->getMergedInto();
      $merged_cell = $target instanceof IdeaInterface
        ? $target->toLink('#' . $target->id() . ' ' . $target->getTitle())
        : '#' . $entity->getMergedIntoId();
    }

    $row['id'] = (int) $entity->id();
    $row['title'] = $entity->toLink();
    $row['status'] = $entity->getStatusLabel();
    $row['published'] = $entity->isPublished() ? $this->t('Yes') : $this->t('No');
    $row['vote_count'] = $entity->getVoteCount();
    $row['merged_into'] = $merged_cell;

    return $row + parent::buildRow($entity);
  }

  /**
   * {@inheritdoc}
   */
  protected function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    $operations = parent::getDefaultOperations($entity, $cacheability);

    if ($entity instanceof IdeaInterface) {
      $merge_access = $entity->access('merge', return_as_object: TRUE);
      $cacheability?->addCacheableDependency($merge_access);
      if ($merge_access->isAllowed()) {
        $operations['merge'] = [
          'title' => $this->t('Merge'),
          'weight' => 20,
          'url' => Url::fromRoute('entity.idea.merge_form', ['idea' => $entity->id()]),
        ];
      }
    }

    return $operations;
  }

}
