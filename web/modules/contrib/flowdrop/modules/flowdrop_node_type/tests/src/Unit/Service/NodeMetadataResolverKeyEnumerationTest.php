<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use PHPUnit\Framework\TestCase;

/**
 * Pins the key enumerations behind the unified I/O port descriptions.
 *
 * The unified `input`/`output` ports describe themselves by enumerating the
 * keys an author can address through them: getConnectableKeys() lists the
 * entity-connectable parameters, getExposedOutputKeys() the exposed outputs.
 * Both skip the reserved `trigger` name (it has its own port), and both skip
 * hidden params (`format: hidden` / `hidden: TRUE`) — a hidden port does not
 * exist on the instance and must not be advertised through the unified ports.
 *
 * Both helpers use no injected services, so they are exercised via reflection
 * on an instance built without the constructor.
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[CoversClass(NodeMetadataResolver::class)]
class NodeMetadataResolverKeyEnumerationTest extends TestCase {

  /**
   * Invokes a protected enumeration helper on a constructor-less instance.
   *
   * @param string $method
   *   The protected method name.
   * @param array<string, mixed> $schema
   *   The plugin parameter or output schema.
   * @param array<string, array<string, mixed>> $entityConfig
   *   The entity parameter or output configuration.
   *
   * @return array<string>
   *   The enumerated keys.
   */
  private function enumerate(string $method, array $schema, array $entityConfig): array {
    $resolver = (new \ReflectionClass(NodeMetadataResolver::class))
      ->newInstanceWithoutConstructor();
    $reflection = new \ReflectionMethod($resolver, $method);
    $keys = $reflection->invoke($resolver, $schema, $entityConfig);
    $this->assertIsArray($keys);
    $strings = [];
    foreach ($keys as $index => $key) {
      $this->assertIsString($key);
      $strings[$index] = $key;
    }
    return $strings;
  }

  /**
   * Connectable keys skip `trigger` and hidden params, keep declared order.
   *
   * Covers spec-registry: SCH-19 (connectable enumeration skips trigger and
   * hidden).
   */
  public function testConnectableKeysSkipTriggerAndHiddenParams(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'trigger' => ['x-data-type' => 'trigger'],
        'secret' => ['type' => 'string', 'format' => 'hidden'],
        'ghost' => ['type' => 'string', 'hidden' => TRUE],
        'topic' => ['type' => 'string'],
        'mode' => ['type' => 'string'],
      ],
    ];
    $keys = $this->enumerate('getConnectableKeys', $schema, [
      // Even entity-connectable, trigger and hidden params never enumerate.
      'trigger' => ['connectable' => TRUE],
      'secret' => ['connectable' => TRUE],
      'ghost' => ['connectable' => TRUE],
      'topic' => ['connectable' => TRUE],
      // Not connectable: not addressable through the unified input.
      'mode' => ['connectable' => FALSE],
    ]);

    $this->assertSame(['topic'], $keys);
  }

  /**
   * A param with no entity config defaults to not connectable.
   *
   * Covers spec-registry: SCH-19 (connectable is an entity opt-in).
   */
  public function testConnectableKeysDefaultToNotConnectable(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['topic' => ['type' => 'string']],
    ];

    $this->assertSame([], $this->enumerate('getConnectableKeys', $schema, []));
  }

  /**
   * Exposed output keys skip `trigger` and hidden-marked outputs.
   *
   * Mirrors getConnectableKeys(): a `format: hidden` (or `hidden: TRUE`)
   * output never enumerates, even when exposed (or unconfigured — exposure
   * fails open to TRUE), so hidden outputs cannot leak into the unified
   * output port description.
   *
   * Covers spec-registry: SCH-19 (exposed enumeration skips trigger and
   * hidden).
   */
  public function testExposedOutputKeysSkipTriggerAndHidden(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'trigger' => ['x-data-type' => 'trigger'],
        'secret' => ['type' => 'string', 'format' => 'hidden'],
        'ghost' => ['type' => 'string', 'hidden' => TRUE],
        'result' => ['type' => 'string'],
        'debug' => ['type' => 'string'],
      ],
    ];
    $keys = $this->enumerate('getExposedOutputKeys', $schema, [
      // Unconfigured outputs (secret, ghost, result) fail open to exposed.
      'debug' => ['exposed' => FALSE],
    ]);

    $this->assertSame(['result'], $keys);
  }

}
