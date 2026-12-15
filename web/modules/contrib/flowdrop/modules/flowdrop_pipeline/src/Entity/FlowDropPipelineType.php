<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBundleBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_pipeline\FlowDropPipelineTypeListBuilder;
use Drupal\flowdrop_pipeline\Form\FlowDropPipelineTypeForm;

/**
 * Defines the FlowDrop Pipeline type configuration entity.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
#[ConfigEntityType(
  id: 'flowdrop_pipeline_type',
  label: new TranslatableMarkup('FlowDrop Pipeline type'),
  label_collection: new TranslatableMarkup('Pipeline types'),
  label_singular: new TranslatableMarkup('flowdrop pipeline type'),
  label_plural: new TranslatableMarkup('flowdrop pipelines types'),
  config_prefix: 'flowdrop_pipeline_type',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'uuid' => 'uuid',
  ],
  handlers: [
    'list_builder' => FlowDropPipelineTypeListBuilder::class,
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
    'form' => [
      'add' => FlowDropPipelineTypeForm::class,
      'edit' => FlowDropPipelineTypeForm::class,
      'delete' => EntityDeleteForm::class,
    ],
  ],
  links: [
    'add-form' => '/admin/flowdrop/structure/pipeline-types/add',
    'edit-form' => '/admin/flowdrop/structure/pipeline-types/{flowdrop_pipeline_type}',
    'delete-form' => '/admin/flowdrop/structure/pipeline-types/{flowdrop_pipeline_type}/delete',
    'collection' => '/admin/flowdrop/structure/pipeline-types',
  ],
  admin_permission: 'administer flowdrop_pipeline types',
  bundle_of: 'flowdrop_pipeline',
  label_count: [
    'singular' => '@count flowdrop pipeline type',
    'plural' => '@count flowdrop pipelines types',
  ],
  config_export: [
    'id',
    'label',
    'uuid',
    'description',
    'execution_timeout',
    'memory_limit',
  ],
)]
final class FlowDropPipelineType extends ConfigEntityBundleBase {
  /**
   * The machine name of this flowdrop pipeline type.
   */
  protected string $id;

  /**
   * The human-readable name of the flowdrop pipeline type.
   */
  protected string $label;

  /**
   * The pipeline type description.
   *
   * @var string
   */
  protected $description = '';

  /**
   * The execution timeout in seconds.
   *
   * @var int
   */
  protected $execution_timeout = 3600;

  /**
   * The memory limit in MB.
   *
   * @var int
   */
  protected $memory_limit = 512;

  /**
   * Get the description.
   *
   * @return string
   *   The description.
   */
  public function getDescription(): string {
    return $this->description;
  }

  /**
   * Set the description.
   *
   * @param string $description
   *   The description.
   *
   * @return static
   *   The pipeline type entity.
   */
  public function setDescription(string $description): static {
    $this->description = $description;
    return $this;
  }

  /**
   * Get the execution timeout.
   *
   * @return int
   *   The execution timeout in seconds.
   */
  public function getExecutionTimeout(): int {
    return $this->execution_timeout;
  }

  /**
   * Set the execution timeout.
   *
   * @param int $timeout
   *   The execution timeout in seconds.
   *
   * @return static
   *   The pipeline type entity.
   */
  public function setExecutionTimeout(int $timeout): static {
    $this->execution_timeout = $timeout;
    return $this;
  }

  /**
   * Get the memory limit.
   *
   * @return int
   *   The memory limit in MB.
   */
  public function getMemoryLimit(): int {
    return $this->memory_limit;
  }

  /**
   * Set the memory limit.
   *
   * @param int $limit
   *   The memory limit in MB.
   *
   * @return static
   *   The pipeline type entity.
   */
  public function setMemoryLimit(int $limit): static {
    $this->memory_limit = $limit;
    return $this;
  }

}
