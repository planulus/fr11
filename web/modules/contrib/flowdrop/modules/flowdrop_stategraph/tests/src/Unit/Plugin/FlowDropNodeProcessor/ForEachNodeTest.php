<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_stategraph\Plugin\FlowDropNodeProcessor\ForEachNode;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the ForEachNode processor.
 *
 * Covers spec-registry: SG-4 (ForEach iterator init, advance, completion).
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[CoversClass(ForEachNode::class)]
class ForEachNodeTest extends UnitTestCase {
  use ProphecyTrait;

  /**
   * The ForEachNode processor under test.
   *
   * @var \Drupal\flowdrop_stategraph\Plugin\FlowDropNodeProcessor\ForEachNode
   */
  private ForEachNode $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->node = new ForEachNode([], 'foreach', ['id' => 'foreach']);
  }

  /**
   * Tests process().
   */
  public function testInitializeEmptyArray(): void {
    $params = $this->createParams(['items' => []]);

    $output = $this->node->process($params->reveal());

    $this->assertFalse($output['loop_active']);
    $this->assertNull($output['current_item']);
    $this->assertEquals(0, $output['total_count']);
    $this->assertEquals([], $output['collected_results']);
    $this->assertNull($this->stateUpdateIterator($output));
  }

  /**
   * Tests process().
   */
  public function testInitializeSingleItem(): void {
    $params = $this->createParams(['items' => ['only']]);

    $output = $this->node->process($params->reveal());

    $this->assertTrue($output['loop_active']);
    $this->assertEquals('only', $output['current_item']);
    $this->assertEquals(0, $output['current_index']);
    $this->assertTrue($output['is_first']);
    $this->assertTrue($output['is_last']);
    $this->assertFalse($output['has_more']);
    $this->assertEquals(1, $output['total_count']);
  }

  /**
   * Tests process().
   */
  public function testInitializeMultipleItems(): void {
    $params = $this->createParams(['items' => ['a', 'b', 'c']]);

    $output = $this->node->process($params->reveal());

    $this->assertTrue($output['loop_active']);
    $this->assertEquals('a', $output['current_item']);
    $this->assertEquals(0, $output['current_index']);
    $this->assertTrue($output['is_first']);
    $this->assertFalse($output['is_last']);
    $this->assertTrue($output['has_more']);
    $this->assertEquals(3, $output['total_count']);
    $this->assertNotNull($this->stateUpdateIterator($output));
  }

  /**
   * Tests process().
   */
  public function testInitializeNonArrayWrapped(): void {
    $params = $this->createParams(['items' => 'scalar_value']);

    $output = $this->node->process($params->reveal());

    $this->assertTrue($output['loop_active']);
    $this->assertEquals('scalar_value', $output['current_item']);
    $this->assertEquals(1, $output['total_count']);
    $this->assertTrue($output['is_first']);
    $this->assertTrue($output['is_last']);
  }

  /**
   * Tests process().
   */
  public function testContinueAdvanceToNextItem(): void {
    // First initialize to get iterator state.
    $initParams = $this->createParams(['items' => ['a', 'b', 'c']]);
    $initOutput = $this->node->process($initParams->reveal());

    // Continue with iterator state.
    $continueParams = $this->createParams([
      '__iterator__' => $this->stateUpdateIterator($initOutput),
      'item_result' => 'result_a',
    ]);

    $output = $this->node->process($continueParams->reveal());

    $this->assertTrue($output['loop_active']);
    $this->assertEquals('b', $output['current_item']);
    $this->assertEquals(1, $output['current_index']);
    $this->assertFalse($output['is_first']);
    $this->assertFalse($output['is_last']);
    $this->assertTrue($output['has_more']);
  }

  /**
   * Tests process().
   */
  public function testContinueLastItemCompletesLoop(): void {
    // Initialize with 2 items.
    $initParams = $this->createParams(['items' => ['a', 'b']]);
    $initOutput = $this->node->process($initParams->reveal());

    // Advance to b (second item).
    $step1Params = $this->createParams([
      '__iterator__' => $this->stateUpdateIterator($initOutput),
      'item_result' => 'result_a',
    ]);
    $step1Output = $this->node->process($step1Params->reveal());

    // Now advance past b - this should complete the loop.
    $step2Params = $this->createParams([
      '__iterator__' => $this->stateUpdateIterator($step1Output),
      'item_result' => 'result_b',
    ]);
    $output = $this->node->process($step2Params->reveal());

    $this->assertFalse($output['loop_active']);
    $this->assertFalse($output['has_more']);
    $this->assertNull($output['current_item']);
    $this->assertEquals(['result_a', 'result_b'], $output['collected_results']);
    $this->assertNull($this->stateUpdateIterator($output));
  }

  /**
   * Tests process().
   *
   * Covers spec-registry: SG-5 (loop_back doubles as item_result).
   */
  public function testLoopBackPortUsedAsItemResult(): void {
    $initParams = $this->createParams(['items' => ['a', 'b']]);
    $initOutput = $this->node->process($initParams->reveal());

    // Use loop_back instead of item_result.
    $params = $this->createParams([
      '__iterator__' => $this->stateUpdateIterator($initOutput),
      'loop_back' => 'loopback_result',
    ]);

    $output = $this->node->process($params->reveal());

    // Should advance and collect the loopback result.
    $this->assertEquals('b', $output['current_item']);
  }

  /**
   * Tests process().
   */
  public function testStateUpdateContainsIteratorArray(): void {
    $params = $this->createParams(['items' => ['x', 'y']]);

    $output = $this->node->process($params->reveal());

    $iterator = $this->stateUpdateIterator($output);
    $this->assertIsArray($iterator);
    $this->assertArrayHasKey('items', $iterator);
    $this->assertArrayHasKey('currentIndex', $iterator);
  }

  /**
   * Tests process().
   */
  public function testInitializeNullItems(): void {
    $params = $this->createParams(['items' => NULL]);

    $output = $this->node->process($params->reveal());

    $this->assertFalse($output['loop_active']);
    $this->assertEquals(0, $output['total_count']);
  }

  /**
   * Creates a mock ParameterBagInterface with the given data.
   *
   * @param array<string, mixed> $data
   *   The parameter values keyed by name.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\DTO\ParameterBagInterface>
   *   The mock parameter bag.
   */
  private function createParams(array $data) {
    $params = $this->prophesize(ParameterBagInterface::class);
    $params->get('items')->willReturn($data['items'] ?? NULL);
    $params->get('__iterator__')->willReturn($data['__iterator__'] ?? NULL);
    $params->get('item_result')->willReturn($data['item_result'] ?? NULL);
    $params->get('loop_back')->willReturn($data['loop_back'] ?? NULL);
    return $params;
  }

  /**
   * Reads the iterator payload out of a process() output's state_update.
   *
   * Asserts the state_update channel is the array the processor documents,
   * narrowing the offset chain for PHPStan and the test alike.
   *
   * @param array<string, mixed> $output
   *   The processor output.
   *
   * @return mixed
   *   The iterator payload (array or NULL).
   */
  private function stateUpdateIterator(array $output): mixed {
    $stateUpdate = $output['state_update'] ?? NULL;
    $this->assertIsArray($stateUpdate);
    return $stateUpdate['iterator'] ?? NULL;
  }

}
