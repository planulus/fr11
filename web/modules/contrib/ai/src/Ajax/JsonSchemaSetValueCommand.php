<?php

declare(strict_types=1);

namespace Drupal\ai\Ajax;

use Drupal\Core\Ajax\CommandInterface;

/**
 * Sets the value of an ai_json_schema field in the browser.
 */
final class JsonSchemaSetValueCommand implements CommandInterface {

  /**
   * Constructs the command.
   *
   * @param string $target
   *   The editor ID of the field, its data-ai-json-schema-editor value.
   * @param string $value
   *   The schema, as JSON text.
   */
  public function __construct(
    protected string $target,
    protected string $value,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function render(): array {
    return [
      'command' => 'aiJsonSchemaSetValue',
      'target' => $this->target,
      'value' => $this->value,
    ];
  }

}
