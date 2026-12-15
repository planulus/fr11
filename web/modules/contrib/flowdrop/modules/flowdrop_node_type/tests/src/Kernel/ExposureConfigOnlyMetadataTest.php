<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_type\Controller\Api\NodesController;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;

/**
 * API-generated port exposure comes from config, never from the plugin.
 *
 * `x-exposed-by-default` in plugin PHP is a form-time suggestion: it seeds the
 * node type form's checkbox and is frozen into config by the generator and the
 * one-time update hooks. Past that point it is inert. The metadata the editor
 * consumes therefore reports a port as exposed whenever config says nothing —
 * even when the processor's own schema declares the port hidden — because the
 * canvas is the contract and config is the only store of it.
 *
 * The probe plugin declares one hidden input (`hidden_in`) and one hidden
 * output (`hidden_out`), so each assertion below turns on exactly the
 * difference between reading the plugin flag and reading config.
 *
 * Covers spec-registry: EXPO-6 (plugin flag never read at API generation).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(NodeMetadataResolver::class)]
class ExposureConfigOnlyMetadataTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_node_type_test',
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
   * Creates a node type on the exposure probe and returns its API metadata.
   *
   * @param string $id
   *   The node type ID.
   * @param array<string, mixed> $values
   *   Extra node type entity values (parameters, outputs).
   *
   * @return array<string, mixed>
   *   The metadata array from the API response.
   */
  private function metadataFor(string $id, array $values): array {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create($values + [
        'id' => $id,
        'label' => ucfirst($id),
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_type_test:exposure_probe',
      ])->save();

    $controller = NodesController::create($this->container);
    $response = $controller->getNodeMetadata($id);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    $payload = $this->getJsonArray($response);
    return $this->assertArrayPathArray($payload, 'data.metadata');
  }

  /**
   * The port with the given id, from a metadata port list.
   *
   * @param array<int, array<string, mixed>> $ports
   *   The port arrays.
   * @param string $portId
   *   The port id to find.
   *
   * @return array<string, mixed>
   *   The port array.
   */
  private function port(array $ports, string $portId): array {
    foreach ($ports as $port) {
      if (($port['id'] ?? '') === $portId) {
        return $port;
      }
    }
    $this->fail("No port '{$portId}' in the generated metadata.");
  }

  /**
   * A plugin-hidden port with no config key is reported exposed.
   *
   * This is the EXPO-8 seam, seen from the API side: a site whose node type
   * config predates the flag (or a parameter added to the plugin after the
   * last save) carries no `exposed_by_default`, so the port is exposed and
   * wireable regardless of the plugin's suggestion. `exposedByDefault` is
   * emitted only when it diverges from exposed, so its absence is the
   * assertion.
   */
  public function testPluginHiddenPortWithNoConfigKeyIsExposed(): void {
    $metadata = $this->metadataFor('config_silent', [
      'parameters' => [
        'visible_in' => ['connectable' => TRUE],
        'hidden_in' => ['connectable' => TRUE],
      ],
      'outputs' => [
        'visible_out' => ['exposed' => TRUE],
        'hidden_out' => ['exposed' => TRUE],
      ],
    ]);

    $this->assertArrayNotHasKey(
      'exposedByDefault',
      $this->port($this->assertArrayPathList($metadata, 'inputs'), 'hidden_in'),
      'The plugin suggestion must not reach the generated input port.',
    );
    $this->assertArrayNotHasKey(
      'exposedByDefault',
      $this->port($this->assertArrayPathList($metadata, 'outputs'), 'hidden_out'),
      'The plugin suggestion must not reach the generated output port.',
    );
  }

  /**
   * Config decides in both directions, whatever the plugin suggests.
   *
   * The plugin says `hidden_in`/`hidden_out` ship hidden and says nothing
   * about `visible_in`/`visible_out`. Config inverts both, and the generated
   * metadata follows config exactly.
   */
  public function testConfigInvertsThePluginSuggestionBothWays(): void {
    $metadata = $this->metadataFor('config_wins', [
      'parameters' => [
        // Plugin: silent. Config: hidden.
        'visible_in' => ['connectable' => TRUE, 'exposed_by_default' => FALSE],
        // Plugin: hidden. Config: exposed.
        'hidden_in' => ['connectable' => TRUE, 'exposed_by_default' => TRUE],
      ],
      'outputs' => [
        'visible_out' => ['exposed' => TRUE, 'exposed_by_default' => FALSE],
        'hidden_out' => ['exposed' => TRUE, 'exposed_by_default' => TRUE],
      ],
    ]);

    $this->assertFalse(
      $this->port($this->assertArrayPathList($metadata, 'inputs'), 'visible_in')['exposedByDefault'] ?? NULL,
      "Config's FALSE must hide a port the plugin says nothing about.",
    );
    $this->assertArrayNotHasKey(
      'exposedByDefault',
      $this->port($this->assertArrayPathList($metadata, 'inputs'), 'hidden_in'),
      "Config's TRUE must expose a port the plugin declares hidden.",
    );

    $this->assertFalse(
      $this->port($this->assertArrayPathList($metadata, 'outputs'), 'visible_out')['exposedByDefault'] ?? NULL,
      "Config's FALSE must hide an output the plugin says nothing about.",
    );
    $this->assertArrayNotHasKey(
      'exposedByDefault',
      $this->port($this->assertArrayPathList($metadata, 'outputs'), 'hidden_out'),
      "Config's TRUE must expose an output the plugin declares hidden.",
    );
  }

}
