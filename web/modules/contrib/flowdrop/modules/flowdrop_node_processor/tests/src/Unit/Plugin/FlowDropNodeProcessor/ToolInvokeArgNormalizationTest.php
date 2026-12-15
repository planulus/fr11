<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\DTO\Tool\ToolBinding;
use Drupal\flowdrop\DTO\Tool\ToolCollection;
use Drupal\flowdrop\DTO\Tool\ToolResult;
use Drupal\flowdrop\DTO\Tool\ToolResultInterface;
use Drupal\flowdrop\Service\Tool\ToolInvokerInterface;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ToolInvoke;

/**
 * Tests ToolInvoke's argument normalization before a tool call is dispatched.
 *
 * Providers disagree about structured (array/object) arguments — some send a
 * native array, some stringify it as JSON — and LLMs habitually HTML-escape
 * text meant for a page. Both are repaired at this one boundary, ported from
 * the reference fork's `ToolInvoke::coerceArgs()` (JSON coercion) and
 * `CapabilityTool::normalizeArg()`/`decodeEntitiesDeep()` (entity decode).
 *
 * Covers spec-registry: RT-TOOL-8 (argument normalization: JSON-string
 * coercion to the declared schema shape, plus recursive entity decode).
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(ToolInvoke::class)]
final class ToolInvokeArgNormalizationTest extends TestCase {

  /**
   * A tool collection whose one tool records the args it was invoked with.
   *
   * @param array<string, mixed> $recorded
   *   The by-ref bucket the stub invoker writes its recorded args into.
   * @param array<string, mixed>|null $schema
   *   The tool's input schema; defaults to no declared properties.
   */
  private function collectionRecording(array &$recorded, ?array $schema = NULL): ToolCollection {
    $invoker = new class($recorded) implements ToolInvokerInterface {

      /**
       * @param array<string, mixed> $recorded
       *   The by-ref bucket to write the recorded args into.
       *
       * @phpstan-ignore-next-line property.onlyWritten (written here, read by
       *   the caller through the shared by-ref $recorded variable)
       */
      public function __construct(private array &$recorded) {}

      /**
       * {@inheritdoc}
       */
      public function invokeTool(string $nodeId, array $args): ToolResultInterface {
        $this->recorded = $args;
        return ToolResult::success(['result' => 'ok']);
      }

    };
    return new ToolCollection([
      new ToolBinding(
        'do_thing',
        'cap_do_thing',
        'Do a thing',
        $schema ?? ['type' => 'object', 'properties' => []],
        'Do a thing (cap_do_thing)',
        $invoker,
      ),
    ]);
  }

  /**
   * A schema declaring one array and one object parameter.
   */
  private const STRUCTURED_SCHEMA = [
    'type' => 'object',
    'properties' => [
      'ops' => ['type' => 'array'],
      'settings' => ['type' => 'object'],
      'title' => ['type' => 'string'],
    ],
  ];

  /**
   * A JSON-string argument is decoded to the schema-declared array shape.
   */
  public function testJsonStringArgIsDecodedToDeclaredArrayShape(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $node->process(new ParameterBag([
      'tool_calls' => [
        [
          'name' => 'do_thing',
          'args' => ['ops' => '[{"op":"add"},{"op":"remove"}]'],
          'tool_call_id' => 'c1',
        ],
      ],
    ]));

    $this->assertSame([['op' => 'add'], ['op' => 'remove']], $recorded['ops']);
  }

  /**
   * A JSON-string OBJECT argument is decoded to the declared object shape.
   */
  public function testJsonStringArgIsDecodedToDeclaredObjectShape(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => ['settings' => '{"dry_run":true}'], 'tool_call_id' => 'c1'],
      ],
    ]));

    $this->assertSame(['dry_run' => TRUE], $recorded['settings']);
  }

  /**
   * A native array argument with no entities passes through losslessly.
   */
  public function testAlreadyArrayArgIsPassedThroughLosslessly(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $ops = [['op' => 'add'], ['op' => 'remove']];
    $node->process(new ParameterBag([
      'tool_calls' => [['name' => 'do_thing', 'args' => ['ops' => $ops], 'tool_call_id' => 'c1']],
    ]));

    $this->assertSame($ops, $recorded['ops']);
  }

  /**
   * A non-JSON string in a structured-parameter slot is left exactly as sent.
   */
  public function testNonJsonStringArgIsLeftAlone(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => ['ops' => 'please add a section'], 'tool_call_id' => 'c1'],
      ],
    ]));

    $this->assertSame('please add a section', $recorded['ops']);
  }

  /**
   * A parameter declared `string` is never JSON-decoded.
   */
  public function testStringDeclaredParamIsNeverJsonDecoded(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => ['title' => '[1,2]'], 'tool_call_id' => 'c1'],
      ],
    ]));

    $this->assertSame('[1,2]', $recorded['title']);
  }

  /**
   * A JSON object literal is never smuggled into a declared array parameter.
   */
  public function testWrongJsonShapeIsNotSmuggledIn(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => ['ops' => '{"op":"add"}'], 'tool_call_id' => 'c1'],
      ],
    ]));

    $this->assertSame('{"op":"add"}', $recorded['ops']);
  }

  /**
   * A single-encoded HTML entity in a plain string arg is decoded.
   */
  public function testSingleEncodedEntityIsDecoded(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => ['title' => 'Ember &amp; Oak'], 'tool_call_id' => 'c1'],
      ],
    ]));

    $this->assertSame('Ember & Oak', $recorded['title']);
  }

  /**
   * A DOUBLY-encoded HTML entity is fully resolved, not left one level short.
   */
  public function testDoubleEncodedEntityIsFullyDecoded(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => ['title' => 'Ember &amp;amp; Oak'], 'tool_call_id' => 'c1'],
      ],
    ]));

    $this->assertSame('Ember & Oak', $recorded['title']);
  }

  /**
   * Entities inside a JSON-string arg are decoded on the leaf values only.
   */
  public function testEntitiesInsideJsonStringArgAreDecodedOnLeaves(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $node->process(new ParameterBag([
      'tool_calls' => [
        [
          'name' => 'do_thing',
          'args' => ['ops' => '[{"op":"add","label":"Ember &amp; Oak"}]'],
          'tool_call_id' => 'c1',
        ],
      ],
    ]));

    $this->assertSame([['op' => 'add', 'label' => 'Ember & Oak']], $recorded['ops']);
  }

  /**
   * Entities inside an already-array arg are decoded the same way as a string.
   */
  public function testEntitiesInsideAnArrayArgAreDecoded(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $node->process(new ParameterBag([
      'tool_calls' => [
        [
          'name' => 'do_thing',
          'args' => ['ops' => [['op' => 'add', 'label' => 'Ember &amp; Oak']]],
          'tool_call_id' => 'c1',
        ],
      ],
    ]));

    $this->assertSame([['op' => 'add', 'label' => 'Ember & Oak']], $recorded['ops']);
  }

  /**
   * A bare ampersand with no entity pattern passes through untouched.
   */
  public function testBareAmpersandWithNoEntityIsUnchanged(): void {
    $recorded = [];
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', []);
    $node->setTools($this->collectionRecording($recorded, self::STRUCTURED_SCHEMA));

    $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => ['title' => 'see /a?x=1&y=2'], 'tool_call_id' => 'c1'],
      ],
    ]));

    $this->assertSame('see /a?x=1&y=2', $recorded['title']);
  }

}
