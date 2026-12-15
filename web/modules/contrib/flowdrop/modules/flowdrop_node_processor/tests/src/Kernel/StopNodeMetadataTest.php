<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_node_type\Controller\Api\NodesController;

/**
 * Integration coverage for the Stop terminal node's resolved metadata.
 *
 * A Stop node is a terminal (exit) node, but it is reached via the normal flow
 * — unlike a start node — so it must still get the reserved trigger INPUT port
 * injected. This pins that the real Stop plugin, wired as a node type, is not
 * mistaken for a start node.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[RunTestsInSeparateProcesses]
#[CoversClass(\Drupal\flowdrop_node_type\Service\NodeMetadataResolver::class)]
class StopNodeMetadataTest extends KernelTestBase {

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
   * The Stop node type gets a trigger INPUT port: it is reachable, not a start.
   */
  public function testStopNodeKeepsTriggerInput(): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'stop',
        'label' => 'Stop',
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_processor:stop',
      ])->save();

    $controller = NodesController::create($this->container);
    $response = $controller->getNodeMetadata('stop');
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    $payload = $this->getJsonArray($response);
    $inputs = $this->assertArrayPathList($payload, 'data.metadata.inputs');

    $triggerPorts = array_values(array_filter(
      $inputs,
      static fn (array $port): bool => ($port['id'] ?? '') === ReservedName::PORT_TRIGGER,
    ));
    $this->assertCount(1, $triggerPorts, (string) json_encode($inputs));
    $this->assertSame('input', $triggerPorts[0]['type']);
  }

}
