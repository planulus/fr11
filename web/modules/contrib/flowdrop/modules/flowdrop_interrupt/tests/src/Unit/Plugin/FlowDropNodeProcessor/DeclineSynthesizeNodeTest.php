<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_interrupt\Plugin\FlowDropNodeProcessor\DeclineSynthesizeNode;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the pure transform that records a user's tool refusal.
 *
 * The contract under test is topology-critical: a declined tool call must
 * still produce a paired tool-role result (or the provider rejects the whole
 * buffer). A unit test on purpose: the node touches no storage and no
 * container.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[CoversClass(DeclineSynthesizeNode::class)]
class DeclineSynthesizeNodeTest extends UnitTestCase {

  /**
   * The node under test.
   */
  private function node(): DeclineSynthesizeNode {
    return new DeclineSynthesizeNode([], 'decline_synthesize', []);
  }

  /**
   * Runs the node against a tool_calls value.
   *
   * @param mixed $toolCalls
   *   The tool_calls input.
   * @param array<string, mixed> $overrides
   *   Additional parameter overrides.
   *
   * @return array<string, mixed>
   *   The node output.
   */
  private function synthesize(mixed $toolCalls, array $overrides = []): array {
    return $this->node()->process(new ParameterBag($overrides + ['tool_calls' => $toolCalls]));
  }

  /**
   * Extracts and type-narrows the `messages` output.
   *
   * @param array<string, mixed> $result
   *   The node output.
   *
   * @return array<int, array<string, mixed>>
   *   The synthesized messages.
   */
  private function messages(array $result): array {
    $messages = $result['messages'];
    $this->assertIsArray($messages);
    foreach ($messages as $message) {
      $this->assertIsArray($message);
    }
    /** @var array<int, array<string, mixed>> $messages */
    return $messages;
  }

  /**
   * An empty decline synthesizes nothing and says so.
   */
  public function testEmptyListSynthesizesNothing(): void {
    $result = $this->synthesize([]);
    $this->assertSame([], $result['messages']);
    $this->assertFalse($result['synthesized_any']);
  }

  /**
   * A call without a usable tool_call_id cannot be paired, so it is skipped.
   */
  public function testCallsWithoutIdAreSkipped(): void {
    $result = $this->synthesize([
      ['name' => 'preview_page'],
      ['name' => 'list_pages', 'tool_call_id' => ''],
      'not-an-array',
    ]);
    $this->assertSame([], $result['messages']);
    $this->assertFalse($result['synthesized_any']);
  }

  /**
   * The default wording is filled in for every paired call, name or not.
   */
  public function testDefaultWordingAndShape(): void {
    $result = $this->synthesize([
      ['tool_call_id' => 'call_1', 'name' => 'preview_page'],
      ['tool_call_id' => 'call_2'],
    ]);

    $this->assertSame([
      [
        'role' => 'tool',
        'content' => 'Not executed: the user declined the approval for preview_page. Do not retry; acknowledge the refusal.',
        'tool_call_id' => 'call_1',
      ],
      [
        'role' => 'tool',
        'content' => 'Not executed: the user declined the approval for the tool. Do not retry; acknowledge the refusal.',
        'tool_call_id' => 'call_2',
      ],
    ], $result['messages']);
    $this->assertTrue($result['synthesized_any']);
  }

  /**
   * Skipped entries do not cost the paired ones their synthesis.
   */
  public function testMixedListSynthesizesOnlyPairedCalls(): void {
    $result = $this->synthesize([
      ['name' => 'orphan'],
      ['tool_call_id' => 'call_9', 'name' => 'generate_image'],
    ]);
    $messages = $this->messages($result);
    $this->assertCount(1, $messages);
    $this->assertSame('call_9', $messages[0]['tool_call_id']);
    $this->assertTrue($result['synthesized_any']);
  }

  /**
   * The decline message is a configurable template, not a hardcoded string.
   */
  public function testDeclineMessageIsConfigurable(): void {
    $result = $this->synthesize(
      [['tool_call_id' => 'call_1', 'name' => 'send_email']],
      ['decline_message' => 'Refused by the user: {name} was not called.'],
    );
    $messages = $this->messages($result);

    $this->assertSame(
      'Refused by the user: send_email was not called.',
      $messages[0]['content'],
    );
  }

}
