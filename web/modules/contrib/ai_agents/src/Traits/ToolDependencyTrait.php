<?php

declare(strict_types=1);

namespace Drupal\ai_agents\Traits;

use Drupal\Component\Serialization\Exception\InvalidDataTypeException;
use Drupal\Component\Serialization\Yaml;

/**
 * Calculates and removes the module dependencies of tool plugins.
 *
 * An entity that uses tools depends on the module that provides each tool,
 * and on the modules that each tool needs. When one of these modules is
 * uninstalled, the entity removes the tools of that module, so that core
 * keeps the entity instead of deleting it.
 *
 * @see https://git.drupalcode.org/project/ai_agents/-/work_items/3586090
 *
 * @internal
 */
trait ToolDependencyTrait {

  /**
   * Adds a module dependency for each module that the tools need.
   *
   * @param array $tool_ids
   *   The tool plugin IDs. Values that are not strings are ignored.
   */
  protected function addToolDependencies(array $tool_ids): void {
    $definitions = \Drupal::service('plugin.manager.ai.function_calls')->getDefinitions();
    foreach ($tool_ids as $tool_id) {
      if (!is_string($tool_id)) {
        continue;
      }
      foreach (self::getToolModules($definitions[$tool_id] ?? []) as $module) {
        $this->addDependency('module', $module);
      }
    }
  }

  /**
   * Gets a callback that tells if a tool needs one of the removed modules.
   *
   * @param string[] $modules
   *   The modules that are removed.
   *
   * @return \Closure
   *   A callback that gets a tool plugin ID and returns TRUE if the tool
   *   needs one of the modules. A tool without a plugin definition returns
   *   FALSE.
   */
  protected static function getRemovedToolFilter(array $modules): \Closure {
    $definitions = \Drupal::service('plugin.manager.ai.function_calls')->getDefinitions();
    return static fn (mixed $tool_id): bool => (is_string($tool_id) || is_int($tool_id))
      && (bool) array_intersect(self::getToolModules($definitions[$tool_id] ?? []), $modules);
  }

  /**
   * Gets the modules that a tool plugin needs.
   *
   * @param array $definition
   *   The tool plugin definition, or an empty array if it is not known.
   *
   * @return string[]
   *   The module that provides the tool and its module dependencies.
   */
  protected static function getToolModules(array $definition): array {
    $modules = (array) ($definition['module_dependencies'] ?? []);
    if (isset($definition['provider'])) {
      array_unshift($modules, $definition['provider']);
    }
    return $modules;
  }

  /**
   * Gets the tool plugin IDs that default information tools use.
   *
   * @param string|null $yaml
   *   The default information tools, as YAML.
   *
   * @return string[]
   *   The tool plugin IDs. Empty if the YAML is empty or not valid.
   */
  protected static function getInformationToolIds(?string $yaml): array {
    $tool_ids = [];
    foreach (self::decodeInformationTools($yaml) ?? [] as $entry) {
      if (is_array($entry) && is_string($entry['tool'] ?? NULL)) {
        $tool_ids[] = $entry['tool'];
      }
    }
    return $tool_ids;
  }

  /**
   * Removes the default information tools that use a removed tool.
   *
   * @param string|null $yaml
   *   The default information tools, as YAML.
   * @param \Closure $is_removed
   *   A callback from getRemovedToolFilter().
   *
   * @return string|null
   *   The new YAML, or NULL if nothing changed. A YAML list stays a list.
   */
  protected static function removeInformationTools(?string $yaml, \Closure $is_removed): ?string {
    $entries = self::decodeInformationTools($yaml);
    if ($entries === NULL) {
      return NULL;
    }
    $kept = array_filter($entries, static fn (mixed $entry): bool => !is_array($entry) || !is_string($entry['tool'] ?? NULL) || !$is_removed($entry['tool']));
    if (count($kept) === count($entries)) {
      return NULL;
    }
    if (array_is_list($entries)) {
      $kept = array_values($kept);
    }
    return $kept ? Yaml::encode($kept) : '';
  }

  /**
   * Decodes default information tools.
   *
   * @param string|null $yaml
   *   The default information tools, as YAML.
   *
   * @return array|null
   *   The entries, or NULL if the YAML is empty, not valid or not a list or
   *   map. Invalid YAML is kept as it is, so that an uninstall does not fail.
   */
  private static function decodeInformationTools(?string $yaml): ?array {
    if ($yaml === NULL || trim($yaml) === '') {
      return NULL;
    }
    try {
      $entries = Yaml::decode($yaml);
    }
    catch (InvalidDataTypeException) {
      return NULL;
    }
    return is_array($entries) ? $entries : NULL;
  }

}
