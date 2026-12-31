<?php

declare(strict_types=1);

namespace Drupal\ideas\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityPublishedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ideas\Form\IdeaForm;
use Drupal\ideas\IdeaAccessControlHandler;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * An idea on the board, or the retained address of a merged idea.
 *
 * The type is internal so JSON:API cannot bypass the board's write operations.
 */
#[ContentEntityType(
  id: 'idea',
  label: new TranslatableMarkup('Idea'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'title',
    'owner' => 'uid',
    'published' => 'published',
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
    'canonical' => '/ideas/{idea}',
    'edit-form' => '/ideas/{idea}/edit',
    'merge-form' => '/ideas/{idea}/merge',
  ],
  base_table: 'ideas_idea',
  internal: TRUE,
)]
final class Idea extends ContentEntityBase implements EntityOwnerInterface, EntityPublishedInterface {

  use EntityOwnerTrait;
  use EntityPublishedTrait;

  /**
   * Returns status labels keyed by the values used in board URLs.
   */
  public static function statuses(): array {
    return [
      'open' => new TranslatableMarkup('Open'),
      'planned' => new TranslatableMarkup('Planned'),
      'done' => new TranslatableMarkup('Done'),
      'declined' => new TranslatableMarkup('Declined'),
    ];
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
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 0]);
    $fields['description'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Description'))
      ->setRequired(TRUE)
      ->setDisplayOptions('form', ['type' => 'string_textarea', 'weight' => 1]);
    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setSetting('allowed_values', static::statuses())
      ->setDefaultValue('open')
      ->setRequired(TRUE)
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 2]);
    $fields['published']->setDisplayOptions('form', [
      'type' => 'boolean_checkbox',
      'weight' => 3,
    ]);
    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));
    $fields['merged_into'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Merged into'))
      ->setSetting('target_type', 'idea')
      ->setReadOnly(TRUE);
    return $fields;
  }

  /**
   * Returns the destination of a merge, or NULL for a current idea.
   */
  public function destinationId(): ?int {
    return $this->get('merged_into')->isEmpty() ? NULL : (int) $this->get('merged_into')->target_id;
  }

}
