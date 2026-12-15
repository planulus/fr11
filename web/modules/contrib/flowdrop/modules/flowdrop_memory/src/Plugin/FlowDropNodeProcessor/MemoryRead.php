<?php

declare(strict_types=1);

namespace Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Context-aware memory read node processor.
 *
 * Reads a value from the configured memory backend. The scope ID is
 * automatically derived from the current execution context:
 * - scope=workflow  → workflow ID
 * - scope=pipeline  → pipeline ID
 * - scope=execution → execution ID
 * - scope=session   → session_id from execution metadata
 * - scope=user      → user_id from execution metadata
 * - scope=global    → no sub-scope (empty string)
 *
 * A `user` scope with no real uid to bind to REFUSES rather than falling
 * back to the shared global bucket: the read is skipped, the default value
 * is returned with `found: FALSE`, and one warning is logged. See
 * ScopeResolutionTrait.
 *
 * The resolved scope_id is exposed as an output for downstream debugging.
 *
 * @see \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryReadRaw
 * @see \Drupal\flowdrop_memory\Service\MemoryManager
 *
 * @internal
 */
#[FlowDropNodeProcessor(
  id: 'memory_read',
  label: new TranslatableMarkup('Memory Read'),
  description: 'Read a value from scoped memory. Scope ID is automatically derived from the execution context.',
  version: '1.0.0',
)]
class MemoryRead extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {
  use ScopeResolutionTrait;

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\flowdrop_memory\Service\MemoryManager $memoryManager
   *   The memory manager service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop_memory logger channel, for refused-scope warnings.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected MemoryManager $memoryManager,
    protected LoggerInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('flowdrop_memory.manager'),
      $container->get('logger.channel.flowdrop_memory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $scope = $params->getString('scope', 'global');
    $key = $params->getString('key');
    $default = $params->get('default_value');
    $backend = $params->getString('backend', 'static');

    $resolvedScopeId = $this->resolveScopeId($scope);
    if ($resolvedScopeId === NULL) {
      // A refused scope must not read a bucket it does not own: answer as
      // if the key had never been written.
      $this->logScopeRefusal($this->logger, $scope, 'read');
      return [
        'value'             => $default,
        'found'             => FALSE,
        'key'               => $key,
        'scope'             => $scope,
        'resolved_scope_id' => '',
      ];
    }

    $value = $this->memoryManager->get($scope, $resolvedScopeId, $key, $default, $backend);
    $found = $this->memoryManager->has($scope, $resolvedScopeId, $key, $backend);

    return [
      'value'            => $value,
      'found'            => $found,
      'key'              => $key,
      'scope'            => $scope,
      'resolved_scope_id' => $resolvedScopeId,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'scope' => [
          'type'        => 'string',
          'title'       => 'Scope',
          'description' => 'The memory scope. Common values: global, workflow, pipeline, execution, session, user.',
          'enum'        => ['global', 'workflow', 'pipeline', 'execution', 'session', 'user'],
          'default'     => 'global',
        ],
        'key' => [
          'type'        => 'string',
          'title'       => 'Key',
          'description' => 'The memory key to read.',
        ],
        'default_value' => [
          'x-data-type'        => 'mixed',
          'title'       => 'Default Value',
          'description' => 'Value to return if the key does not exist.',
          'default'     => NULL,
        ],
        'backend' => [
          'type'        => 'string',
          'title'       => 'Memory Backend',
          'description' => 'The storage backend to use.',
          'enum'        => ['static', 'cached', 'entity'],
          'default'     => 'static',
        ],
        'loop_back' => [
          'x-data-type'                => 'trigger',
          'description'         => 'Loopback trigger — connect the loop body output here to re-read memory each iteration. The value is ignored.',
        ],
      ],
      'required' => ['key', 'backend'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'value' => [
          'x-data-type'        => 'mixed',
          'description' => 'The retrieved value, or the default value if not found.',
        ],
        'found' => [
          'type'        => 'boolean',
          'description' => 'Whether the key existed in memory.',
        ],
        'key' => [
          'type'        => 'string',
          'description' => 'The key that was read.',
        ],
        'scope' => [
          'type'        => 'string',
          'description' => 'The scope used for the read.',
        ],
        'resolved_scope_id' => [
          'type'        => 'string',
          'description' => 'The scope ID that was actually used (after auto-resolution).',
        ],
      ],
    ];
  }

}
