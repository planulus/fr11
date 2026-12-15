<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_node_type\Form\PortShapeForm;
use Drupal\flowdrop_node_type\PortShapeInterface;
use Drupal\flowdrop_node_type\PortShapeListBuilder;

/**
 * Defines the port shape entity type.
 *
 * A shape is the open half of the lane vocabulary: `PortDataType` is the set
 * FlowDrop ships, and this entity is how a module or a site adds one — an
 * `Order` port, a `User` port — with a JSON Schema attached rather than a
 * sentence in a description string. See the interface for what a declared
 * shape does and does not do.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 *   The declaration format is: see PortShapeInterface and the config schema.
 */
#[ConfigEntityType(
  id: 'flowdrop_port_shape',
  label: new TranslatableMarkup('Port shape'),
  label_collection: new TranslatableMarkup('Port shapes'),
  label_singular: new TranslatableMarkup('port shape'),
  label_plural: new TranslatableMarkup('port shapes'),
  config_prefix: 'flowdrop_port_shape',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'uuid' => 'uuid',
  ],
  handlers: [
    'list_builder' => PortShapeListBuilder::class,
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
    'form' => [
      'add' => PortShapeForm::class,
      'edit' => PortShapeForm::class,
      'delete' => EntityDeleteForm::class,
    ],
  ],
  links: [
    'collection' => '/admin/flowdrop/config/port-shapes',
    'add-form' => '/admin/flowdrop/config/port-shapes/add',
    'edit-form' => '/admin/flowdrop/config/port-shapes/{flowdrop_port_shape}',
    'delete-form' => '/admin/flowdrop/config/port-shapes/{flowdrop_port_shape}/delete',
  ],
  admin_permission: 'administer flowdrop_port_shape',
  label_count: [
    'singular' => '@count port shape',
    'plural' => '@count port shapes',
  ],
  config_export: [
    'id',
    'label',
    'uuid',
    'description',
    'color',
    'category',
    'enabled',
    'schema',
    'compatibility',
  ],
)]
final class PortShape extends ConfigEntityBase implements PortShapeInterface {

  /**
   * The shape id, which is also the lane id it declares.
   */
  protected string $id;

  /**
   * The human-readable lane name shown in the editor's port badge.
   */
  protected string $label;

  /**
   * What travels on this lane, in a sentence.
   */
  protected string $description = '';

  /**
   * The editor colour, or '' to inherit the shipped lane entry's.
   */
  protected string $color = '';

  /**
   * The lane category, or '' to inherit the shipped lane entry's.
   */
  protected string $category = '';

  /**
   * Whether the editor offers the lane as an author-pickable port type.
   *
   * Its own property rather than the `status` entity key, following
   * FlowDropNodeType: `enabled` here means "offered in a port-type select",
   * which is narrower than a config entity's disabled-means-inert status, and
   * a disabled shape is still served and still gates edges.
   */
  protected bool $enabled = TRUE;

  /**
   * The JSON Schema describing the value.
   *
   * Stored as arbitrary nested data (`type: ignore` in the config schema): a
   * JSON Schema's key space is not ours to enumerate, and pinning it to a
   * mapping would refuse every keyword we had not thought of.
   *
   * @var array<string, mixed>
   */
  protected array $schema = [];

  /**
   * Extra one-way widenings, each with its reason.
   *
   * @var list<array{to: string, reason: string}>
   */
  protected array $compatibility = [];

  /**
   * {@inheritdoc}
   */
  public function getDescription(): string {
    return $this->description;
  }

  /**
   * {@inheritdoc}
   */
  public function getColor(): string {
    return $this->color;
  }

  /**
   * {@inheritdoc}
   */
  public function getCategory(): string {
    return $this->category;
  }

  /**
   * {@inheritdoc}
   */
  public function getSchema(): array {
    return $this->schema;
  }

  /**
   * {@inheritdoc}
   */
  public function getCompatibility(): array {
    $rules = [];
    foreach ($this->compatibility as $rule) {
      if (!is_array($rule)) {
        continue;
      }
      $to = $rule['to'] ?? NULL;
      if (!is_string($to) || $to === '') {
        continue;
      }
      $reason = $rule['reason'] ?? '';
      $rules[] = [
        'to' => $to,
        'reason' => is_string($reason) ? $reason : '',
      ];
    }
    return $rules;
  }

  /**
   * {@inheritdoc}
   */
  public function isEnabled(): bool {
    return $this->enabled;
  }

}
