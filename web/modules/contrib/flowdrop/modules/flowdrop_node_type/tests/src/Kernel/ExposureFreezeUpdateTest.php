<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Covers flowdrop_node_type_update_10004, the one-time exposure freeze.
 *
 * Before exposure became config-only, a port the plugin schema declared
 * `x-exposed-by-default: false` relied on that suggestion at runtime. The hook
 * materializes the suggestion into config so the switch preserves behaviour on
 * sites and third-party node types that predate the key. Two properties make it
 * safe, and both are asserted here: it writes FALSE only (exposed is the
 * absent-key case, matching the shipped-config convention), and it never
 * touches a config key that already exists, so an author's choice survives.
 *
 * The probe plugin declares one hidden input and one hidden output alongside
 * two it says nothing about, so each case turns on the plugin flag alone.
 *
 * Covers spec-registry: EXPO-9 (update_10004 freezes FALSE only, idempotent).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
class ExposureFreezeUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_type_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
    $this->container->get('module_handler')->loadInclude('flowdrop_node_type', 'install');
  }

  /**
   * Creates a node type on the exposure probe.
   *
   * @param string $id
   *   The node type ID.
   * @param array<string, array<string, mixed>> $parameters
   *   The parameter config map.
   * @param array<string, array<string, mixed>> $outputs
   *   The output config map.
   */
  private function createNodeType(string $id, array $parameters, array $outputs): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => $id,
        'label' => ucfirst($id),
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_type_test:exposure_probe',
        'parameters' => $parameters,
        'outputs' => $outputs,
      ])->save();
  }

  /**
   * Loads a node type entity.
   *
   * @param string $id
   *   The node type ID.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface
   *   The entity.
   */
  private function nodeType(string $id): FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')->loadUnchanged($id);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    return $entity;
  }

  /**
   * A hidden port becomes an explicit FALSE; an exposed one stays keyless.
   */
  public function testFreezesFalseOnlyOnPortsThatExist(): void {
    $this->createNodeType('freeze_ports', [
      'visible_in' => ['connectable' => TRUE],
      'hidden_in' => ['connectable' => TRUE],
    ], [
      'visible_out' => ['exposed' => TRUE],
      'hidden_out' => ['exposed' => TRUE],
    ]);

    flowdrop_node_type_update_10004();

    $entity = $this->nodeType('freeze_ports');
    $this->assertFalse($entity->getParameters()['hidden_in']['exposed_by_default'],
      "The plugin's hidden suggestion must be frozen into config.");
    $this->assertFalse($entity->getOutputs()['hidden_out']['exposed_by_default'],
      "The plugin's hidden suggestion must be frozen for outputs too.");

    $this->assertArrayNotHasKey('exposed_by_default', $entity->getParameters()['visible_in'],
      'An exposed default is the absent-key case and must stay absent.');
    $this->assertArrayNotHasKey('exposed_by_default', $entity->getOutputs()['visible_out'],
      'An exposed default is the absent-key case and must stay absent.');
  }

  /**
   * A parameter that is no port, and an output the type removed, are skipped.
   *
   * Exposure is the default of an instance toggle on a port that exists. A
   * non-connectable parameter has no input port, and `exposed: false` means
   * the output port does not exist at all, so freezing a default onto either
   * would be writing config nothing reads.
   */
  public function testNonPortsAreLeftAlone(): void {
    $this->createNodeType('freeze_nonports', [
      'hidden_in' => ['connectable' => FALSE, 'configurable' => TRUE],
    ], [
      'hidden_out' => ['exposed' => FALSE],
    ]);

    flowdrop_node_type_update_10004();

    $entity = $this->nodeType('freeze_nonports');
    $this->assertArrayNotHasKey('exposed_by_default', $entity->getParameters()['hidden_in'],
      'A non-connectable parameter is not a port and needs no exposure default.');
    $this->assertArrayNotHasKey('exposed_by_default', $entity->getOutputs()['hidden_out'],
      'An output the node type does not expose is not a port.');
  }

  /**
   * A saved key is never overwritten, so an explicit TRUE survives.
   */
  public function testExistingKeysAreNeverOverwritten(): void {
    $this->createNodeType('freeze_explicit', [
      // The author overruled the plugin: this hidden-by-suggestion port is
      // deliberately exposed.
      'hidden_in' => ['connectable' => TRUE, 'exposed_by_default' => TRUE],
    ], [
      'hidden_out' => ['exposed' => TRUE, 'exposed_by_default' => TRUE],
    ]);

    flowdrop_node_type_update_10004();

    $entity = $this->nodeType('freeze_explicit');
    $this->assertTrue($entity->getParameters()['hidden_in']['exposed_by_default'],
      "An author's explicit TRUE must survive the freeze.");
    $this->assertTrue($entity->getOutputs()['hidden_out']['exposed_by_default'],
      "An author's explicit TRUE must survive the freeze on outputs too.");
  }

  /**
   * Re-running the hook changes nothing.
   */
  public function testFreezeIsIdempotent(): void {
    $this->createNodeType('freeze_twice', [
      'visible_in' => ['connectable' => TRUE],
      'hidden_in' => ['connectable' => TRUE],
    ], [
      'hidden_out' => ['exposed' => TRUE],
    ]);

    flowdrop_node_type_update_10004();
    $first = $this->nodeType('freeze_twice');
    $parameters = $first->getParameters();
    $outputs = $first->getOutputs();

    flowdrop_node_type_update_10004();
    $second = $this->nodeType('freeze_twice');

    $this->assertSame($parameters, $second->getParameters());
    $this->assertSame($outputs, $second->getOutputs());
  }

}
