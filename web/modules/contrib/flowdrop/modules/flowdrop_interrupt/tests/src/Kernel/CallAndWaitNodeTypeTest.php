<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\Core\Http\ClientFactory;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_interrupt\Plugin\FlowDropNodeProcessor\CallAndWaitNode;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the Call and Wait node is placeable and matches its processor.
 *
 * A processor plugin with no `flowdrop_node_type` entity exists in code and
 * nowhere in the editor — the node cannot be dropped on a canvas at all.
 * Unit-testing the plugin directly cannot catch that, because instantiating
 * the class never consults the node type. This test does.
 *
 * It also pins the two schemas against each other. The node type is the
 * config-side contract and `getParameterSchema()` / `getOutputSchema()` are
 * the code-side one; nothing else makes them agree, so a port renamed on one
 * side and not the other would otherwise surface as a silently unwired
 * input at runtime.
 *
 * spec-registry: INT-20
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
class CallAndWaitNodeTypeTest extends KernelTestBase {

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
    $this->installConfig(['flowdrop_node_category', 'flowdrop_node_type', 'flowdrop_interrupt']);
  }

  /**
   * Installing the module makes the node placeable.
   */
  public function testNodeTypeIsInstalledAndEnabled(): void {
    $nodeType = $this->nodeType();

    $this->assertTrue($nodeType->status(), 'A disabled node type is not offered in the editor.');
    $this->assertSame(
      'flowdrop_interrupt:call_and_wait',
      $nodeType->getExecutorPlugin(),
      'The node type must point at the processor that implements it.',
    );
  }

  /**
   * Its category exists, so the node lands somewhere in the palette.
   */
  public function testCategoryResolves(): void {
    $category = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_category')
      ->load($this->nodeType()->getCategory());

    $this->assertNotNull($category,
      'A node type in a non-existent category is unreachable in the palette.');
  }

  /**
   * The declared parameters match the processor's parameter schema.
   *
   * Internal `__`-prefixed parameters are runtime plumbing, never config, so
   * they are excluded on both sides.
   */
  public function testParametersMatchTheProcessorSchema(): void {
    $schema = (new CallAndWaitNode([], 'call_and_wait', [], ...$this->processorDependencies()))
      ->getParameterSchema();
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
    $schema = (new CallAndWaitNode([], 'call_and_wait', [], ...$this->processorDependencies()))
      ->getOutputSchema();
    // Guarded before access: getOutputSchema() legitimately returns [] for
    // gateway processors, so 'properties' is not a guaranteed offset.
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
   * The url parameter is required — the node cannot run without a target.
   */
  public function testUrlIsRequired(): void {
    $url = $this->nodeType()->getParameter('url');

    $this->assertNotNull($url);
    $this->assertTrue($url['required'] ?? FALSE,
      'A Call and Wait with no target would pause on a call it never made.');
  }

  /**
   * Loads the installed node type.
   */
  private function nodeType(): FlowDropNodeTypeInterface {
    $nodeType = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load('call_and_wait');

    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType,
      'The call_and_wait node type must ship in config/install.');
    return $nodeType;
  }

  /**
   * The processor's constructor dependencies, straight from the container.
   *
   * @return array{\Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface, \Drupal\flowdrop_interrupt\Service\InterruptManagerInterface, \Drupal\Core\Http\ClientFactory}
   *   Positional constructor arguments after the plugin triple.
   */
  private function processorDependencies(): array {
    $messageBus = $this->container->get('flowdrop_interrupt.message_bus');
    $this->assertInstanceOf(InterruptMessageBusInterface::class, $messageBus);
    $interruptManager = $this->container->get('flowdrop_interrupt.manager');
    $this->assertInstanceOf(InterruptManagerInterface::class, $interruptManager);
    $clientFactory = $this->container->get('http_client_factory');
    $this->assertInstanceOf(ClientFactory::class, $clientFactory);
    return [$messageBus, $interruptManager, $clientFactory];
  }

}
