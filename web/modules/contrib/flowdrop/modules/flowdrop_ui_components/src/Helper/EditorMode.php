<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ui_components\Helper;

use Drupal\Core\Config\ConfigBase;
use Drupal\Core\Url;

/**
 * The editor's Edit | Test mode: how a page asks for it and how it is read.
 *
 * The editor opens in Test mode when its URL carries `?mode=test`. The page
 * hands the resolved mode to the editor component, which passes it to the
 * library as the `editorMode` mount option. The library only honours it for an
 * editable canvas with a saved workflow and no pipeline; a library that
 * predates Test mode ignores the option.
 *
 * @internal Not part of the public API.
 */
final class EditorMode {

  /**
   * The query parameter that selects the mode.
   */
  public const QUERY_KEY = 'mode';

  /**
   * The Test mode value.
   */
  public const TEST = 'test';

  /**
   * Whether the site offers Test mode in the editor.
   *
   * A missing key (sites that predate it) means on.
   *
   * @param \Drupal\Core\Config\ConfigBase $config
   *   The `flowdrop_ui_components.settings` config object.
   */
  public static function isTestModeEnabled(ConfigBase $config): bool {
    return (bool) ($config->get('test_mode_enabled') ?? TRUE);
  }

  /**
   * Resolves the mode a request asks the editor to open in.
   *
   * @param \Drupal\Core\Config\ConfigBase $config
   *   The `flowdrop_ui_components.settings` config object.
   * @param mixed $requested
   *   The raw value of the query parameter.
   *
   * @return string|null
   *   `test` when it was asked for and the site offers it, otherwise NULL
   *   (the editor's default, Edit mode).
   */
  public static function resolve(ConfigBase $config, mixed $requested): ?string {
    if ($requested === self::TEST && self::isTestModeEnabled($config)) {
      return self::TEST;
    }
    return NULL;
  }

  /**
   * The URL of a workflow's editor in Test mode.
   *
   * @param string $workflowId
   *   The workflow id.
   */
  public static function testModeUrl(string $workflowId): Url {
    return Url::fromRoute('flowdrop.workflow.editor', ['flowdrop_workflow' => $workflowId], [
      'query' => [self::QUERY_KEY => self::TEST],
    ]);
  }

}
