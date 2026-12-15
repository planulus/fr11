<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\Enum\PortDataType;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Every shipped processor's `type` is a JSON Schema type, and nothing else.
 *
 * Why a runtime sweep when PHPStan already checks this.
 *
 * The `SchemaTypeName` alias on `PropertySchema` closes the door on a `type`
 * written as a LITERAL, which is how 110-odd of these declarations are
 * written and how every one of the six mistyped ports was written. It cannot
 * see two things:
 *
 * - a schema assembled at run time, from a config entity, a derivative's
 *   fixture, or an `array_map` over something the analyser only knows as
 *   `array<string, mixed>`;
 * - the ARRAY form of `type` (`['string', 'null']`), whose members widen to
 *   `string` the moment the list is built rather than spelled out.
 *
 * Both are exactly where a lane name would survive, so this walks every
 * instantiable processor the test site has and reads what it actually
 * returns. A failure here names the plugin and the property, because the
 * whole cost of the original defect was that nothing named anything: the
 * lane derivation answered a miss with `string`, `SchemaFragmentChecker`
 * swallowed the difference at the boundary, and the only symptom was a
 * handle the wrong colour.
 *
 * Covers spec-registry: SCH-34 (a property's `type` is a JSON Schema type)
 * and spec-registry: SCH-37 (control ports declare a lane, never a `type`).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
class SchemaTypeVocabularySweepTest extends KernelTestBase {

  /**
   * JSON Schema's seven type words — the whole of SCH-34's vocabulary.
   */
  private const JSON_SCHEMA_TYPES = [
    'string', 'number', 'integer', 'boolean', 'null', 'object', 'array',
  ];

  /**
   * {@inheritdoc}
   *
   * Every module that ships a node processor and can be installed standalone.
   * The sweep is only as wide as this list, so a new processor module belongs
   * here — an unlisted module's plugins are simply not discovered, which
   * reads as a pass.
   *
   * `flowdrop_chat` is absent because its services need
   * `flowdrop_ai_provider`, which cannot be a composer dependency of this
   * package (it depends on flowdrop, and the cycle is why phpstan.neon
   * ignores its namespace too). BuildSystemPrompt is therefore covered by
   * the static gate alone.
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_interrupt',
    'flowdrop_memory',
    'flowdrop_stategraph',
    'flowdrop_trigger',
    'flowdrop_workflow_executor',
    'flowdrop_session',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
  }

  /**
   * No shipped processor writes a lane name into a property's `type`.
   */
  public function testEveryDeclaredTypeIsOneOfTheSevenWords(): void {
    $violations = [];
    $checked = 0;

    foreach ($this->processors() as $pluginId => $processor) {
      foreach (['getParameterSchema', 'getOutputSchema'] as $method) {
        $schema = $processor->$method();
        $properties = $schema['properties'] ?? [];
        if (!is_array($properties)) {
          continue;
        }
        foreach ($properties as $name => $property) {
          if (!is_array($property) || !array_key_exists('type', $property)) {
            continue;
          }
          $checked++;
          foreach ($this->typeWords($property['type']) as $word) {
            if (in_array($word, self::JSON_SCHEMA_TYPES, TRUE)) {
              continue;
            }
            $violations[] = sprintf(
              '%s::%s()["%s"] declares type "%s"%s',
              $pluginId,
              $method,
              (string) $name,
              $word,
              PortDataType::isShipped($word)
                ? ' — that is a LANE. Declare it with x-data-type instead.'
                : ' — not one of JSON Schema\'s seven types.',
            );
          }
        }
      }
    }

    $this->assertNotSame(0, $checked,
      'The sweep found no declared types at all, so it proves nothing — the '
      . 'plugin manager or the module list is wrong, not the schemas.');
    $this->assertSame([], $violations, implode("\n", $violations));
  }

  /**
   * Every lane a shipped processor derives is one the editor is told about.
   *
   * The runtime half of SCH-10: PHPStan pins the derivation's RANGE to the
   * enum, and NodesControllerPortConfigTest pins the enum to the served
   * payload, but neither walks the actual declarations. A lane the payload
   * never declares leaves its port compatible with nothing in the editor —
   * not even with another port of its own lane.
   *
   * Covers spec-registry: SCH-10 (every mapped dataType is served).
   */
  public function testEveryDeclaredLaneIsShipped(): void {
    $violations = [];

    foreach ($this->processors() as $pluginId => $processor) {
      foreach (['getParameterSchema', 'getOutputSchema'] as $method) {
        $schema = $processor->$method();
        $properties = $schema['properties'] ?? [];
        if (!is_array($properties)) {
          continue;
        }
        foreach ($properties as $name => $property) {
          if (!is_array($property)) {
            continue;
          }
          $lane = $property['x-data-type'] ?? NULL;
          if ($lane === NULL) {
            continue;
          }
          if (!is_string($lane) || !PortDataType::isShipped($lane)) {
            $violations[] = sprintf(
              '%s::%s()["%s"] declares x-data-type "%s", which the port '
              . 'configuration payload never serves.',
              $pluginId,
              $method,
              (string) $name,
              is_string($lane) ? $lane : get_debug_type($lane),
            );
          }
        }
      }
    }

    $this->assertSame([], $violations, implode("\n", $violations));
  }

  /**
   * Every instantiable node processor on the test site.
   *
   * @return iterable<string, \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface>
   *   Keyed by plugin id.
   */
  private function processors(): iterable {
    $manager = $this->container->get('flowdrop.node_processor_plugin_manager');
    foreach (array_keys($manager->getDefinitions()) as $pluginId) {
      $pluginId = (string) $pluginId;
      try {
        $processor = $manager->createInstance($pluginId);
      }
      catch (\Exception) {
        // A plugin whose dependencies the test site does not provide is out
        // of this sweep's reach, not a failure of it.
        continue;
      }
      if ($processor instanceof FlowDropNodeProcessorInterface) {
        yield $pluginId => $processor;
      }
    }
  }

  /**
   * Normalizes a `type` value to the list of words it declares.
   *
   * @param mixed $type
   *   The declared `type`: a string, or JSON Schema's union array form.
   *
   * @return list<string>
   *   Every word the declaration names. A non-string member is rendered as
   *   its debug type so the failure message stays readable.
   */
  private function typeWords(mixed $type): array {
    if (is_string($type)) {
      return [$type];
    }
    if (!is_array($type)) {
      return [get_debug_type($type)];
    }

    return array_values(array_map(
      static fn (mixed $word): string => is_string($word) ? $word : get_debug_type($word),
      $type,
    ));
  }

}
