<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Turn;

/**
 * Collects the services tagged `flowdrop_chat.server_tool`.
 *
 * Enforces the `site_` prefix: a tool registered without it is exposed under
 * `site_<name>`, so the model can always tell a site read from a canvas edit.
 * A tool that implements ConditionalServerToolInterface and is switched off is
 * neither listed nor served.
 *
 * @internal
 */
final class ServerToolRegistry implements ServerToolRegistryInterface {

  /**
   * Tools by exposed name.
   *
   * @var array<string, \Drupal\flowdrop_chat\Turn\ServerToolInterface>
   */
  private array $tools = [];

  /**
   * Constructs the registry.
   *
   * @param iterable<\Drupal\flowdrop_chat\Turn\ServerToolInterface> $tools
   *   The tagged tool services.
   */
  public function __construct(iterable $tools = []) {
    foreach ($tools as $tool) {
      $this->tools[self::exposedName($tool->getName())] = $tool;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getCatalogue(): array {
    $out = [];
    foreach ($this->tools as $name => $tool) {
      if (!self::available($tool)) {
        continue;
      }
      $out[] = [
        'name' => $name,
        'description' => $tool->getDescription(),
        'input_schema' => $tool->getInputSchema(),
        'readOnly' => $tool->isReadOnly(),
        'origin' => ChatTurn::ORIGIN_SERVER,
      ];
    }
    return $out;
  }

  /**
   * {@inheritdoc}
   */
  public function get(string $name): ?ServerToolInterface {
    $tool = $this->tools[$name] ?? NULL;
    return $tool !== NULL && self::available($tool) ? $tool : NULL;
  }

  /**
   * Whether a tool is on: always, unless it can be switched off and is.
   */
  private static function available(ServerToolInterface $tool): bool {
    return !$tool instanceof ConditionalServerToolInterface || $tool->isAvailable();
  }

  /**
   * The name a tool is exposed under: `site_` added when missing.
   */
  public static function exposedName(string $name): string {
    return str_starts_with($name, 'site_') ? $name : 'site_' . $name;
  }

}
