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
use Drupal\ideas\Field\VoteCountItemList;
use Drupal\ideas\Form\IdeaForm;
use Drupal\ideas\IdeaAccessControlHandler;
use Drupal\ideas\IdeaInterface;
use Drupal\ideas\IdeaStatus;
use Drupal\ideas\IdeaVotes;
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
  label_count: [
    'singular' => '@count idea',
    'plural' => '@count ideas',
  ],
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'title',
    'owner' => 'uid',
    'published' => 'status',
  ],
  handlers: [
    'access' => IdeaAccessControlHandler::class,
    'form' => [
      'add' => IdeaForm::class,
      'edit' => IdeaForm::class,
    ],
  ],
  links: [
    'collection' => '/ideas',
    'add-form' => '/ideas/add',
    'canonical' => '/ideas/{idea}',
    'edit-form' => '/ideas/{idea}/edit',
    'merge-form' => '/ideas/{idea}/merge',
  ],
  admin_permission: 'administer ideas',
  base_table: 'idea',
  // Entity queries only return the ideas the user may view.
  // @see \Drupal\ideas\Hook\IdeasHooks::queryIdeaAccessAlter()
  list_cache_contexts: ['user.permissions'],
)]
class Idea extends ContentEntityBase implements IdeaInterface {

  use EntityChangedTrait;
  use EntityOwnerTrait;
  use EntityPublishedTrait;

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
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => 0,
      ]);

    $fields['description'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Description'))
      ->setRequired(TRUE)
      ->setDisplayOptions('form', [
        'type' => 'string_textarea',
        'weight' => 10,
      ])
      ->setDisplayOptions('view', [
        'type' => 'basic_string',
        'label' => 'hidden',
        'weight' => 10,
      ]);

    // The field name "status" is taken: by convention it is the published flag.
    $fields['state'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values_function', IdeaStatus::class . '::options')
      ->setDefaultValue(IdeaStatus::Open->value)
      ->setDisplayOptions('form', [
        'type' => 'options_select',
        'weight' => 20,
      ])
      ->setDisplayOptions('view', [
        'type' => 'list_default',
        'label' => 'inline',
        'weight' => 0,
      ]);

    $fields['status']
      ->setDisplayOptions('form', [
        'type' => 'boolean_checkbox',
        'settings' => ['display_label' => TRUE],
        'weight' => 30,
      ]);

    $fields['merged_into'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Merged into'))
      ->setSetting('target_type', 'idea');

    // Counted when needed, so that there is no second number that can be wrong.
    $fields['votes'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Votes'))
      ->setComputed(TRUE)
      ->setReadOnly(TRUE)
      ->setClass(VoteCountItemList::class);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function getStatus(): IdeaStatus {
    return IdeaStatus::from($this->get('state')->value);
  }

  /**
   * {@inheritdoc}
   */
  public function isMerged(): bool {
    return !$this->get('merged_into')->isEmpty();
  }

  /**
   * {@inheritdoc}
   */
  public function getMergeTarget(): ?IdeaInterface {
    return $this->get('merged_into')->entity;
  }

  /**
   * {@inheritdoc}
   */
  public static function postDelete(EntityStorageInterface $storage, array $entities): void {
    parent::postDelete($storage, $entities);
    \Drupal::service(IdeaVotes::class)->deleteByIdeas(array_keys($entities));
  }

}
