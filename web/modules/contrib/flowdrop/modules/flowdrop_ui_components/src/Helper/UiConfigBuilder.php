<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ui_components\Helper;

use Drupal\Core\Config\ConfigBase;

/**
 * Combines the split UI config keys into the JSON shape the SDC expects.
 *
 * The Drupal-side config is split into `default_settings` (JSON string),
 * `exposed_categories` (sequence), the draft keys (`draft_auto_save`,
 * `draft_storage`), the WebMCP keys (`webmcp_tools`, `webmcp_bridge`) and the
 * surface keys (`console_enabled`, `assistant_enabled`,
 * `test_mode_enabled`) so each can have its
 * own form widget, but the Svelte side wants a single JSON document:
 * `{ "defaults": {...}, "exposed": [...], "drafts": {...}, "webmcp": {...},
 * "surfaces": {...}, "branding": {...} }`. This helper does that
 * re-assembly and is the only
 * place that knows about the wire shape.
 *
 * @internal Not part of the public API.
 */
final class UiConfigBuilder {

  /**
   * The built-in editor themes, keyed by `ui.theme` value.
   *
   * Keep in sync with `UISettings.theme` in
   * `lib/flowdrop/src/lib/types/settings.ts`.
   *
   * @var array<string, string>
   */
  public const THEMES = [
    'default' => 'Classic',
    'minimal' => 'Minimal',
    'drafter' => 'Drafter',
    'graphite' => 'Graphite',
  ];

  /**
   * The site's default editor theme, or NULL to leave it to the editor.
   *
   * The dedicated `theme` config key (the Theme select on the UI settings
   * form) is authoritative: when set it replaces `ui.theme` of the
   * `default_settings` JSON, so the select and the JSON can never disagree
   * silently. When empty, a `ui.theme` in the JSON still applies, which keeps
   * sites configured before the select existed working.
   *
   * @param \Drupal\Core\Config\ConfigBase $config
   *   The `flowdrop_ui_components.settings` config object.
   */
  public static function theme(ConfigBase $config): ?string {
    $theme = $config->get('theme');
    return is_string($theme) && isset(self::THEMES[$theme]) ? $theme : NULL;
  }

  /**
   * The white-label branding for the editor chrome, without empty values.
   *
   * Only values a browser can use are returned: a logo and a link must be a
   * site-relative path or an http(s) URL (anything else, such as a
   * `javascript:` or `data:` URI, is dropped), and a blank name is omitted.
   * An empty result means "no branding": the editor then shows the FlowDrop
   * wordmark.
   *
   * @param \Drupal\Core\Config\ConfigBase $config
   *   The `flowdrop_ui_components.settings` config object.
   *
   * @return array{logo?: string, name?: string, href?: string}
   *   The `branding` wire shape, keyed as the library's `branding` mount
   *   option (`href` is the stored `link`).
   */
  public static function branding(ConfigBase $config): array {
    $stored = $config->get('branding');
    if (!is_array($stored)) {
      return [];
    }
    $out = [];
    $logo = is_string($stored['logo'] ?? NULL) ? trim($stored['logo']) : '';
    if (self::isSafeUrl($logo)) {
      $out['logo'] = $logo;
    }
    $name = is_string($stored['name'] ?? NULL) ? trim($stored['name']) : '';
    if ($name !== '') {
      $out['name'] = $name;
    }
    $link = is_string($stored['link'] ?? NULL) ? trim($stored['link']) : '';
    if (self::isSafeUrl($link)) {
      $out['href'] = $link;
    }
    return $out;
  }

  /**
   * Whether a value is a site-relative path or an http(s) URL.
   *
   * @param string $value
   *   The trimmed value.
   */
  public static function isSafeUrl(string $value): bool {
    if ($value === '') {
      return FALSE;
    }
    if (str_starts_with($value, '/')) {
      // A protocol-relative `//host` is an external URL: allow it only as such.
      return !str_starts_with($value, '//') && !preg_match('/[\\\\\s]/', $value);
    }
    return (bool) preg_match('#^https?://[^\s]+$#i', $value);
  }

  /**
   * Whether the editor page should attach the WebMCP bridge widget library.
   *
   * Mirrors the `webmcp.bridge` value of {@see self::fromConfig()}: the bridge
   * relays the tools, so it is off whenever the tools are off.
   *
   * @param \Drupal\Core\Config\ConfigBase $config
   *   The `flowdrop_ui_components.settings` config object.
   */
  public static function webmcpBridgeEnabled(ConfigBase $config): bool {
    return ($config->get('webmcp_tools') ?? TRUE) && ($config->get('webmcp_bridge') ?? FALSE);
  }

  /**
   * Build the combined ui_config JSON string from module config.
   *
   * @param \Drupal\Core\Config\ConfigBase $config
   *   The `flowdrop_ui_components.settings` config object.
   *
   * @return string
   *   JSON string with `defaults`, `exposed`, `drafts`, `webmcp`, `surfaces`
   *   and (only when configured) `branding` keys, or empty string when no
   *   config has been set (so callers
   *   can skip rendering the data attribute).
   */
  public static function fromConfig(ConfigBase $config): string {
    $defaults_raw = $config->get('default_settings');
    $defaults_raw = is_string($defaults_raw) ? $defaults_raw : '';
    $exposed = $config->get('exposed_categories');
    $exposed = is_array($exposed) ? array_values($exposed) : [];

    $defaults = NULL;
    if ($defaults_raw !== '') {
      $decoded = json_decode($defaults_raw, TRUE);
      if (is_array($decoded)) {
        $defaults = $decoded;
      }
    }

    // Draft persistence. Missing keys (sites installed before these existed)
    // fall back to the same defaults editor.js applies when the attribute is
    // absent entirely: auto-save on, tab-scoped sessionStorage.
    $draft_auto_save = $config->get('draft_auto_save');
    $draft_storage = $config->get('draft_storage');
    $has_draft_config = $draft_auto_save !== NULL || $draft_storage !== NULL;

    // WebMCP exposure. Missing keys (sites upgraded before these existed) mean
    // what editor.js does without the attribute: tools on, bridge off.
    $webmcp_tools = $config->get('webmcp_tools');
    $webmcp_bridge = $config->get('webmcp_bridge');
    $has_webmcp_config = $webmcp_tools !== NULL || $webmcp_bridge !== NULL;

    // Editor surfaces. Missing keys (sites upgraded before these existed)
    // keep what those sites showed: both tabs. The shipped default for new
    // sites is console off, assistant on — see the install config. Whether
    // the assistant has a backend is not decided here: the endpoint config
    // omits the chat group when flowdrop_chat is absent and the library hides
    // the tab on that alone.
    $console_enabled = $config->get('console_enabled');
    $assistant_enabled = $config->get('assistant_enabled');
    // Test mode is a surface of its own: a missing key means on, like the
    // library's `features.testMode` default.
    $test_mode_enabled = $config->get('test_mode_enabled');
    $has_surface_config = $console_enabled !== NULL || $assistant_enabled !== NULL || $test_mode_enabled !== NULL;

    // The Theme select wins over `ui.theme` of the JSON (see ::theme()).
    $theme = self::theme($config);
    if ($theme !== NULL) {
      $defaults ??= [];
      $ui = is_array($defaults['ui'] ?? NULL) ? $defaults['ui'] : [];
      $ui['theme'] = $theme;
      $defaults['ui'] = $ui;
    }
    $branding = self::branding($config);

    if ($defaults === NULL && $exposed === [] && !$has_draft_config && !$has_webmcp_config && !$has_surface_config && $branding === []) {
      return '';
    }

    $wire = [
      // Use stdClass so an empty defaults map serialises as `{}` not `[]`.
      'defaults' => $defaults ?? new \stdClass(),
      'exposed' => $exposed,
      'drafts' => [
        'autoSave' => $draft_auto_save ?? TRUE,
        'storage' => in_array($draft_storage, ['local', 'session'], TRUE) ? $draft_storage : 'session',
      ],
      'webmcp' => [
        'tools' => $webmcp_tools ?? TRUE,
        'bridge' => self::webmcpBridgeEnabled($config),
      ],
      'surfaces' => [
        'console' => $console_enabled ?? TRUE,
        'assistant' => $assistant_enabled ?? TRUE,
        'testMode' => $test_mode_enabled ?? TRUE,
      ],
    ];
    // Omitted, not empty, when nothing is configured: the library then keeps
    // its own wordmark.
    if ($branding !== []) {
      $wire['branding'] = $branding;
    }
    return (string) json_encode($wire, JSON_UNESCAPED_SLASHES);
  }

}
