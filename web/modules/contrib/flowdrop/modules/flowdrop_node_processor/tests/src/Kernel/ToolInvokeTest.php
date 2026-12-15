<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\DTO\Tool\ToolBinding;
use Drupal\flowdrop\DTO\Tool\ToolCollection;
use Drupal\flowdrop\DTO\Tool\ToolResult;
use Drupal\flowdrop\DTO\Tool\ToolResultInterface;
use Drupal\flowdrop\Service\Tool\ToolInvokerInterface;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ToolInvoke;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the ToolInvoke node — runs a batch of tool calls via the tool runtime.
 *
 * No real graph: a stub ToolInvokerInterface stands in for FlowDrop's
 * ScopedToolInvoker (whose authorize/validate/execute path is FlowDrop's own,
 * unit-tested code). We assert the node's contract — it resolves each call by
 * name against the wired tools, invokes it with the call's args, and emits a
 * tool-role message per call (paired by tool_call_id) — and that an
 * unknown/unwired tool is a recoverable error, not a throw.
 *
 * @group flowdrop_node_processor
 */
#[RunTestsInSeparateProcesses]
#[Group('flowdrop_node_processor')]
#[CoversClass(ToolInvoke::class)]
final class ToolInvokeTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop', 'flowdrop_node_processor'];

  /**
   * A tool collection whose one tool echoes the args it was invoked with.
   *
   * The stub result shape ({ok, result}) mirrors a node result whose data
   * carries a `result` key; the recorded args let us assert the ToolInvoke
   * node forwarded them.
   *
   * @param array<string, mixed> $recorded
   *   The by-ref bucket the stub invoker writes its recorded call into.
   */
  private function collectionRecording(array &$recorded): ToolCollection {
    $invoker = new class($recorded) implements ToolInvokerInterface {

      /**
       * @param array<string, mixed> $recorded
       *   The by-ref bucket to write the recorded call into.
       *
       * @phpstan-ignore-next-line property.onlyWritten (written here, read
       *   by the caller through the shared by-ref $recorded variable)
       */
      public function __construct(private array &$recorded) {}

      /**
       * {@inheritdoc}
       */
      public function invokeTool(string $nodeId, array $args): ToolResultInterface {
        $this->recorded = ['nodeId' => $nodeId, 'args' => $args];
        return ToolResult::success(['ok' => TRUE, 'result' => 'Created node 5 (draft).']);
      }

    };
    $binding = new ToolBinding(
      'create_content',
      'cap_create',
      'Create a node',
      ['type' => 'object', 'properties' => []],
      'Create content (cap_create)',
      $invoker,
    );
    return new ToolCollection([$binding]);
  }

  /**
   * A wired tool is invoked and its result is paired back by call id.
   *
   * A wired tool is invoked with the call's args and its result becomes a
   * tool-role message paired to the call id.
   */
  public function testInvokesWiredToolAndPairsResult(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded));

    $result = $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'create_content', 'args' => ['title' => 'Hello'], 'tool_call_id' => 'c1'],
      ],
    ]));

    // Forwarded the args to the wired node.
    $this->assertSame('cap_create', $recorded['nodeId']);
    $this->assertSame(['title' => 'Hello'], $recorded['args']);

    // Emitted one tool-role message, paired by id, carrying the result string.
    $this->assertTrue($result['ok']);
    $toolMessages = $this->assertArrayPathList($result, 'tool_messages');
    $this->assertCount(1, $toolMessages);
    $message = $toolMessages[0];
    $this->assertSame('tool', $message['role']);
    $this->assertSame('c1', $message['tool_call_id']);
    $this->assertSame('Created node 5 (draft).', $message['content']);
  }

  /**
   * An unknown tool in a batch is a recoverable error, not a throw.
   *
   * A batch of calls runs each in order; one unknown tool flips `ok` to FALSE
   * while the known calls still resolve.
   */
  public function testBatchWithUnknownToolIsRecoverable(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded));

    $result = $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'create_content', 'args' => [], 'tool_call_id' => 'c1'],
        ['name' => 'launch_rocket', 'args' => [], 'tool_call_id' => 'c9'],
      ],
    ]));

    // One unknown call in the batch is a recoverable error, not a throw.
    $this->assertFalse($result['ok']);
    $toolMessages = $this->assertArrayPathList($result, 'tool_messages');
    $this->assertCount(2, $toolMessages);
    $this->assertSame('c1', $toolMessages[0]['tool_call_id']);
    $this->assertSame('c9', $toolMessages[1]['tool_call_id']);
    $content = $toolMessages[1]['content'];
    $this->assertIsString($content);
    $this->assertStringContainsString('not an available tool', $content);
  }

  /**
   * A tool collection whose one tool's result carries an artifact.
   *
   * The stub result implements {@see ToolResultWithArtifactsInterface}
   * directly (rather than going through ScopedToolInvoker, which is
   * FlowDrop's own tested code) — ToolInvoke's contract under test is that
   * it surfaces whatever artifacts the invoked binding's result carries.
   */
  private function collectionWithArtifact(): ToolCollection {
    $invoker = new class implements ToolInvokerInterface {

      /**
       * {@inheritdoc}
       */
      public function invokeTool(string $nodeId, array $args): ToolResultInterface {
        return ToolResult::success(['result' => 'Created node 5 (draft).'])
          ->withArtifact('link', ['url' => 'https://example.com/node/5']);
      }

    };
    $binding = new ToolBinding(
      'create_content',
      'cap_create',
      'Create a node',
      ['type' => 'object', 'properties' => []],
      'Create content (cap_create)',
      $invoker,
    );
    return new ToolCollection([$binding]);
  }

  /**
   * Artifacts surface on the dedicated port, excluded from the prose.
   *
   * They land on `tool_artifacts`, paired by tool_call_id, and never leak
   * into the prose `tool_messages`/`tool_results` content.
   *
   * Covers spec-registry: RT-TOOL-3 (artifact port, prose untouched).
   */
  public function testArtifactsSurfaceOnDedicatedPortExcludedFromProse(): void {
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionWithArtifact());

    $result = $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'create_content', 'args' => [], 'tool_call_id' => 'c1'],
      ],
    ]));

    $this->assertTrue($result['ok']);

    // The artifact rides the dedicated port, paired to the call id.
    $artifacts = $this->assertArrayPathList($result, 'tool_artifacts');
    $this->assertCount(1, $artifacts);
    $this->assertSame('link', $artifacts[0]['type']);
    $this->assertSame(['url' => 'https://example.com/node/5'], $artifacts[0]['payload']);
    $this->assertSame('c1', $artifacts[0]['tool_call_id']);

    // The prose content is only the `result` string — the artifact payload
    // never gets json_encoded into what the model reads back.
    $toolMessages = $this->assertArrayPathList($result, 'tool_messages');
    $messageContent = $toolMessages[0]['content'];
    $this->assertIsString($messageContent);
    $this->assertSame('Created node 5 (draft).', $messageContent);
    $this->assertStringNotContainsString('example.com', $messageContent);
    $toolResults = $this->assertArrayPathList($result, 'tool_results');
    $resultContent = $toolResults[0]['content'];
    $this->assertIsString($resultContent);
    $this->assertStringNotContainsString('example.com', $resultContent);
  }

  /**
   * No tool call produces an artifact: the port is present but empty.
   */
  public function testNoArtifactsMeansEmptyPort(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded));

    $result = $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'create_content', 'args' => [], 'tool_call_id' => 'c1'],
      ],
    ]));

    $this->assertSame([], $result['tool_artifacts']);
  }

  /**
   * A tool collection whose one tool answers with fixed result data.
   *
   * @param array<string, mixed> $data
   *   The data the stub tool's ToolResult carries.
   */
  private function collectionAnswering(array $data): ToolCollection {
    $invoker = new class($data) implements ToolInvokerInterface {

      /**
       * @param array<string, mixed> $data
       *   The result data to answer with.
       */
      public function __construct(private readonly array $data) {}

      /**
       * {@inheritdoc}
       */
      public function invokeTool(string $nodeId, array $args): ToolResultInterface {
        return ToolResult::success($this->data);
      }

    };
    $binding = new ToolBinding(
      'convert',
      'cap_convert',
      'Convert a page',
      ['type' => 'object', 'properties' => []],
      'Convert (cap_convert)',
      $invoker,
    );
    return new ToolCollection([$binding]);
  }

  /**
   * Invokes the `convert` tool once and returns the content the model reads.
   *
   * @param array<string, mixed> $data
   *   The data the stub tool answers with.
   */
  private function contentFor(array $data): string {
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionAnswering($data));
    $result = $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'convert', 'args' => [], 'tool_call_id' => 'c1'],
      ],
    ]));
    $toolMessages = $this->assertArrayPathList($result, 'tool_messages');
    $this->assertIsString($toolMessages[0]['content']);
    return $toolMessages[0]['content'];
  }

  /**
   * A result-less tool with one text answer speaks plain text, not JSON.
   *
   * A sub-workflow tool such as "URL to Markdown" answers with its leaf node's
   * whole output — `{markdown, success, trigger, error}`. The model must read
   * the markdown itself, not a JSON string literal with `\n` and `\/` in it:
   * a model has been observed copying the escaped literal back as its final
   * answer.
   */
  public function testSingleTextAnswerIsPlainText(): void {
    $markdown = "# Title\n\nA [link](/a/b) and a glyph ████.";
    $content = $this->contentFor([
      'markdown' => $markdown,
      'success' => TRUE,
      'trigger' => TRUE,
      'error' => NULL,
    ]);
    $this->assertSame($markdown, $content);
  }

  /**
   * Two substantive values stay JSON, encoded without `\/` or `\uXXXX`.
   */
  public function testSeveralAnswersStayJsonUnescaped(): void {
    $content = $this->contentFor([
      'body' => '<p>a/b ████</p>',
      'status_code' => 200,
      'success' => TRUE,
    ]);
    $this->assertSame('{"body":"<p>a/b ████</p>","status_code":200,"success":true}', $content);
  }

  /**
   * A non-string single value is not a text answer and stays JSON.
   */
  public function testSingleNonStringAnswerStaysJson(): void {
    $this->assertSame('{"count":5,"success":true}', $this->contentFor(['count' => 5, 'success' => TRUE]));
    $this->assertSame('{"items":["a","b"]}', $this->contentFor(['items' => ['a', 'b']]));
  }

}
