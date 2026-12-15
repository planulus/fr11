<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the `conversation_buffer` node type against its processor schema.
 *
 * `ConversationBuffer::process()` reads a `backend` parameter and
 * `getParameterSchema()` declares it, but the shipped `flowdrop_node_type`
 * config omitted it entirely. `ParameterResolver` only honours entity config
 * for a parameter it lists in the node type's `parameters` map — an
 * undeclared parameter always resolves `configurable` to FALSE, so a
 * workflow instance's `backend: entity` choice was silently discarded in
 * favour of the schema default (`static`) no matter what the author picked.
 * A node instance asking for durable, entity-backed storage silently stayed
 * on the ephemeral static tier.
 *
 * This test pins both schemas against each other so a parameter added to one
 * side and not the other (this bug, or its inverse) fails here instead of
 * silently never wiring up.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
class ConversationBufferNodeTypeTest extends KernelTestBase {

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
  }

  /**
   * Installing the module makes the node placeable.
   */
  public function testNodeTypeIsInstalledAndEnabled(): void {
    $nodeType = $this->nodeType();

    $this->assertTrue($nodeType->status(), 'A disabled node type is not offered in the editor.');
    $this->assertSame(
      'flowdrop_memory:conversation_buffer',
      $nodeType->getExecutorPlugin(),
      'The node type must point at the processor that implements it.',
    );
  }

  /**
   * The declared parameters match the processor's parameter schema.
   *
   * This is the conformance check that would have caught the missing
   * `backend` parameter: the plugin schema and the node type's `parameters`
   * map must list exactly the same names (internal `__`-prefixed parameters
   * excluded on both sides), or one side silently never wires up.
   */
  public function testParametersMatchTheProcessorSchema(): void {
    $processor = $this->container->get('flowdrop.node_processor_plugin_manager')
      ->createInstance('flowdrop_memory:conversation_buffer');
    $schema = $processor->getParameterSchema();
    $this->assertIsArray($schema['properties']);

    $fromCode = array_values(array_filter(
      array_keys($schema['properties']),
      static fn(string $name) => !str_starts_with($name, '__'),
    ));
    $fromConfig = array_keys($this->nodeType()->getParameters());
    sort($fromCode);
    sort($fromConfig);

    $this->assertSame($fromCode, $fromConfig,
      'Every configurable parameter must exist on both sides or it silently never wires up.');
  }

  /**
   * The declared outputs match the processor's output schema.
   */
  public function testOutputsMatchTheProcessorSchema(): void {
    $processor = $this->container->get('flowdrop.node_processor_plugin_manager')
      ->createInstance('flowdrop_memory:conversation_buffer');
    $schema = $processor->getOutputSchema();
    $this->assertArrayHasKey('properties', $schema);
    $properties = $schema['properties'];
    $this->assertIsArray($properties);

    $fromCode = array_keys($properties);
    $fromConfig = array_keys($this->nodeType()->getOutputs());
    sort($fromCode);
    sort($fromConfig);

    $this->assertSame($fromCode, $fromConfig,
      'An output missing from the node type cannot be connected to anything downstream.');
  }

  /**
   * A hidden-by-default output says so on BOTH sides.
   *
   * Key parity above is not enough. Exposure resolves from config only, but
   * the plugin schema's `x-exposed-by-default` is what `NodeTypeGenerator`
   * and the node type form seed a freshly generated entity from — so a port
   * the shipped config hides while the plugin stays silent regenerates as
   * exposed, and the divergence is invisible until an author compares two
   * canvases. That is precisely the drift the `appended` post_update hook
   * exists to repair on upgraded sites; this keeps a new port from opening
   * it again.
   *
   * Covers spec-registry: MEM-14
   */
  public function testHiddenOutputsAgreeAcrossSchemaAndConfig(): void {
    $processor = $this->container->get('flowdrop.node_processor_plugin_manager')
      ->createInstance('flowdrop_memory:conversation_buffer');
    $schema = $processor->getOutputSchema();
    $this->assertArrayHasKey('properties', $schema);
    $properties = $schema['properties'];
    $this->assertIsArray($properties);
    $outputs = $this->nodeType()->getOutputs();

    foreach ($properties as $name => $definition) {
      $this->assertArrayHasKey($name, $outputs);
      $this->assertIsArray($definition);
      // Absent on either side means exposed — that IS the default both
      // `filterOutputSchema()` and the form seeder resolve to.
      $suggested = $definition['x-exposed-by-default'] ?? TRUE;
      $shipped = $outputs[$name]['exposed_by_default'] ?? TRUE;
      $this->assertSame($suggested, $shipped, sprintf(
        'The `%s` output is %s in the plugin schema but %s in shipped config.',
        $name,
        $suggested ? 'exposed by default' : 'hidden by default',
        $shipped ? 'exposed by default' : 'hidden by default',
      ));
    }
  }

  /**
   * The `backend` parameter is configurable and defaults to `static`.
   *
   * Pins the exact fix: `backend` must be author-configurable (so a
   * workflow instance's choice is actually honoured by ParameterResolver)
   * but not connectable (a storage address is not runtime data), with the
   * plugin's own default so existing instances are unaffected until an
   * author explicitly opts into a durable tier.
   */
  public function testBackendParameterIsConfigurableWithStaticDefault(): void {
    $backend = $this->nodeType()->getParameter('backend');

    $this->assertNotNull($backend, 'The backend parameter must exist on the node type.');
    $this->assertTrue($backend['configurable'] ?? FALSE,
      'An author must be able to pick the storage tier per instance.');
    $this->assertFalse($backend['connectable'] ?? TRUE,
      'A storage address is not runtime data.');
    $this->assertSame('static', $backend['default'] ?? NULL,
      "The node type's default must match the plugin's own default.");
  }

  /**
   * Loads the installed node type.
   */
  private function nodeType(): FlowDropNodeTypeInterface {
    $nodeType = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load('conversation_buffer');

    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType,
      'The conversation_buffer node type must ship in config/install.');
    return $nodeType;
  }

}
