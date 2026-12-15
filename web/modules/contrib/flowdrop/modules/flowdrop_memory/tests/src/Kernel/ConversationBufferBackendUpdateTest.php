<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers flowdrop_memory_update_10001, the conversation_buffer backfill.
 *
 * The shipped install config omitted `backend` from the `conversation_buffer`
 * node type's parameter map, even though `ConversationBuffer::process()`
 * reads it and `getParameterSchema()` declares it. Because
 * `ParameterResolver` only honours entity config for a parameter it lists,
 * an existing site's node type entity — created before the fix and never
 * re-imported — is stuck without it forever unless an update hook adds it.
 * This reproduces exactly that: a fixture built by removing `backend` from
 * the (now-fixed) shipped config, standing in for a pre-fix active entity.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
class ConversationBufferBackendUpdateTest extends KernelTestBase {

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
    'flowdrop_memory',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_node_category', 'flowdrop_node_type', 'flowdrop_memory']);
    $this->container->get('module_handler')->loadInclude('flowdrop_memory', 'install');
  }

  /**
   * Removes `backend` from the installed entity, simulating a pre-fix site.
   */
  private function reproducePreFixEntity(): void {
    $entity = $this->load();
    $parameters = $entity->getParameters();
    $this->assertArrayHasKey('backend', $parameters,
      'Precondition: shipped config must currently declare backend.');
    unset($parameters['backend']);
    $entity->setParameters($parameters);
    $entity->save();

    $this->assertArrayNotHasKey('backend', $this->load()->getParameters());
  }

  /**
   * The hook adds `backend` with the plugin's own default, when missing.
   */
  public function testAddsBackendParameterWhenMissing(): void {
    $this->reproducePreFixEntity();

    $this->assertSame(
      'Added the backend parameter to the conversation_buffer node type.',
      flowdrop_memory_update_10001(),
    );

    $backend = $this->load()->getParameters()['backend'] ?? NULL;
    $this->assertIsArray($backend);
    $this->assertTrue($backend['configurable'] ?? FALSE);
    $this->assertFalse($backend['connectable'] ?? TRUE);
    $this->assertFalse($backend['required'] ?? TRUE);
    $this->assertSame('static', $backend['default'] ?? NULL);
  }

  /**
   * A site that already has `backend` is left untouched.
   *
   * Covers a fresh install, or a site where the hook already ran, and
   * confirms an operator's own customisation survives too.
   */
  public function testLeavesAnExistingBackendParameterAlone(): void {
    $entity = $this->load();
    $parameters = $entity->getParameters();
    $parameters['backend']['default'] = 'entity';
    $entity->setParameters($parameters);
    $entity->save();

    $this->assertSame(
      'The conversation_buffer node type already declares backend; nothing to update.',
      flowdrop_memory_update_10001(),
    );

    $this->assertSame('entity', $this->load()->getParameters()['backend']['default'] ?? NULL,
      "An operator's customised default must survive the update.");
  }

  /**
   * Re-running the hook after it already added the parameter is a no-op.
   */
  public function testIsIdempotent(): void {
    $this->reproducePreFixEntity();

    flowdrop_memory_update_10001();
    $after = $this->load()->getParameters();

    flowdrop_memory_update_10001();
    $this->assertSame($after, $this->load()->getParameters());
  }

  /**
   * A site missing the node type entirely is reported, not fatal.
   */
  public function testReportsWhenTheNodeTypeIsAbsent(): void {
    $this->load()->delete();

    $this->assertSame(
      'No conversation_buffer node type found; nothing to update.',
      flowdrop_memory_update_10001(),
    );
  }

  /**
   * Loads the conversation_buffer node type entity.
   */
  private function load(): FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load('conversation_buffer');

    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    return $entity;
  }

}
