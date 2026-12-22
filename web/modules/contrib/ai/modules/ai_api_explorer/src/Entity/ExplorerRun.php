<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Entity;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\Access\ExplorerRunAccessControlHandler;
use Drupal\user\EntityOwnerTrait;

/**
 * Stores one run of an AI API Explorer for the user who made it.
 *
 * Runs are private: only the owner sees them, inside the explorers.
 */
#[ContentEntityType(
  id: 'ai_api_explorer_run',
  label: new TranslatableMarkup('AI API Explorer run'),
  label_collection: new TranslatableMarkup('AI API Explorer runs'),
  label_singular: new TranslatableMarkup('explorer run'),
  label_plural: new TranslatableMarkup('explorer runs'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'label',
    'owner' => 'uid',
  ],
  handlers: [
    'access' => ExplorerRunAccessControlHandler::class,
  ],
  admin_permission: 'administer ai api explorer',
  base_table: 'ai_api_explorer_run',
  label_count: [
    'singular' => '@count explorer run',
    'plural' => '@count explorer runs',
  ],
)]
class ExplorerRun extends ContentEntityBase implements ExplorerRunInterface {

  use EntityChangedTrait;
  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields += static::ownerBaseFieldDefinitions($entity_type);

    $fields['explorer'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Explorer'))
      ->setDescription(new TranslatableMarkup('The ID of the explorer plugin that made the run.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 128);

    $fields['label'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Label'))
      ->setDescription(new TranslatableMarkup('A short title, such as the first line of the prompt.'))
      ->setSetting('max_length', 255)
      ->setDefaultValue('');

    $fields['provider'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Provider'))
      ->setSetting('max_length', 128)
      ->setDefaultValue('');

    $fields['model'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Model'))
      ->setSetting('max_length', 255)
      ->setDefaultValue('');

    $fields['status'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setDescription(new TranslatableMarkup('A value of ExplorerRunStatus.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 16)
      ->setDefaultValue(ExplorerRunStatus::Running->value)
      ->addPropertyConstraints('value', ['AllowedValues' => ['choices' => array_column(ExplorerRunStatus::cases(), 'value')]]);

    $fields['input'] = BaseFieldDefinition::create('map')
      ->setLabel(new TranslatableMarkup('Input'))
      ->setDescription(new TranslatableMarkup('The form values needed to show and re-run it.'));

    $fields['output'] = BaseFieldDefinition::create('map')
      ->setLabel(new TranslatableMarkup('Output'))
      ->setDescription(new TranslatableMarkup('The normalized output needed to render the result again.'));

    $fields['usage'] = BaseFieldDefinition::create('map')
      ->setLabel(new TranslatableMarkup('Usage'))
      ->setDescription(new TranslatableMarkup('Token usage and other metadata the provider returned.'));

    $fields['error'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Error'));

    $fields['duration'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Duration'))
      ->setDescription(new TranslatableMarkup('How long the run took, in milliseconds.'))
      ->setSetting('unsigned', TRUE);

    $fields['files'] = BaseFieldDefinition::create('file')
      ->setLabel(new TranslatableMarkup('Files'))
      ->setDescription(new TranslatableMarkup('Uploaded sources and generated files.'))
      ->setCardinality(BaseFieldDefinition::CARDINALITY_UNLIMITED)
      ->setSetting('file_extensions', '')
      ->setSetting('uri_scheme', 'private');

    $fields['source'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Source run'))
      ->setDescription(new TranslatableMarkup('The run this one was built from.'))
      ->setSetting('target_type', 'ai_api_explorer_run');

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
    // Labels are often the start of a prompt; the column holds 255 characters.
    $label = (string) $this->get('label')->value;
    if (mb_strlen($label) > 255) {
      $this->set('label', Unicode::truncate($label, 255, TRUE, TRUE));
    }
  }

  /**
   * {@inheritdoc}
   *
   * Deletes files that no other entity uses any more. File usage alone only
   * marks them temporary when the site enables that, which is off by
   * default. Only the run owner's files stored by the explorers go: a run
   * may also reference other files, such as a media item's.
   */
  public static function postDelete(EntityStorageInterface $storage, array $entities): void {
    parent::postDelete($storage, $entities);
    $file_usage = \Drupal::service('file.usage');
    $run_manager = \Drupal::service('ai_api_explorer.run_manager');
    foreach ($entities as $entity) {
      assert($entity instanceof ExplorerRunInterface);
      foreach ($entity->getFiles() as $file) {
        $own = (int) $file->getOwnerId() === (int) $entity->getOwnerId() && $run_manager->isRunFile($file);
        if ($own && !$file_usage->listUsage($file)) {
          $file->delete();
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getExplorer(): string {
    return (string) $this->get('explorer')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getStatus(): ExplorerRunStatus {
    return ExplorerRunStatus::tryFrom((string) $this->get('status')->value) ?? ExplorerRunStatus::Running;
  }

  /**
   * {@inheritdoc}
   */
  public function setStatus(ExplorerRunStatus $status): static {
    return $this->set('status', $status->value);
  }

  /**
   * {@inheritdoc}
   */
  public function getProvider(): string {
    return (string) $this->get('provider')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getModel(): string {
    return (string) $this->get('model')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getInput(): array {
    return $this->mapValue('input');
  }

  /**
   * {@inheritdoc}
   */
  public function getOutput(): array {
    return $this->mapValue('output');
  }

  /**
   * {@inheritdoc}
   */
  public function getUsage(): array {
    return $this->mapValue('usage');
  }

  /**
   * {@inheritdoc}
   */
  public function getError(): string {
    return (string) $this->get('error')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getDuration(): ?int {
    $value = $this->get('duration')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * {@inheritdoc}
   */
  public function getFiles(): array {
    $files = [];
    foreach ($this->get('files') as $delta => $item) {
      if ($item->entity) {
        $files[$delta] = $item->entity;
      }
    }
    return $files;
  }

  /**
   * {@inheritdoc}
   */
  public function getSource(): ?ExplorerRunInterface {
    $source = $this->get('source')->entity;
    return $source instanceof ExplorerRunInterface ? $source : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getCreatedTime(): int {
    return (int) $this->get('created')->value;
  }

  /**
   * Returns the value of a map field as an array.
   *
   * @param string $field_name
   *   The field name.
   *
   * @return array
   *   The value, or an empty array.
   */
  protected function mapValue(string $field_name): array {
    $item = $this->get($field_name)->first();
    $value = $item ? $item->getValue() : [];
    return is_array($value) ? $value : [];
  }

}
