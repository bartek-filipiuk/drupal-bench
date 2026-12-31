<?php

declare(strict_types=1);

namespace Drupal\ideas\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityPublishedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ideas\Form\IdeaForm;
use Drupal\ideas\IdeaAccessControlHandler;
use Drupal\ideas\IdeaListBuilder;
use Drupal\ideas\IdeaStorage;
use Drupal\ideas\IdeaStorageSchema;
use Drupal\user\EntityOwnerTrait;

/**
 * Defines the Idea content entity.
 */
#[ContentEntityType(
  id: 'idea',
  label: new TranslatableMarkup('Idea'),
  label_collection: new TranslatableMarkup('Ideas'),
  label_singular: new TranslatableMarkup('idea'),
  label_plural: new TranslatableMarkup('ideas'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'title',
    'owner' => 'uid',
    'published' => 'published',
  ],
  handlers: [
    'storage' => IdeaStorage::class,
    'storage_schema' => IdeaStorageSchema::class,
    'access' => IdeaAccessControlHandler::class,
    'list_builder' => IdeaListBuilder::class,
    'form' => [
      'add' => IdeaForm::class,
      'edit' => IdeaForm::class,
      'default' => IdeaForm::class,
    ],
  ],
  links: [
    'canonical' => '/ideas/{idea}',
    'add-form' => '/ideas/add',
    'edit-form' => '/ideas/{idea}/edit',
    'collection' => '/admin/content/ideas',
  ],
  admin_permission: 'administer ideas',
  base_table: 'idea',
  label_count: [
    'singular' => '@count idea',
    'plural' => '@count ideas',
  ],
  list_cache_contexts: [
    'user.idea_list_access',
  ],
)]
class Idea extends ContentEntityBase implements IdeaInterface {

  use EntityChangedTrait;
  use EntityOwnerTrait;
  use EntityPublishedTrait;

  /**
   * Whether vote_count was explicitly modified on this loaded entity instance.
   */
  private bool $voteCountExplicitlyChanged = FALSE;

  /**
   * Whether merged_into was explicitly modified on this loaded entity instance.
   */
  private bool $mergedIntoExplicitlyChanged = FALSE;

  /**
   * {@inheritdoc}
   */
  public function onChange($name): void {
    parent::onChange($name);
    if ($name === 'vote_count') {
      $this->voteCountExplicitlyChanged = TRUE;
    }
    elseif ($name === 'merged_into') {
      $this->mergedIntoExplicitlyChanged = TRUE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function postSave(EntityStorageInterface $storage, $update = TRUE): void {
    parent::postSave($storage, $update);
    $this->voteCountExplicitlyChanged = FALSE;
    $this->mergedIntoExplicitlyChanged = FALSE;
  }

  /**
   * Returns whether vote_count was explicitly mutated since load/save.
   */
  public function isVoteCountExplicitlyChanged(): bool {
    return $this->voteCountExplicitlyChanged;
  }

  /**
   * Returns whether merged_into was explicitly mutated since load/save.
   */
  public function isMergedIntoExplicitlyChanged(): bool {
    return $this->mergedIntoExplicitlyChanged;
  }

  /**
   * Refreshes vote_count from the locked DB row without marking it dirty.
   */
  public function refreshVoteCountFromStorage(int $count): void {
    $this->set('vote_count', $count);
    $this->voteCountExplicitlyChanged = FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public static function allowedStatuses(): array {
    return self::STATUS_LABELS;
  }

  /**
   * {@inheritdoc}
   */
  public static function parseStatusFilter(?string $raw): array {
    if ($raw === NULL) {
      return ['active' => FALSE, 'status' => NULL];
    }

    $normalized = strtolower(trim($raw));
    if ($normalized === '') {
      return ['active' => FALSE, 'status' => NULL];
    }

    if (array_key_exists($normalized, self::STATUS_LABELS)) {
      return ['active' => TRUE, 'status' => $normalized];
    }

    return ['active' => TRUE, 'status' => NULL];
  }

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields += static::ownerBaseFieldDefinitions($entity_type);
    $fields += static::publishedBaseFieldDefinitions($entity_type);

    $fields['title'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Title'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      ->addPropertyConstraints('value', [
        'Regex' => [
          'pattern' => '/\S/u',
          'message' => 'Title cannot be empty.',
        ],
      ])
      ->setDisplayOptions('view', [
        'label' => 'hidden',
        'type' => 'string',
        'weight' => -5,
      ])
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => -5,
      ]);

    $fields['description'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Description'))
      ->setRequired(TRUE)
      ->addPropertyConstraints('value', [
        'Regex' => [
          'pattern' => '/\S/u',
          'message' => 'Description cannot be empty.',
        ],
      ])
      ->setDisplayOptions('view', [
        'label' => 'hidden',
        'type' => 'basic_string',
        'weight' => 0,
      ])
      ->setDisplayOptions('form', [
        'type' => 'string_textarea',
        'weight' => 0,
        'settings' => [
          'rows' => 5,
        ],
      ]);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setRequired(TRUE)
      ->setDefaultValue(self::STATUS_OPEN)
      ->setSetting('allowed_values', self::allowedStatuses())
      ->setDisplayOptions('view', [
        'label' => 'inline',
        'type' => 'list_default',
        'weight' => 5,
      ])
      ->setDisplayOptions('form', [
        'type' => 'options_select',
        'weight' => 5,
      ]);

    $fields['published']
      ->setDisplayOptions('form', [
        'type' => 'boolean_checkbox',
        'weight' => 10,
      ]);

    $fields['vote_count'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Votes'))
      ->setRequired(TRUE)
      ->setDefaultValue(0)
      ->setSetting('unsigned', TRUE)
      ->setSetting('min', 0);

    $fields['merged_into'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Merged into'))
      ->setSetting('target_type', 'idea')
      ->setRequired(FALSE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);

    $title = $this->get('title')->value;
    if (is_string($title)) {
      $this->set('title', trim($title));
    }

    $description = $this->get('description')->value;
    if (is_string($description)) {
      $this->set('description', trim($description));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getTitle(): string {
    return (string) ($this->get('title')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function setTitle(string $title): static {
    $this->set('title', $title);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): string {
    return (string) ($this->get('description')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function setDescription(string $description): static {
    $this->set('description', $description);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getStatus(): string {
    return (string) ($this->get('status')->value ?? self::STATUS_OPEN);
  }

  /**
   * {@inheritdoc}
   */
  public function getStatusLabel(): string {
    $status = $this->getStatus();
    return self::STATUS_LABELS[$status] ?? $status;
  }

  /**
   * {@inheritdoc}
   */
  public function setStatus(string $status): static {
    $this->set('status', $status);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function isOpen(): bool {
    return $this->getStatus() === self::STATUS_OPEN;
  }

  /**
   * {@inheritdoc}
   */
  public function isVotable(): bool {
    return in_array($this->getStatus(), self::VOTABLE_STATUSES, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getVoteCount(): int {
    return (int) ($this->get('vote_count')->value ?? 0);
  }

  /**
   * {@inheritdoc}
   */
  public function setVoteCount(int $count): static {
    $this->set('vote_count', $count);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getMergedIntoId(): ?int {
    $target_id = $this->get('merged_into')->target_id;
    return $target_id !== NULL ? (int) $target_id : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getMergedInto(): ?IdeaInterface {
    $entity = $this->get('merged_into')->entity;
    return $entity instanceof IdeaInterface ? $entity : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function isMerged(): bool {
    return $this->getMergedIntoId() !== NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function setMergedInto(?int $target_id): static {
    $this->set('merged_into', $target_id);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getCreatedTime(): int {
    return (int) ($this->get('created')->value ?? 0);
  }

  /**
   * {@inheritdoc}
   */
  public function setCreatedTime(int $timestamp): static {
    $this->set('created', $timestamp);
    return $this;
  }

}
