<?php

declare(strict_types=1);

namespace Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Context-aware memory write node processor.
 *
 * Writes a value to the configured memory backend. The scope ID is
 * automatically derived from the current execution context.
 * See MemoryRead for the full scope resolution rules.
 *
 * A `user` scope with no real uid to bind to REFUSES rather than falling
 * back to the shared global bucket: the write is dropped (`success: FALSE`)
 * and one warning is logged. See ScopeResolutionTrait.
 *
 * TTL sets the time-to-live in seconds. A value of 0 (the default) means the
 * record never expires. TTL is silently ignored by backends that do not
 * support it (e.g., the static backend).
 *
 * @see \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryRead
 * @see \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryWriteRaw
 *
 * @internal
 */
#[FlowDropNodeProcessor(
  id: 'memory_write',
  label: new TranslatableMarkup('Memory Write'),
  description: 'Write a value to scoped memory. Scope ID is automatically derived from the execution context.',
  version: '1.0.0',
)]
class MemoryWrite extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface, HasSideEffectsInterface {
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
    $value = $params->get('value');
    $ttl = $params->getInt('ttl', 0);
    $backend = $params->getString('backend', 'static');

    $resolvedScopeId = $this->resolveScopeId($scope);
    if ($resolvedScopeId === NULL) {
      // A refused scope must not write into a bucket other users read.
      $this->logScopeRefusal($this->logger, $scope, 'write');
      return [
        'success'           => FALSE,
        'key'               => $key,
        'scope'             => $scope,
        'resolved_scope_id' => '',
      ];
    }

    $this->memoryManager->set($scope, $resolvedScopeId, $key, $value, $ttl > 0 ? $ttl : NULL, $backend);

    return [
      'success'           => TRUE,
      'key'               => $key,
      'scope'             => $scope,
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
          'description' => 'The memory key to write.',
        ],
        'value' => [
          'x-data-type'        => 'mixed',
          'title'       => 'Value',
          'description' => 'The value to store.',
        ],
        'ttl' => [
          'type'        => 'integer',
          'title'       => 'TTL (seconds)',
          'description' => 'Time-to-live in seconds. 0 means no expiry. Ignored by backends that do not support TTL.',
          'default'     => 0,
          'minimum'     => 0,
        ],
        'backend' => [
          'type'        => 'string',
          'title'       => 'Memory Backend',
          'description' => 'The storage backend to use.',
          'enum'        => ['static', 'cached', 'entity'],
          'default'     => 'static',
        ],
      ],
      'required' => ['key', 'value', 'backend'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'success' => [
          'type'        => 'boolean',
          'description' => 'TRUE when the write succeeds; FALSE when the scope refused to resolve and the write was dropped.',
        ],
        'key' => [
          'type'        => 'string',
          'description' => 'The key that was written.',
        ],
        'scope' => [
          'type'        => 'string',
          'description' => 'The scope used for the write.',
        ],
        'resolved_scope_id' => [
          'type'        => 'string',
          'description' => 'The scope ID that was actually used (after auto-resolution).',
        ],
      ],
    ];
  }

}
