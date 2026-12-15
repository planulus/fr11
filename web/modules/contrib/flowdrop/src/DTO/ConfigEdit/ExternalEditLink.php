<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO\ConfigEdit;

/**
 * Value object for external edit link configuration.
 *
 * Represents the configuration for opening an external configuration form
 * (e.g., admin UI) for a node. This is useful when:
 * - Configuration is managed by a 3rd party system
 * - You need a specialized UI not supported by FlowDrop forms
 * - Config includes complex nested structures or file uploads.
 *
 * @see config-edit.md for full specification
 *
 * @api
 */
final class ExternalEditLink {

  /**
   * Constructs an ExternalEditLink.
   *
   * @param string $url
   *   The URL template for the external edit form.
   *   Supports template variables like {nodeTypeId}, {instanceId}.
   * @param string $label
   *   Human-readable label for the link (e.g., "Configure in Admin Portal").
   * @param string $icon
   *   Icon identifier (e.g., "mdi:cog", "mdi:open-in-new").
   * @param string $description
   *   Description text explaining what the link does.
   * @param array<string, string> $parameterMapping
   *   Maps URL template variables to node data paths.
   *   Example: ["trigger_config_id" => "config.trigger_config_id"].
   * @param bool $openInNewTab
   *   Whether to open the link in a new browser tab. Default TRUE.
   * @param string $targetName
   *   Optional name of the thing the link opens (e.g. the target workflow's
   *   label), so the editor can show it without parsing it from other labels.
   *   Omitted from toArray() when empty.
   */
  public function __construct(
    public readonly string $url,
    public readonly string $label = "Configure",
    public readonly string $icon = "mdi:cog",
    public readonly string $description = "",
    public readonly array $parameterMapping = [],
    public readonly bool $openInNewTab = TRUE,
    public readonly string $targetName = "",
  ) {}

  /**
   * Creates an instance from an array.
   *
   * @param array<string, mixed> $data
   *   The array data to create the instance from.
   *
   * @return self
   *   The created instance.
   */
  public static function fromArray(array $data): self {
    $url = $data["url"] ?? "";
    $label = $data["label"] ?? "Configure";
    $icon = $data["icon"] ?? "mdi:cog";
    $description = $data["description"] ?? "";
    $openInNewTab = $data["openInNewTab"] ?? TRUE;
    $targetName = $data["targetName"] ?? "";
    return new self(
      url: is_string($url) ? $url : "",
      label: is_string($label) ? $label : "Configure",
      icon: is_string($icon) ? $icon : "mdi:cog",
      description: is_string($description) ? $description : "",
      parameterMapping: self::stringMap($data["parameterMapping"] ?? []),
      openInNewTab: is_bool($openInNewTab) ? $openInNewTab : TRUE,
      targetName: is_string($targetName) ? $targetName : "",
    );
  }

  /**
   * Narrows a decoded value to a string-to-string map.
   *
   * Non-array input collapses to the empty map; non-string entries are
   * dropped.
   *
   * @param mixed $value
   *   The decoded value.
   *
   * @return array<string, string>
   *   The narrowed map.
   */
  private static function stringMap(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $out = [];
    foreach ($value as $key => $entry) {
      if (is_string($entry)) {
        $out[(string) $key] = $entry;
      }
    }
    return $out;
  }

  /**
   * Converts the object to an array suitable for JSON serialization.
   *
   * @return array{url: string, label: string, icon: string, description: string, parameterMapping: array<string, string>, openInNewTab: bool, targetName?: string}
   *   The array representation. "targetName" is present only when non-empty.
   */
  public function toArray(): array {
    $data = [
      "url" => $this->url,
      "label" => $this->label,
      "icon" => $this->icon,
      "description" => $this->description,
      "parameterMapping" => $this->parameterMapping,
      "openInNewTab" => $this->openInNewTab,
    ];
    if ($this->targetName !== "") {
      $data["targetName"] = $this->targetName;
    }
    return $data;
  }

}
