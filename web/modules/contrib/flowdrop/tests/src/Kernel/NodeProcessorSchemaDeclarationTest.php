<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use PHPUnit\Framework\Attributes\Group;

/**
 * Asserts the schema-declaration surface of every node-processor plugin.
 *
 * Three methods carry the declaration contract — `create()` (container
 * instantiation), `getParameterSchema()` and `getOutputSchema()` — and they are
 * the part of a processor no `process()`-driven test ever enters. Rather than
 * repeat the same four assertions in every per-processor test, this guard
 * enumerates the plugin manager's definitions, so a plugin added tomorrow is
 * covered the day it is discovered, and nothing has to be kept in a list here.
 *
 * What is asserted per plugin id:
 * - the plugin instantiates through the container (this is what runs `create()`
 *   on the plugins that implement it);
 * - both schema methods return the JSON-Schema-ish envelope the abstract base
 *   returns: an array with `type` => 'object' and an array `properties` map.
 *   `properties` is load-bearing rather than decorative — output stripping
 *   iterates exactly that map (EXPO-11), and a missing or non-array map is what
 *   SCH-33 treats as a degraded schema;
 * - `instanceTitle` / `instanceDescription` are never declared as *output*
 *   ports. They are reserved config property names injected on every node
 *   (SCH-21); a processor that also declares them as outputs turns two config
 *   fields into delivered ports. Idea and Nop both did, and both were fixed.
 *
 * Failures are aggregated per plugin rather than short-circuiting, so one bad
 * plugin does not hide the rest.
 *
 * Covers spec-registry: SCH-21, SCH-33, EXPO-11.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class NodeProcessorSchemaDeclarationTest extends KernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * Config property names reserved for every node's instance metadata.
   *
   * @var list<string>
   */
  private const RESERVED_CONFIG_NAMES = ['instanceTitle', 'instanceDescription'];

  /**
   * Plugins whose `getOutputSchema()` returns a bare `[]` today.
   *
   * These four override the abstract base with `return [];` — no `type`, no
   * `properties` — instead of the empty-but-well-formed envelope Nop was fixed
   * to return. They are excluded from the envelope assertion and pinned
   * verbatim by ::testBranchingGatewaysReturnAnEmptyOutputSchema() so the
   * current behaviour is recorded rather than silently tolerated. This is not
   * a property of branching nodes: ConfirmationNode is branching too and
   * declares a proper envelope.
   *
   * @var list<string>
   */
  private const PINNED_EMPTY_OUTPUT_SCHEMA = [
    'flowdrop_node_processor:a_or_b',
    'flowdrop_node_processor:boolean_gateway',
    'flowdrop_node_processor:if_else',
    'flowdrop_node_processor:switch_gateway',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('module_installer')
      ->install(ModuleInstallationTest::moduleNames());
  }

  /**
   * Every discovered plugin instantiates and declares well-formed schemas.
   */
  public function testEveryProcessorDeclaresWellFormedSchemas(): void {
    $failures = [];
    $checked = 0;

    foreach ($this->processorPluginIds() as $id) {
      $checked++;

      try {
        $instance = $this->pluginManager()->createInstance($id);
      }
      catch (\Throwable $e) {
        $failures[] = sprintf(
          '%s: createInstance() threw %s: %s',
          $id,
          $e::class,
          $e->getMessage(),
        );
        continue;
      }

      $this->assertInstanceOf(FlowDropNodeProcessorInterface::class, $instance);

      foreach ($this->schemaEnvelopeErrors($instance->getParameterSchema()) as $error) {
        $failures[] = "$id: getParameterSchema() $error";
      }

      if (in_array($id, self::PINNED_EMPTY_OUTPUT_SCHEMA, TRUE)) {
        continue;
      }

      foreach ($this->schemaEnvelopeErrors($instance->getOutputSchema()) as $error) {
        $failures[] = "$id: getOutputSchema() $error";
      }
    }

    $this->assertGreaterThan(0, $checked, 'No node-processor plugins were discovered.');

    $this->assertSame([], $failures, sprintf(
      "%d schema-declaration violation(s) across %d plugin(s):\n  %s",
      count($failures),
      $checked,
      implode("\n  ", $failures),
    ));
  }

  /**
   * Pins the four gateway processors that return a bare `[]` output schema.
   *
   * CURRENT BEHAVIOUR, NOT A DESIRED CONTRACT. `AorB`, `BooleanGateway`,
   * `IfElse` and `SwitchGateway` each override `getOutputSchema()` with
   * `return [];`, so they declare neither `type` nor a `properties` map, unlike
   * every other plugin in the manager — including `ConfirmationNode`, which is
   * branching as well and declares a proper envelope. Consumers that read
   * `getOutputSchema()['properties']` (output stripping, EXPO-11) therefore see
   * the same "declares nothing" shape SCH-33 calls a degraded schema, and take
   * the bypass path. This test exists to record that, and must be deleted or
   * inverted the moment the shape is corrected to
   * `['type' => 'object', 'properties' => []]`, the way `Nop` was.
   */
  public function testBranchingGatewaysReturnAnEmptyOutputSchema(): void {
    foreach (self::PINNED_EMPTY_OUTPUT_SCHEMA as $id) {
      $instance = $this->pluginManager()->createInstance($id);
      $this->assertSame(
        [],
        $instance->getOutputSchema(),
        "Plugin '$id' no longer returns a bare [] output schema — if that is "
        . 'the fix, drop it from PINNED_EMPTY_OUTPUT_SCHEMA so the envelope '
        . 'assertion covers it.',
      );
    }
  }

  /**
   * Reserved config property names are never declared as output ports.
   *
   * `instanceTitle` and `instanceDescription` are injected into every node's
   * config schema (SCH-21). Declaring either as an output makes it an exposed,
   * wireable, delivered port, which is exactly the confusion the Idea and Nop
   * fixes removed.
   */
  public function testReservedConfigNamesAreNeverOutputPorts(): void {
    $failures = [];

    foreach ($this->processorPluginIds() as $id) {
      try {
        $instance = $this->pluginManager()->createInstance($id);
      }
      catch (\Throwable) {
        // Instantiation failures are reported by the schema test above; this
        // one must not double-report them.
        continue;
      }

      $properties = $instance->getOutputSchema()['properties'] ?? NULL;
      if (!is_array($properties)) {
        continue;
      }

      foreach (self::RESERVED_CONFIG_NAMES as $reserved) {
        if (array_key_exists($reserved, $properties)) {
          $failures[] = "$id declares reserved config name '$reserved' as an output port";
        }
      }
    }

    $this->assertSame([], $failures, sprintf(
      "%d reserved-name violation(s):\n  %s",
      count($failures),
      implode("\n  ", $failures),
    ));
  }

  /**
   * Checks one schema value against the envelope the abstract base returns.
   *
   * @param array<mixed> $schema
   *   The schema returned by a declaration method.
   *
   * @return list<string>
   *   Human-readable problems; empty when the envelope is well formed.
   */
  private function schemaEnvelopeErrors(array $schema): array {
    $errors = [];

    $type = $schema['type'] ?? NULL;
    if ($type !== 'object') {
      $errors[] = sprintf("declares type %s, expected 'object'", var_export($type, TRUE));
    }

    if (!array_key_exists('properties', $schema)) {
      $errors[] = 'declares no properties map';
    }
    elseif (!is_array($schema['properties'])) {
      $errors[] = sprintf('declares a non-array properties map (%s)', get_debug_type($schema['properties']));
    }

    return $errors;
  }

  /**
   * Returns every discovered node-processor plugin id.
   *
   * @return list<string>
   *   The namespaced plugin ids, as the manager keys its definitions.
   */
  private function processorPluginIds(): array {
    $definitions = $this->pluginManager()->getDefinitions();
    $this->assertNotEmpty($definitions, 'There must be node-processor plugins to check.');

    $ids = [];
    foreach (array_keys($definitions) as $id) {
      $this->assertIsString($id, 'Plugin definitions must be keyed by a string id.');
      $ids[] = $id;
    }

    return $ids;
  }

  /**
   * Returns the node-processor plugin manager.
   */
  private function pluginManager(): FlowDropNodeProcessorPluginManager {
    $manager = $this->container->get('flowdrop.node_processor_plugin_manager');
    $this->assertInstanceOf(FlowDropNodeProcessorPluginManager::class, $manager);

    return $manager;
  }

  /**
   * The plugin attribute declares identity only — no ports, no visuals.
   *
   * SCH-1 is the reason there is exactly one place to look for a node's
   * ports: the two schema methods. If the attribute ever grew a `ports`,
   * `icon` or `category` parameter there would be a second, competing
   * source, and the editor's picture of a node would depend on which one a
   * given caller happened to read. The rule had been marked structural and
   * therefore untestable; it is neither — the attribute's constructor
   * signature is the whole claim, and reflection reads it.
   *
   * Covers spec-registry: SCH-1 (the plugin attribute carries no port or
   * visual data; the schema methods are the only input/output surface)
   */
  public function testPluginAttributeCarriesNoPortOrVisualData(): void {
    $constructor = (new \ReflectionClass(FlowDropNodeProcessor::class))->getConstructor();
    $this->assertNotNull($constructor);

    $declared = array_map(
      static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
      $constructor->getParameters(),
    );

    $this->assertSame(['id', 'label', 'description', 'version', 'deriver'], $declared);
  }

}
