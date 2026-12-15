<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\flowdrop_node_type\Attribute\PortShape;
use Drupal\flowdrop_node_type\Plugin\PortShape\PortShapePluginInterface;

/**
 * Discovers port shapes declared in code, derivers included.
 *
 * Plugin ids are NOT namespaced with their provider, unlike the node processor
 * manager's. A lane id is a vocabulary word: it is written by hand into plugin
 * property schemas as `x-data-type`, travels in the served payload, and is read
 * by a JavaScript editor in another repository. `flowdrop_commerce:order` is
 * unusable in that position, so the id stays the bare word and two modules
 * declaring `order` collide — which is the right outcome for a shared
 * vocabulary, and the reason a shape id should name the domain concept rather
 * than the module that happened to ship it first.
 *
 * Derivers are the reason this manager exists at all rather than the config
 * entity being the only source: a deriver mints one shape per order type, per
 * entity type, per remote contract, from a source that changes without anybody
 * visiting a form.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
class PortShapePluginManager extends DefaultPluginManager {

  /**
   * Constructs a PortShapePluginManager.
   *
   * @param \Traversable<string, string> $namespaces
   *   Root paths keyed by the corresponding namespace.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   Cache backend instance to use.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler, to invoke the alter hook.
   */
  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct(
      'Plugin/PortShape',
      $namespaces,
      $module_handler,
      PortShapePluginInterface::class,
      PortShape::class,
    );
    // The discovery cache is tagged with the shape list so that a site editing
    // shapes cannot leave a DERIVED shape stale behind it — a deriver reading
    // config entities is the first thing anybody will write against this. A
    // deriver over a source this module knows nothing about (a remote schema,
    // another module's entities) has to invalidate discovery itself; there is
    // no tag we could add on its behalf.
    $this->setCacheBackend($cache_backend, 'flowdrop_port_shape_plugins', [
      'config:flowdrop_port_shape_list',
    ]);
    $this->alterInfo('flowdrop_port_shape_info');
  }

}
