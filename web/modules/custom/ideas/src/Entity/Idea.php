<?php

declare(strict_types=1);

namespace Drupal\ideas\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityPublishedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ideas\Form\IdeaForm;
use Drupal\ideas\IdeaAccessControlHandler;
use Drupal\ideas\IdeaListBuilder;
use Drupal\ideas\IdeaStatus;
use Drupal\ideas\IdeaViewBuilder;
use Drupal\ideas\Routing\IdeaRouteProvider;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * Defines the idea entity class.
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
    'view_builder' => IdeaViewBuilder::class,
    'list_builder' => IdeaListBuilder::class,
    'access' => IdeaAccessControlHandler::class,
    'form' => [
      'add' => IdeaForm::class,
      'edit' => IdeaForm::class,
    ],
    'route_provider' => [
      'html' => IdeaRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/ideas',
    'add-form' => '/ideas/add',
    'canonical' => '/ideas/{idea}',
    'edit-form' => '/ideas/{idea}/edit',
  ],
  admin_permission: 'administer ideas',
  collection_permission: 'view ideas',
  base_table: 'idea',
  label_count: [
    'singular' => '@count idea',
    'plural' => '@count ideas',
  ],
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
   */
  public function isMerged(): bool {
    return !$this->get('merged_into')->isEmpty();
  }

  /**
   * Gets the idea this one was merged into.
   *
   * That idea is never merged itself, see \Drupal\ideas\IdeaMerger::merge().
   *
   * @return self|null
   *   The idea, or NULL if this one is not merged or if the other idea was
   *   deleted.
   */
  public function getMergedInto(): ?self {
    return $this->get('merged_into')->entity;
  }

  /**
   * Whether only moderators may know about this idea.
   *
   * The address of a merged idea leads to another idea, so it is also hidden
   * when that one is.
   */
  public function isHidden(): bool {
    return !$this->isPublished() || ($this->isMerged() && !$this->getMergedInto()?->isPublished());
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
      ->setDisplayOptions('form', ['type' => 'string_textarea', 'weight' => 10])
      ->setDisplayOptions('view', [
        'type' => 'basic_string',
        'label' => 'hidden',
        'weight' => 0,
      ]);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values_function', IdeaStatus::class . '::allowedValues')
      ->setDefaultValue(IdeaStatus::Open->value)
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 20])
      ->setDisplayOptions('view', [
        'type' => 'list_default',
        'label' => 'inline',
        'weight' => 10,
      ]);

    $fields['published']
      ->setLabel(new TranslatableMarkup('Published'))
      ->setDisplayOptions('form', ['type' => 'boolean_checkbox', 'weight' => 30]);

    $fields['merged_into'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Merged into'))
      ->setSetting('target_type', 'idea');

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

}
