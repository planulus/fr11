<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Covers flowdrop_node_type_update_10005 against a simulated alpha10 install.
 *
 * The hook repairs sites installed fresh on `2.0.0-alpha10`, whose imported
 * config carries the `exposed_by_default: false` flags the exposure sweep
 * wrote onto 29 already-connectable parameters. Shipped config no longer
 * carries them, so the fixture re-introduces the flags to reproduce such a
 * site before running the hook.
 *
 * Worth covering rather than trusting: this repo has already shipped an
 * update hook whose guard always short-circuited, so it silently did nothing
 * on every site (see `2.0.0-alpha10`'s base-field entry). A no-op repair is
 * indistinguishable from a successful one without a test.
 *
 * Covers spec-registry: EXPO-9 (10005 unsets only the swept exact FALSE).
 *
 * @group flowdrop_node_type
 */
class ExposureSweepRepairUpdateTest extends KernelTestBase {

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
    $this->installEntitySchema('flowdrop_node_type');
    $this->installConfig(['flowdrop_node_processor']);
    $this->container->get('module_handler')->loadInclude('flowdrop_node_type', 'install');
  }

  /**
   * Loads a node type's parameter config map.
   *
   * @param string $id
   *   The node type id.
   *
   * @return array<string, array<string, mixed>>
   *   The parameters map.
   */
  private function parametersOf(string $id): array {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')->load($id);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    return $entity->getParameters();
  }

  /**
   * Writes an exposure flag onto a node type parameter.
   *
   * @param string $id
   *   The node type id.
   * @param string $param
   *   The parameter name.
   * @param bool $value
   *   The flag to store.
   */
  private function setExposureFlag(string $id, string $param, bool $value): void {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type');
    $entity = $storage->load($id);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    $parameters = $entity->getParameters();
    $parameters[$param]['exposed_by_default'] = $value;
    $entity->setParameters($parameters);
    $entity->save();
  }

  /**
   * The hook clears the swept flags and leaves everything else alone.
   */
  public function testSweptFlagsAreClearedAndDeliberateChoicesKept(): void {
    // Shipped config must already be clean — the config half of the fix.
    $this->assertArrayNotHasKey('exposed_by_default', $this->parametersOf('repeat')['value'],
      'Shipped config must no longer carry the swept flag.');

    // Reproduce an alpha10 fresh install across three of the 29, including a
    // configurable: false one (entity_save.entity_id) whose only possible
    // source is an edge.
    $this->setExposureFlag('repeat', 'value', FALSE);
    $this->setExposureFlag('entity_save', 'entity_id', FALSE);
    $this->setExposureFlag('reason', 'tool', FALSE);
    // An author's explicit TRUE, and a port outside the swept set that ships
    // hidden by design — neither may be touched.
    $this->setExposureFlag('entity_save', 'bundle', TRUE);
    $this->assertFalse($this->parametersOf('logger')['level']['exposed_by_default']);

    flowdrop_node_type_update_10005();

    $this->assertArrayNotHasKey('exposed_by_default', $this->parametersOf('repeat')['value']);
    $this->assertArrayNotHasKey('exposed_by_default', $this->parametersOf('entity_save')['entity_id']);
    $this->assertArrayNotHasKey('exposed_by_default', $this->parametersOf('reason')['tool']);

    $this->assertTrue($this->parametersOf('entity_save')['bundle']['exposed_by_default'],
      "An author's explicit TRUE must survive the repair.");
    $this->assertFalse($this->parametersOf('logger')['level']['exposed_by_default'],
      'A port hidden by design is outside the swept set and must stay hidden.');
  }

  /**
   * Re-running the hook changes nothing.
   */
  public function testRepairIsIdempotent(): void {
    $this->setExposureFlag('repeat', 'value', FALSE);

    flowdrop_node_type_update_10005();
    $after = $this->parametersOf('repeat');

    flowdrop_node_type_update_10005();
    $this->assertSame($after, $this->parametersOf('repeat'));
  }

}
