<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Service;

use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaResolver;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Pins named-input resolution precedence in WorkflowSchemaResolver.
 *
 * The input_ports manifest is the launch contract; the node-keyed
 * pass-through is an internal convenience for trusted callers. Declared
 * names must therefore win the lookup — a node whose id collides with a
 * declared input name must never hijack the entry as raw initialData.
 *
 * @group flowdrop_workflow
 */
#[CoversClass(WorkflowSchemaResolver::class)]
class WorkflowSchemaResolverTest extends UnitTestCase {

  /**
   * The resolver under test.
   */
  protected WorkflowSchemaResolver $resolver;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->resolver = new WorkflowSchemaResolver(
      $this->createMock(LoggerChannelInterface::class),
    );
  }

  /**
   * Builds a workflow mock with the given manifest entries and node ids.
   *
   * @param list<array{name: string, node_id: string, port: string}> $inputPorts
   *   The input_ports manifest entries.
   * @param list<string> $nodeIds
   *   Ids of the nodes present in the graph.
   */
  protected function mockWorkflow(array $inputPorts, array $nodeIds): WorkflowDefinitionInterface {
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getInputPorts')->willReturn($inputPorts);
    $workflow->method('getNodes')->willReturn(array_map(
      static fn (string $id): array => ['id' => $id],
      $nodeIds,
    ));
    return $workflow;
  }

  /**
   * A declared name resolves onto its target node and port.
   *
   * Covers spec-registry: MAN-11 (name resolves to node_id/port).
   */
  public function testDeclaredNameResolvesToTargetNode(): void {
    $workflow = $this->mockWorkflow(
      [['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message']],
      ['chat_input.1'],
    );

    $this->assertSame(
      ['chat_input.1' => ['message' => 'hello']],
      $this->resolver->resolveInputs($workflow, ['message' => 'hello']),
    );
  }

  /**
   * A declared name that collides with a node id is NOT hijacked.
   *
   * Regression spec: the pass-through used to run before the manifest
   * lookup, so a declared input named like a node id — with an array
   * value — was treated as raw node-keyed initialData for that node
   * instead of being delivered to the manifest entry's target port.
   *
   * Covers spec-registry: MAN-10 (declared name wins).
   */
  public function testDeclaredNameWinsOverNodeIdPassThrough(): void {
    $workflow = $this->mockWorkflow(
      [['name' => 'shadow', 'node_id' => 'target.1', 'port' => 'payload']],
      // A node literally named after the declared input.
      ['shadow', 'target.1'],
    );

    $this->assertSame(
      ['target.1' => ['payload' => ['k' => 'v']]],
      $this->resolver->resolveInputs($workflow, ['shadow' => ['k' => 'v']]),
      'The manifest entry must win: the array value belongs to target.1/payload, not to node "shadow".',
    );
  }

  /**
   * Undeclared node-keyed entries still pass through unchanged.
   *
   * Covers spec-registry: MAN-12 (internal node-keyed pass-through).
   */
  public function testUndeclaredNodeKeyedEntryPassesThrough(): void {
    $workflow = $this->mockWorkflow(
      [['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message']],
      ['chat_input.1', 'other.1'],
    );

    $this->assertSame(
      [
        'other.1' => ['port_a' => 1],
        'chat_input.1' => ['message' => 'hello'],
      ],
      $this->resolver->resolveInputs($workflow, [
        'other.1' => ['port_a' => 1],
        'message' => 'hello',
      ]),
    );
  }

  /**
   * Lenient mode drops unknown names — but leaves a warning trace.
   *
   * The session path resolves caller-supplied inputs leniently; a typoed
   * name there must not vanish without any signal.
   *
   * Covers spec-registry: MAN-13 (lenient drops with warning).
   */
  public function testUnknownNameIsDroppedWithWarningInLenientMode(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())
      ->method('warning')
      ->with(
        $this->stringContains('not a declared input name'),
        $this->callback(static fn (array $context): bool => ($context['@name'] ?? NULL) === 'nmae'),
      );
    $resolver = new WorkflowSchemaResolver($logger);

    $workflow = $this->mockWorkflow(
      [['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message']],
      ['chat_input.1'],
    );

    $this->assertSame(
      [],
      $resolver->resolveInputs($workflow, ['nmae' => 'typo']),
    );
  }

  /**
   * Strict mode throws on an unknown name instead of dropping it.
   *
   * Covers spec-registry: MAN-13 (strict throws on unknown keys).
   */
  public function testUnknownNameThrowsInStrictMode(): void {
    $workflow = $this->mockWorkflow(
      [['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message']],
      ['chat_input.1'],
    );

    $this->expectException(\InvalidArgumentException::class);
    // The message names both the offending key and the workflow it was
    // refused by — a strict caller is usually a machine, so the trace has to
    // be self-contained.
    $this->expectExceptionMessageMatches('/Unknown input "nmae" for workflow wf_test/');

    $this->resolver->resolveInputs($workflow, ['nmae' => 'typo'], strict: TRUE);
  }

  /**
   * Strict mode still admits the node-keyed pass-through.
   *
   * Strict polices *unresolvable* keys, not the internal pass-through
   * contract — a node-keyed entry is a resolvable input.
   *
   * Covers spec-registry: MAN-12 (pass-through survives strict).
   */
  public function testStrictModeAdmitsNodeKeyedPassThrough(): void {
    $workflow = $this->mockWorkflow(
      [['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message']],
      ['chat_input.1', 'other.1'],
    );

    $this->assertSame(
      ['other.1' => ['port_a' => 1]],
      $this->resolver->resolveInputs($workflow, ['other.1' => ['port_a' => 1]], strict: TRUE),
    );
  }

  /**
   * A declared entry whose target node is gone drops even in strict mode.
   *
   * Strict mode polices the *caller*: an input name the workflow does not
   * declare is a caller error and throws. A declared entry that no longer
   * resolves is an *author* error in the stored manifest, and strictness must
   * not turn it into a launch-time exception — it drops with a warning so the
   * rest of the call still resolves.
   *
   * Covers spec-registry: MAN-14 (bad manifest entry drops in strict mode)
   */
  public function testMalformedManifestEntryDropsWithWarningInStrictMode(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())
      ->method('warning')
      ->with(
        $this->stringContains('node @node missing'),
        $this->callback(static fn (array $context): bool => ($context['@name'] ?? NULL) === 'message'),
      );
    $resolver = new WorkflowSchemaResolver($logger);

    $workflow = $this->mockWorkflow(
      [['name' => 'message', 'node_id' => 'deleted.1', 'port' => 'message']],
      ['chat_input.1'],
    );

    $this->assertSame(
      [],
      $resolver->resolveInputs($workflow, ['message' => 'hello'], strict: TRUE),
    );
  }

  /**
   * A declared entry with an empty node_id or port drops the same way.
   *
   * Covers spec-registry: MAN-14 (empty endpoint fields drop, not throw)
   */
  public function testEmptyManifestEndpointDropsInStrictMode(): void {
    $workflow = $this->mockWorkflow(
      [
        ['name' => 'a', 'node_id' => '', 'port' => 'message'],
        ['name' => 'b', 'node_id' => 'chat_input.1', 'port' => ''],
      ],
      ['chat_input.1'],
    );

    $this->assertSame(
      [],
      $this->resolver->resolveInputs($workflow, ['a' => 1, 'b' => 2], strict: TRUE),
    );
  }

  /**
   * A declared output reads the value straight out of the node's results.
   *
   * Covers spec-registry: MAN-17 (outputs[name] = results[node_id][port])
   */
  public function testDeclaredOutputReadsNodeResult(): void {
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getOutputPorts')->willReturn([
      ['name' => 'answer', 'node_id' => 'llm.1', 'port' => 'text'],
    ]);

    $this->assertSame(
      ['answer' => 'hi there'],
      $this->resolver->extractOutputs($workflow, [
        'llm.1' => ['text' => 'hi there', 'tokens' => 12],
      ]),
    );
  }

  /**
   * A NULL value still counts as produced — presence, not truthiness, decides.
   *
   * Covers spec-registry: MAN-17 (array_key_exists, not isset)
   */
  public function testDeclaredOutputKeepsNullValue(): void {
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getOutputPorts')->willReturn([
      ['name' => 'answer', 'node_id' => 'llm.1', 'port' => 'text'],
    ]);

    $this->assertSame(
      ['answer' => NULL],
      $this->resolver->extractOutputs($workflow, ['llm.1' => ['text' => NULL]]),
    );
  }

  /**
   * A port that produced nothing is dropped from the outputs, with a warning.
   *
   * Covers spec-registry: MAN-17 (produced-nothing dropped with warning)
   */
  public function testUnproducedOutputIsDroppedWithWarning(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->exactly(2))
      ->method('warning')
      ->with($this->stringContains('produced no value'), $this->anything());
    $resolver = new WorkflowSchemaResolver($logger);

    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getOutputPorts')->willReturn([
      // The node ran but the port is absent from its results — this is what
      // a stripped unexposed output looks like from here.
      ['name' => 'hidden', 'node_id' => 'llm.1', 'port' => 'debug'],
      // The node never ran at all.
      ['name' => 'skipped', 'node_id' => 'branch.1', 'port' => 'text'],
      ['name' => 'answer', 'node_id' => 'llm.1', 'port' => 'text'],
    ]);

    $this->assertSame(
      ['answer' => 'hi'],
      $resolver->extractOutputs($workflow, ['llm.1' => ['text' => 'hi']]),
    );
  }

  /**
   * Structurally malformed output entries are skipped without a warning.
   *
   * Covers spec-registry: MAN-17 (malformed output entry skipped)
   */
  public function testMalformedOutputEntryIsSkipped(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->never())->method('warning');
    $resolver = new WorkflowSchemaResolver($logger);

    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getOutputPorts')->willReturn([
      ['name' => '', 'node_id' => 'llm.1', 'port' => 'text'],
      ['name' => 'x', 'node_id' => '', 'port' => 'text'],
      ['name' => 'y', 'node_id' => 'llm.1', 'port' => ''],
    ]);

    $this->assertSame([], $resolver->extractOutputs($workflow, ['llm.1' => ['text' => 'hi']]));
  }

}
