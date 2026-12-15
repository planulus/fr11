<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Kernel;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop_ai_provider\Cost\NullCostCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the token usage and the run tags of the Chat and Simple Chat nodes.
 */
#[Group('flowdrop_ai_provider')]
#[RunTestsInSeparateProcesses]
final class ChatUsageTest extends FlowDropAiProviderKernelTestBase {

  /**
   * The message the mock request ChatWithTokenUsage.yml matches.
   */
  private const USAGE_MESSAGE = 'flowdrop-ai-provider-token-usage-test';

  /**
   * Provides the node processor plugins that output usage.
   *
   * @return array<string, array{string}>
   *   The plugin ID, keyed by a label.
   */
  public static function pluginProvider(): array {
    return [
      'chat' => ['flowdrop_ai_provider:chat'],
      'simple chat' => ['flowdrop_ai_provider:simple_chat'],
    ];
  }

  /**
   * Tests that the node outputs the usage the provider reports.
   */
  #[DataProvider('pluginProvider')]
  public function testUsage(string $plugin_id): void {
    $this->assertInstanceOf(NullCostCalculator::class, $this->container->get('flowdrop_ai_provider.cost_calculator'));

    $output = $this->runChatNode(self::USAGE_MESSAGE, NULL, $plugin_id);

    // The mock request matched, so the usage is the one it reports.
    $this->assertSame('Answer with token usage.', $output['response']);
    $this->assertSame([
      'input' => 1840,
      'output' => 312,
      'total' => 2152,
      'reasoning' => NULL,
      'cached' => 1200,
      'cache_write' => NULL,
    ], $output['usage']);
    $this->assertArrayNotHasKey('cost', $output['usage'], 'The null cost calculator prices nothing.');
    $this->assertSame(2152, $output['tokens_used']);
  }

  /**
   * Tests that the provider call of the node carries the run tags.
   */
  #[DataProvider('pluginProvider')]
  public function testRunTags(string $plugin_id): void {
    $tags = [];
    $this->container->get('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      static function (PreGenerateResponseEvent $event) use (&$tags): void {
        $tags[] = $event->getTags();
      },
    );

    $this->runChatNode(self::USAGE_MESSAGE, new ExecutionContextDTO(
      initialData: [],
      workflowId: 'usage_test_workflow',
      pipelineId: '7',
      executionId: 'exec_1795000000_6a1b2c3d4e5f6',
      nodeId: 'chat.1',
    ), $plugin_id);

    $this->assertCount(1, $tags, 'The node makes one provider call.');
    $flowdrop_tags = array_values(array_filter(
      $tags[0],
      static fn (string $tag): bool => str_starts_with($tag, 'flowdrop'),
    ));
    $this->assertSame([
      'flowdrop',
      'flowdrop_workflow:usage_test_workflow',
      'flowdrop_execution:exec_1795000000_6a1b2c3d4e5f6',
      'flowdrop_node:chat.1',
    ], $flowdrop_tags);
  }

  /**
   * Tests that the node works without AI Metering and has no cost.
   */
  #[DataProvider('pluginProvider')]
  public function testWithoutAiMetering(string $plugin_id): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('ai_metering'));
    $this->assertFalse($this->container->get('module_handler')->moduleExists('flowdrop_ai_provider_metering'));

    $output = $this->runChatNode(self::USAGE_MESSAGE, new ExecutionContextDTO(
      initialData: [],
      workflowId: 'usage_test_workflow',
      pipelineId: '7',
      executionId: 'exec_1795000000_6a1b2c3d4e5f6',
      nodeId: 'chat.1',
    ), $plugin_id);

    // The node still runs and reports the usage; only the cost is missing.
    $this->assertSame('Answer with token usage.', $output['response']);
    $this->assertSame(1840, $output['usage']['input']);
    $this->assertSame(312, $output['usage']['output']);
    $this->assertSame(2152, $output['usage']['total']);
    $this->assertSame(1200, $output['usage']['cached']);
    $this->assertArrayNotHasKey('cost', $output['usage']);
  }

  /**
   * Tests the node output when the provider reports no usage.
   */
  #[DataProvider('pluginProvider')]
  public function testUsageNotReported(string $plugin_id): void {
    $output = $this->runChatNode('A message that no mock request matches.', NULL, $plugin_id);

    // EchoAI echoed the message, and its echo reports no usage.
    $this->assertStringStartsWith('Hello world! Input: A message that no mock request matches.', $output['response']);
    $this->assertSame([
      'input' => NULL,
      'output' => NULL,
      'total' => NULL,
      'reasoning' => NULL,
      'cached' => NULL,
      'cache_write' => NULL,
    ], $output['usage']);
    $this->assertSame(0, $output['tokens_used']);
  }

}
