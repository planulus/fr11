<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBundleBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_job\FlowDropJobTypeListBuilder;
use Drupal\flowdrop_job\Form\FlowDropJobTypeForm;

/**
 * Defines the FlowDrop Job type configuration entity.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
#[ConfigEntityType(
  id: 'flowdrop_job_type',
  label: new TranslatableMarkup('FlowDrop Job type'),
  label_collection: new TranslatableMarkup('Job types'),
  label_singular: new TranslatableMarkup('flowdrop job type'),
  label_plural: new TranslatableMarkup('flowdrop jobs types'),
  config_prefix: 'flowdrop_job_type',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'uuid' => 'uuid',
  ],
  handlers: [
    'list_builder' => FlowDropJobTypeListBuilder::class,
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
    'form' => [
      'add' => FlowDropJobTypeForm::class,
      'edit' => FlowDropJobTypeForm::class,
      'delete' => EntityDeleteForm::class,
    ],
  ],
  links: [
    'add-form' => '/admin/flowdrop/structure/job-types/add',
    'edit-form' => '/admin/flowdrop/structure/job-types/{flowdrop_job_type}',
    'delete-form' => '/admin/flowdrop/structure/job-types/{flowdrop_job_type}/delete',
    'collection' => '/admin/flowdrop/structure/job-types',
  ],
  admin_permission: 'administer flowdrop_job types',
  bundle_of: 'flowdrop_job',
  label_count: [
    'singular' => '@count flowdrop job type',
    'plural' => '@count flowdrop jobs types',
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
final class FlowDropJobType extends ConfigEntityBundleBase {
  /**
   * The machine name of this flowdrop job type.
   */
  protected string $id;

  /**
   * The human-readable name of the flowdrop job type.
   */
  protected string $label;

  /**
   * The job type description.
   *
   * @var string
   */
  protected $description = '';

  /**
   * The execution timeout in seconds.
   *
   * @var int
   */
  protected $execution_timeout = 300;

  /**
   * The memory limit in MB.
   *
   * @var int
   */
  protected $memory_limit = 128;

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
   *   The job type entity.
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
   *   The job type entity.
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
   *   The job type entity.
   */
  public function setMemoryLimit(int $limit): static {
    $this->memory_limit = $limit;
    return $this;
  }

}
