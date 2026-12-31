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
use Drupal\Core\Entity\Routing\DefaultHtmlRouteProvider;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ideas\Form\IdeaForm;
use Drupal\ideas\IdeaAccessControlHandler;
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
  // One table: this cache would save nothing and could serve a stale idea.
  persistent_cache: FALSE,
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'title',
    'owner' => 'uid',
    'published' => 'published',
  ],
  handlers: [
    'access' => IdeaAccessControlHandler::class,
    'form' => ['default' => IdeaForm::class],
    'route_provider' => ['html' => DefaultHtmlRouteProvider::class],
  ],
  links: [
    'add-form' => '/ideas/add',
    'canonical' => '/ideas/{idea}',
    'edit-form' => '/ideas/{idea}/edit',
  ],
  admin_permission: 'administer ideas',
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
   * The fields that a save from a stale copy leaves alone, with their property.
   *
   * @see ::preSave()
   */
  private const array GUARDED = [
    'title' => 'value',
    'description' => 'value',
    'status' => 'value',
    'published' => 'value',
    'uid' => 'target_id',
    'merged_into' => 'target_id',
  ];

  /**
   * The guarded values as they were loaded or last saved.
   *
   * @var array<string, string>
   */
  protected array $loadedState = [];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    /** @var \Drupal\Core\Field\BaseFieldDefinition[] $fields */
    $fields = parent::baseFieldDefinitions($entity_type)
      + static::ownerBaseFieldDefinitions($entity_type)
      + static::publishedBaseFieldDefinitions($entity_type);

    // Forms trim their input, JSON:API does not.
    $not_blank = ['Regex' => ['pattern' => '/\S/u', 'message' => 'This field needs more than spaces.']];

    $fields['title'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Title'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      ->addPropertyConstraints('value', $not_blank)
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 0]);

    $fields['description'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Description'))
      ->setRequired(TRUE)
      ->addPropertyConstraints('value', $not_blank)
      ->setDisplayOptions('form', ['type' => 'string_textarea', 'weight' => 1])
      ->setDisplayOptions('view', ['type' => 'basic_string', 'label' => 'hidden', 'weight' => 0]);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values', [
        'open' => new TranslatableMarkup('Open'),
        'planned' => new TranslatableMarkup('Planned'),
        'done' => new TranslatableMarkup('Done'),
        'declined' => new TranslatableMarkup('Declined'),
      ])
      ->setDefaultValue('open')
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 2])
      ->setDisplayOptions('view', ['type' => 'list_default', 'label' => 'inline', 'weight' => 1]);

    // Not setRequired(): a required checkbox could not be unchecked.
    $fields['published']->addConstraint('NotNull')->setDisplayOptions('form', [
      'type' => 'boolean_checkbox',
      'settings' => ['display_label' => TRUE],
      'weight' => 3,
    ]);

    $fields['merged_into'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Merged into'))
      ->setSetting('target_type', 'idea');

    $fields['votes'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Votes'))
      ->setDescription(new TranslatableMarkup('The number of votes. Saving an idea never changes it.'))
      ->setSetting('unsigned', TRUE)
      ->setDefaultValue(0);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public static function postLoad(EntityStorageInterface $storage, array &$entities): void {
    parent::postLoad($storage, $entities);
    foreach ($entities as $idea) {
      assert($idea instanceof self);
      $idea->loadedState = $idea->currentState();
    }
  }

  /**
   * {@inheritdoc}
   *
   * A save writes every column, so a copy loaded before somebody else's save
   * would put the old values back: an author could undo a moderator's change
   * just by saving a title at the right moment. The row is locked, and what
   * this copy did not change on purpose is taken from it. The number of votes
   * always is, and when the idea was merged meanwhile, its texts and status:
   * nobody may edit a merged idea, but access was checked before the merge.
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    if ($this->isNew()) {
      return;
    }
    $query = \Drupal::database()->select('idea', 'i')
      ->fields('i', [...array_keys(self::GUARDED), 'votes', 'changed'])
      ->condition('id', $this->id());
    $query->forUpdate();
    $stored = $query->execute()?->fetchAssoc();
    if (!$stored) {
      return;
    }
    $this->set('votes', $stored['votes']);
    $kept = array_keys(array_intersect_assoc($this->loadedState, $this->currentState()));
    if ($stored['merged_into'] && $stored['merged_into'] != ($this->loadedState['merged_into'] ?? NULL)) {
      // Not the author, who changes when an account is cancelled, not the
      // target, which a merge sets, and not published: hiding must not be lost.
      array_push($kept, 'title', 'description', 'status');
    }
    foreach ($kept as $field) {
      $this->set($field, $stored[$field]);
    }

    // The check for stale forms needs a time that grows with every change, also
    // within one second and when a request that started earlier saves later.
    // ChangedItem::preSave() runs after this and only replaces a time that is
    // equal to the one before the save.
    $changed = max((int) $this->getChangedTime(), (int) $stored['changed']);
    if ($this->hasTranslationChanges()) {
      $changed = max($changed, \Drupal::time()->getRequestTime(), $stored['changed'] + 1);
    }
    $this->setChangedTime($changed);
  }

  /**
   * {@inheritdoc}
   */
  public function postSave(EntityStorageInterface $storage, $update = TRUE): void {
    parent::postSave($storage, $update);
    $this->loadedState = $this->currentState();
  }

  /**
   * {@inheritdoc}
   */
  public static function postDelete(EntityStorageInterface $storage, array $entities): void {
    parent::postDelete($storage, $entities);
    \Drupal::database()->delete('idea_vote')->condition('idea_id', array_keys($entities), 'IN')->execute();
  }

  /**
   * The guarded values, as strings that can be compared.
   *
   * @return array<string, string>
   *   The values keyed by field name.
   */
  protected function currentState(): array {
    $state = [];
    foreach (self::GUARDED as $field => $property) {
      $value = $this->get($field)->{$property};
      $state[$field] = (string) (is_bool($value) ? (int) $value : $value);
    }
    return $state;
  }

}
