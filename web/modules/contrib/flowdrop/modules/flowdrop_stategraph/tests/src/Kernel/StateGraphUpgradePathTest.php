<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the flowdrop_stategraph upgrade path for this release's config.
 *
 * `config/install` runs on module INSTALL only, so the new `state_storage` node
 * type reaches fresh installs and skips every existing site — which is every
 * site that already has the module, since the entity has never shipped before.
 * Without the hook it stays impossible to place on exactly the sites whose
 * operators have been reading the documentation for it.
 *
 * The fixture reproduces a pre-upgrade site by deleting from the imported
 * config exactly what this release added.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
class StateGraphUpgradePathTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'text',
    'flowdrop_ui_components',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_job',
    'flowdrop_workflow',
    'flowdrop_pipeline',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_stategraph',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_type');
    $this->installConfig(['flowdrop_stategraph']);
    $this->container->get('module_handler')->loadInclude('flowdrop_stategraph', 'post_update.php');
  }

  /**
   * Tests the hook installs the node type a pre-upgrade site lacks.
   */
  public function testMissingNodeTypeIsInstalled(): void {
    // deleteNodeType() asserts the entity was there and removes it, which is
    // the whole fixture: a site with the module and without the node type.
    $this->deleteNodeType();

    flowdrop_stategraph_post_update_install_state_storage_node_type();

    $nodeType = $this->loadNodeType();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType);
    $this->assertTrue($nodeType->status());
    $this->assertSame('flowdrop_stategraph:state_storage', $nodeType->getExecutorPlugin());
  }

  /**
   * Tests the installed entity matches the shipped file, not a partial copy.
   *
   * The hook reads the shipped YAML rather than building the entity in code, so
   * an upgraded site converges on the fresh-install shape. Asserting the ports
   * specifically because that is what diverges silently: a node type whose
   * outputs are missing produces a canvas nothing can be wired from.
   */
  public function testInstalledEntityMatchesTheShippedShape(): void {
    $fresh = $this->loadNodeType();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $fresh);
    $expectedOutputs = $fresh->getOutputs();
    $expectedParameters = $fresh->getParameters();

    $this->deleteNodeType();
    flowdrop_stategraph_post_update_install_state_storage_node_type();

    $upgraded = $this->loadNodeType();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $upgraded);
    $this->assertSame($expectedOutputs, $upgraded->getOutputs());
    $this->assertSame($expectedParameters, $upgraded->getParameters());
  }

  /**
   * Tests a site's own hand-built node type is left alone.
   *
   * Hand-building the entity was the only way to use the node before it
   * shipped, so an existing one is a site decision and the hook must not
   * overwrite it.
   */
  public function testExistingNodeTypeIsLeftAlone(): void {
    $nodeType = $this->loadNodeType();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType);
    $nodeType->set('label', 'Hand-built State Storage')->save();

    flowdrop_stategraph_post_update_install_state_storage_node_type();

    $reloaded = $this->loadNodeType();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $reloaded);
    $this->assertSame('Hand-built State Storage', $reloaded->label());
  }

  /**
   * Tests running the hook twice changes nothing the second time.
   */
  public function testInstallIsIdempotent(): void {
    $this->deleteNodeType();

    flowdrop_stategraph_post_update_install_state_storage_node_type();
    $first = $this->loadNodeType();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $first);
    $uuid = $first->uuid();

    flowdrop_stategraph_post_update_install_state_storage_node_type();
    $second = $this->loadNodeType();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $second);

    // A second create() would mint a new uuid; the same one proves the guard
    // short-circuited rather than rebuilding the entity.
    $this->assertSame($uuid, $second->uuid());
  }

  /**
   * Deletes the state_storage node type, reproducing a pre-upgrade site.
   */
  private function deleteNodeType(): void {
    $nodeType = $this->loadNodeType();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType,
      'Fixture: the entity must ship in config/install to be removed here.');
    $nodeType->delete();
  }

  /**
   * Loads the state_storage node type, or NULL when the site has none.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface|null
   *   The node type, or NULL.
   */
  private function loadNodeType(): ?FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')->load('state_storage');

    return $entity instanceof FlowDropNodeTypeInterface ? $entity : NULL;
  }

}
