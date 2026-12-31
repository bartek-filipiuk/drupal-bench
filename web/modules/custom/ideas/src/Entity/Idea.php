<?php

declare(strict_types=1);

namespace Drupal\ideas\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityPublishedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ideas\Field\VotesItemList;
use Drupal\ideas\Form\IdeaForm;
use Drupal\ideas\IdeaAccessControlHandler;
use Drupal\ideas\IdeaStatus;
use Drupal\ideas\IdeaViewBuilder;
use Drupal\ideas\IdeaVotes;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * An idea for the product.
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
    'langcode' => 'langcode',
    'owner' => 'uid',
    'published' => 'published',
  ],
  handlers: [
    'access' => IdeaAccessControlHandler::class,
    'view_builder' => IdeaViewBuilder::class,
    'form' => [
      'add' => IdeaForm::class,
      'edit' => IdeaForm::class,
    ],
  ],
  links: [
    'canonical' => '/ideas/{idea}',
    'add-form' => '/ideas/add',
    'edit-form' => '/ideas/{idea}/edit',
    'merge-form' => '/ideas/{idea}/merge',
  ],
  admin_permission: 'administer ideas',
  base_table: 'idea',
  label_count: [
    'singular' => '@count idea',
    'plural' => '@count ideas',
  ],
  list_cache_contexts: ['user.permissions'],
)]
class Idea extends ContentEntityBase implements EntityChangedInterface, EntityOwnerInterface, EntityPublishedInterface {

  use EntityChangedTrait;
  use EntityOwnerTrait;
  use EntityPublishedTrait;

  /**
   * Gets the status.
   */
  public function getStatus(): IdeaStatus {
    return IdeaStatus::from($this->get('status')->value);
  }

  /**
   * Whether this idea was merged into another one.
   *
   * This stays true when that other idea is deleted.
   */
  public function isMerged(): bool {
    return !$this->get('merged_into')->isEmpty();
  }

  /**
   * Gets the idea this one was merged into, which may be merged itself.
   */
  public function getMergeTarget(): ?self {
    return $this->get('merged_into')->entity;
  }

  /**
   * {@inheritdoc}
   */
  public static function postDelete(EntityStorageInterface $storage, array $entities): void {
    parent::postDelete($storage, $entities);
    \Drupal::service(IdeaVotes::class)->deleteByIdeas(array_keys($entities));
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
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 0]);

    $fields['description'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Description'))
      ->setRequired(TRUE)
      ->setDisplayOptions('form', ['type' => 'string_textarea', 'weight' => 1])
      ->setDisplayOptions('view', [
        'type' => 'basic_string',
        'label' => 'hidden',
        'weight' => 0,
      ]);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setRequired(TRUE)
      ->setDefaultValue(IdeaStatus::Open->value)
      ->setSetting('allowed_values_function', IdeaStatus::class . '::options')
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 2])
      ->setDisplayOptions('view', [
        'type' => 'list_default',
        'label' => 'inline',
        'weight' => 1,
      ]);

    $fields['published']
      ->setDisplayOptions('form', [
        'type' => 'boolean_checkbox',
        'settings' => ['display_label' => TRUE],
        'weight' => 3,
      ]);

    $fields['merged_into'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Merged into'))
      ->setDescription(new TranslatableMarkup('Only set by merging, which also moves the votes.'))
      ->setSetting('target_type', 'idea');

    $fields['votes'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Votes'))
      ->setComputed(TRUE)
      ->setReadOnly(TRUE)
      ->setClass(VotesItemList::class);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

}
