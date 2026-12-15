<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_interrupt\Plugin\FlowDropNodeProcessor\DeclineSynthesizeNode;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Decline Synthesize node is placeable and matches its processor.
 *
 * Also exercises the node end to end through the container.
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
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
class DeclineSynthesizeNodeTypeTest extends KernelTestBase {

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
      'flowdrop_interrupt:decline_synthesize',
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
   */
  public function testParametersMatchTheProcessorSchema(): void {
    $schema = $this->node()->getParameterSchema();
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
    $schema = $this->node()->getOutputSchema();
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
   * Declined calls carrying an id each synthesize a paired refusal.
   */
  public function testDeclinedCallsWithIdsSynthesizeMessages(): void {
    $output = $this->node()->process($this->params([
      'tool_calls' => [
        ['tool_call_id' => 'call_1', 'name' => 'preview_page'],
        ['tool_call_id' => 'call_2', 'name' => 'publish_page'],
      ],
    ]));

    $this->assertTrue($output['synthesized_any']);
    $messages = $this->messages($output);
    $this->assertCount(2, $messages);
    foreach ($messages as $message) {
      $this->assertSame('tool', $message['role']);
      $content = $message['content'];
      $this->assertIsString($content);
      $this->assertStringContainsString('declined', $content);
    }
    $this->assertSame('call_1', $messages[0]['tool_call_id']);
    $this->assertSame('call_2', $messages[1]['tool_call_id']);
  }

  /**
   * Empty or id-less declines are skipped and nothing is synthesized.
   */
  public function testEmptyOrIdLessDeclinesAreSkipped(): void {
    $output = $this->node()->process($this->params([
      'tool_calls' => [
        ['name' => 'preview_page'],
        ['name' => 'list_pages', 'tool_call_id' => ''],
      ],
    ]));

    $this->assertSame([], $output['messages']);
    $this->assertFalse($output['synthesized_any']);
  }

  /**
   * Nothing declined at all leaves synthesized_any false.
   */
  public function testNothingDeclinedLeavesSynthesizedAnyFalse(): void {
    $output = $this->node()->process($this->params(['tool_calls' => []]));

    $this->assertSame([], $output['messages']);
    $this->assertFalse($output['synthesized_any']);
  }

  /**
   * Loads the installed node type.
   */
  private function nodeType(): FlowDropNodeTypeInterface {
    $nodeType = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load('decline_synthesize');

    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType,
      'The decline_synthesize node type must ship in config/install.');
    return $nodeType;
  }

  /**
   * Builds the node through the container, as the runtime would.
   */
  private function node(): DeclineSynthesizeNode {
    $node = DeclineSynthesizeNode::create($this->container, [], 'decline_synthesize', []);
    $this->assertInstanceOf(DeclineSynthesizeNode::class, $node);
    return $node;
  }

  /**
   * Builds a parameter bag.
   *
   * @param array<string, mixed> $values
   *   The parameter values.
   */
  private function params(array $values): ParameterBag {
    return new ParameterBag($values);
  }

  /**
   * Extracts and type-narrows the `messages` output.
   *
   * @param array<string, mixed> $output
   *   The node output.
   *
   * @return array<int, array<string, mixed>>
   *   The synthesized messages.
   */
  private function messages(array $output): array {
    $messages = $output['messages'];
    $this->assertIsArray($messages);
    foreach ($messages as $message) {
      $this->assertIsArray($message);
    }
    /** @var array<int, array<string, mixed>> $messages */
    return $messages;
  }

}
