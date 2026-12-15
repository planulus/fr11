<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\flowdrop\Attribute\ExpressionEvaluator;
use Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface;

/**
 * Plugin manager for ExpressionEvaluator plugins.
 *
 * Discovers and manages expression evaluator implementations that provide
 * different expression syntaxes (PropertyPath, JSONPath, ExpressionLanguage,
 * Twig) for use by data transformation node processors.
 *
 * @see \Drupal\flowdrop\Attribute\ExpressionEvaluator
 * @see \Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface
 *
 * @api
 */
class ExpressionEvaluatorPluginManager extends DefaultPluginManager {

  /**
   * Constructs an ExpressionEvaluatorPluginManager object.
   *
   * @param \Traversable<string, string> $namespaces
   *   An object that implements \Traversable which contains the root paths
   *   keyed by the corresponding namespace to look for plugin implementations.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   Cache backend instance to use.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler to invoke the alter hook.
   */
  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct(
      'Plugin/ExpressionEvaluator',
      $namespaces,
      $module_handler,
      ExpressionEvaluatorInterface::class,
      ExpressionEvaluator::class
    );
    $this->setCacheBackend($cache_backend, 'flowdrop_expression_evaluator_plugins');
    $this->alterInfo('flowdrop_expression_evaluator_info');
  }

  /**
   * {@inheritdoc}
   *
   * Narrows the return type: every plugin in this manager implements
   * ExpressionEvaluatorInterface (enforced by the $plugin_interface passed to
   * the parent constructor), so callers should not have to re-establish that
   * before evaluating an expression.
   *
   * @param string $plugin_id
   *   The ID of the plugin being instantiated.
   * @param array<string, mixed> $configuration
   *   An array of configuration relevant to the plugin instance.
   *
   * @return \Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface
   *   The expression evaluator plugin instance.
   */
  public function createInstance($plugin_id, array $configuration = []): ExpressionEvaluatorInterface {
    $instance = $this->getFactory()->createInstance($plugin_id, $configuration);

    if (!$instance instanceof ExpressionEvaluatorInterface) {
      throw new \InvalidArgumentException(sprintf(
        "Expression evaluator plugin '%s' must implement ExpressionEvaluatorInterface.",
        $plugin_id,
      ));
    }

    return $instance;
  }

  /**
   * Get available evaluator options for use in parameter schema enums.
   *
   * @return array<string, string>
   *   Associative array of plugin ID => label.
   */
  public function getEvaluatorOptions(): array {
    $options = [];
    foreach ($this->getDefinitions() as $id => $definition) {
      $label = is_array($definition) ? ($definition["label"] ?? NULL) : NULL;
      $options[(string) $id] = is_scalar($label) || $label instanceof \Stringable ? (string) $label : "";
    }
    return $options;
  }

}
