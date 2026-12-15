<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers flowdrop_interrupt_update_10006, the Call and Wait backfill.
 *
 * The hook exists because the processor shipped without its node type, so on
 * an existing site the node is in code and nowhere in the editor. What makes
 * it safe is its narrowness, and that is what is asserted here: it installs
 * `call_and_wait` when absent, never overwrites a copy the operator has
 * customised, and — the regression this test guards — never re-creates any
 * other node type the module ships. A module-wide default-config install
 * satisfies the first two and fails the third, silently resurrecting node
 * types an operator deliberately deleted.
 *
 * spec-registry: INT-20
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
class CallAndWaitNodeTypeUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_runtime',
    'flowdrop_session',
    'flowdrop_interrupt',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('module_handler')
      ->loadInclude('flowdrop_interrupt', 'install');
  }

  /**
   * A site missing the node type gets it, enabled and pointing at its plugin.
   */
  public function testInstallsTheNodeTypeWhenAbsent(): void {
    $this->assertNull($this->load('call_and_wait'),
      'Precondition: the node type must not exist before the update runs.');

    $this->assertSame(
      'Installed the Call and Wait node type.',
      flowdrop_interrupt_update_10006(),
    );

    $nodeType = $this->load('call_and_wait');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType);
    $this->assertSame('flowdrop_interrupt:call_and_wait', $nodeType->getExecutorPlugin());
    $this->assertTrue($nodeType->status());
  }

  /**
   * Running it twice changes nothing — and an operator's edits survive.
   */
  public function testCustomisedNodeTypeSurvivesRerun(): void {
    flowdrop_interrupt_update_10006();

    $nodeType = $this->load('call_and_wait');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType);
    $nodeType->set('label', 'Ring the warehouse')->save();

    flowdrop_interrupt_update_10006();

    $reloaded = $this->load('call_and_wait');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $reloaded);
    $this->assertSame('Ring the warehouse', $reloaded->label(),
      'A second run must not restore the shipped label over the operator’s.');
  }

  /**
   * A node type the operator deleted stays deleted.
   *
   * This is the regression guard. The hook is about `call_and_wait` and
   * nothing else; installing the module's whole default-config directory
   * would bring `confirmation` back from the dead as a side effect of an
   * unrelated update.
   */
  public function testDoesNotResurrectAnotherDeletedNodeType(): void {
    $this->installConfig(['flowdrop_node_category', 'flowdrop_node_type', 'flowdrop_interrupt']);

    foreach (['call_and_wait', 'confirmation'] as $id) {
      $existing = $this->load($id);
      $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $existing,
        sprintf('Precondition: %s ships in config/install.', $id));
      $existing->delete();
    }

    flowdrop_interrupt_update_10006();

    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $this->load('call_and_wait'),
      'The one node type the hook is about must be installed.');
    $this->assertNull($this->load('confirmation'),
      'An unrelated node type the operator removed must not come back.');
  }

  /**
   * Loads a node type, or NULL when it does not exist.
   */
  private function load(string $id): ?FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load($id);

    return $entity instanceof FlowDropNodeTypeInterface ? $entity : NULL;
  }

}
