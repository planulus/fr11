<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\flowdrop\Constants\EdgeType;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata;
use Drupal\Tests\flowdrop_workflow\Unit\Service\Fixtures\TerminalStubProcessor;
use Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface;
use Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionLanguageEvaluator;
use Drupal\flowdrop\Plugin\ExpressionEvaluator\PropertyPathEvaluator;
use Drupal\flowdrop\Service\ExpressionEvaluatorPluginManager;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\Service\WorkflowValidator;
use Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the WorkflowValidator service.
 *
 * Covers the cheap, save-hot-path rules (R1 plugin existence, R2/R3 node and
 * edge identity, R4 exposure integrity, R5 structural limits, R6 config
 * schema, R9 node-type
 * existence, R10 exposure-targets-exposed-port, R12/R13 edge topology, R14
 * declared edgeType must be recognised) the validator centralises for the form
 * and the API, plus the
 * laziness/memoisation contract: existence is a definition lookup, and a
 * plugin is constructed at most once and only for exposed ports.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[CoversClass(WorkflowValidator::class)]
class WorkflowValidatorTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The mocked plugin manager.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<FlowDropNodeProcessorPluginManager>
   */
  private $pluginManager;

  /**
   * The mocked node metadata resolver.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<NodeMetadataResolver>
   */
  private $metadataResolver;

  /**
   * The mocked expression evaluator plugin manager.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<ExpressionEvaluatorPluginManager>
   */
  private $evaluatorManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $this->metadataResolver = $this->prophesize(NodeMetadataResolver::class);
    $this->evaluatorManager = $this->prophesize(ExpressionEvaluatorPluginManager::class);
  }

  /**
   * Builds the validator with the current plugin-manager prophecy.
   */
  private function validator(): WorkflowValidator {
    return new WorkflowValidator(
      $this->pluginManager->reveal(),
      $this->metadataResolver->reveal(),
      $this->evaluatorManager->reveal(),
    );
  }

  /**
   * Returns a node anchored to a node type that resolves to a plugin.
   *
   * Slim nodes persist only the node-type id anchor; the validator resolves the
   * executor plugin from the node type (the source of truth), never from stored
   * metadata. The plugin id doubles as the node-type id here for brevity.
   *
   * @return array<string, mixed>
   *   A node array.
   */
  private function node(string $id, string $pluginId = ''): array {
    $metadata = [];
    if ($pluginId !== '') {
      $metadata['node_type_id'] = $pluginId;
      // The node type entity exists (R9); resolving its executor plugin is
      // what the individual tests vary.
      $this->metadataResolver->nodeTypeExists($pluginId)->willReturn(TRUE);
      $this->metadataResolver->resolveExecutorPlugin($pluginId)->willReturn($pluginId);
      // R6 config validation resolves the config schema from the node type; the
      // R1/R4/R5 tests here don't exercise it, so leave it unresolved.
      $this->metadataResolver->buildForNodeTypeId($pluginId)->willReturn(NULL);
    }
    return [
      'id' => $id,
      'data' => ['metadata' => $metadata],
    ];
  }

  /**
   * Returns an exposure entry.
   *
   * @return array{name: string, node_id: string, port: string}
   *   An exposure entry.
   */
  private function entry(string $name, string $nodeId, string $port): array {
    return ['name' => $name, 'node_id' => $nodeId, 'port' => $port];
  }

  /**
   * Asserts the result has exactly one error with the given code and locator.
   */
  private function assertSingleError(ValidationResult $result, string $code, string $locator): void {
    $this->assertFalse($result->isValid());
    $this->assertCount(1, $result->getErrors());
    $error = $result->getErrors()[0];
    $this->assertSame($code, $error->getCode());
    $this->assertSame($locator, $error->getParameter());
  }

  /**
   * A node wired after a terminal node yields a non-blocking warning.
   *
   * Covers spec-registry: W-T (terminal downstream warning).
   */
  public function testTerminalNodeDownstreamWarns(): void {
    $this->pluginManager->hasDefinition('stop_proc')->willReturn(TRUE);
    $this->pluginManager->hasDefinition('noop_proc')->willReturn(TRUE);

    // Terminal-ness is read from the definition's class, without constructing
    // the plugin (createInstance is never called for this check).
    $this->pluginManager->getDefinition('stop_proc', FALSE)
      ->willReturn(['class' => TerminalStubProcessor::class]);
    $this->pluginManager->getDefinition('noop_proc', FALSE)
      ->willReturn(['class' => FlowDropNodeProcessorInterface::class]);
    $this->pluginManager->createInstance(Argument::cetera())->shouldNotBeCalled();

    $nodes = [$this->node('stop1', 'stop_proc'), $this->node('after1', 'noop_proc')];
    $edges = [['id' => 'e1', 'source' => 'stop1', 'target' => 'after1']];

    $result = $this->validator()->validate($nodes, $edges, [], []);

    $this->assertTrue($result->isValid(), 'A dead-downstream node is a warning, not an error.');
    $warnings = $result->getWarnings();
    $this->assertCount(1, $warnings);
    $this->assertSame('edge.0', $warnings[0]->getParameter());
    $this->assertStringContainsString('after1', $warnings[0]->getMessage());
    $this->assertStringContainsString('stop1', $warnings[0]->getMessage());
  }

  /**
   * W-T: the warning is per outgoing edge, not per terminal node.
   *
   * The check walks edges, so a terminal node with N edges wired after it earns
   * N warnings — one per dead connection the author has to remove — each
   * located at its own edge position. None of them blocks the save.
   *
   * Covers spec-registry: W-T (one warning per outgoing edge; still valid).
   */
  public function testTerminalNodeWarnsOncePerOutgoingEdge(): void {
    $this->pluginManager->hasDefinition('stop_proc')->willReturn(TRUE);
    $this->pluginManager->hasDefinition('noop_proc')->willReturn(TRUE);
    $this->pluginManager->getDefinition('stop_proc', FALSE)
      ->willReturn(['class' => TerminalStubProcessor::class]);
    $this->pluginManager->getDefinition('noop_proc', FALSE)
      ->willReturn(['class' => FlowDropNodeProcessorInterface::class]);

    $nodes = [
      $this->node('stop1', 'stop_proc'),
      $this->node('after1', 'noop_proc'),
      $this->node('after2', 'noop_proc'),
    ];
    $edges = [
      ['id' => 'e1', 'source' => 'stop1', 'target' => 'after1'],
      ['id' => 'e2', 'source' => 'stop1', 'target' => 'after2'],
    ];

    $result = $this->validator()->validate($nodes, $edges, [], []);

    $this->assertTrue($result->isValid());
    $warnings = $result->getWarnings();
    $this->assertCount(2, $warnings);
    $this->assertSame('edge.0', $warnings[0]->getParameter());
    $this->assertSame('edge.1', $warnings[1]->getParameter());
    $this->assertStringContainsString('after2', $warnings[1]->getMessage());
  }

  /**
   * A structurally valid workflow with no exposures constructs no plugins.
   *
   * Covers spec-registry: VAL-PERF (no exposures, zero constructions).
   */
  public function testValidWorkflowConstructsNoPlugins(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);
    $this->pluginManager->createInstance(Argument::cetera())->shouldNotBeCalled();

    $result = $this->validator()->validate([$this->node('n1', 'calc')], [], [], []);

    $this->assertTrue($result->isValid());
  }

  /**
   * R1: a node naming an unresolvable plugin is an error.
   *
   * Covers spec-registry: R1.a (unresolvable plugin rejected).
   */
  public function testR1MissingPlugin(): void {
    $this->pluginManager->hasDefinition('ghost')->willReturn(FALSE);

    $result = $this->validator()->validate([$this->node('n1', 'ghost')], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_PLUGIN_MISSING, 'node.n1');
  }

  /**
   * R1: a node with no declared executor plugin is left to a later phase.
   *
   * Covers spec-registry: R1.b (anchor-less node deferred by R1).
   */
  public function testR1EmptyPluginIsSkipped(): void {
    $this->pluginManager->hasDefinition(Argument::any())->shouldNotBeCalled();

    $result = $this->validator()->validate([$this->node('n1', '')], [], [], []);

    $this->assertTrue($result->isValid());
  }

  /**
   * R9: a node anchored to a node type that does not exist is an error.
   *
   * The error names both the node and the missing node type. R1 must stay
   * quiet — with no node type entity there is no executor plugin to check, so
   * the one defect is reported exactly once, by R9.
   *
   * Covers spec-registry: R9 (unknown node type rejected, naming node + type).
   */
  public function testR9UnknownNodeTypeIsRejected(): void {
    $this->metadataResolver->nodeTypeExists('vanished_type')->willReturn(FALSE);
    $this->metadataResolver->resolveExecutorPlugin('vanished_type')->willReturn(NULL);
    $this->metadataResolver->buildForNodeTypeId('vanished_type')->willReturn(NULL);
    $this->pluginManager->hasDefinition(Argument::any())->shouldNotBeCalled();

    $node = ['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'vanished_type']]];
    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_NODE_TYPE_UNKNOWN, 'node.n1');
    $message = $result->getErrors()[0]->getMessage();
    $this->assertStringContainsString('n1', $message);
    $this->assertStringContainsString('vanished_type', $message);
  }

  /**
   * R9: a node anchored to an existing node type passes.
   *
   * Covers spec-registry: R9 (known node type accepted).
   */
  public function testR9KnownNodeTypePasses(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);

    $result = $this->validator()->validate([$this->node('n1', 'calc')], [], [], []);

    $this->assertTrue($result->isValid());
  }

  /**
   * R9: an anchor-less node (Notes and friends) is out of R9's scope.
   *
   * Covers spec-registry: R9 (anchor-less node skipped).
   */
  public function testR9AnchorLessNodeIsSkipped(): void {
    $this->metadataResolver->nodeTypeExists(Argument::any())->shouldNotBeCalled();

    $result = $this->validator()->validate([$this->node('n1', '')], [], [], []);

    $this->assertTrue($result->isValid());
  }

  /**
   * R9: existence is probed once per node type, not once per node.
   */
  public function testR9ExistenceIsMemoisedPerNodeType(): void {
    $this->metadataResolver->nodeTypeExists('vanished_type')->willReturn(FALSE)->shouldBeCalledOnce();
    $this->metadataResolver->resolveExecutorPlugin('vanished_type')->willReturn(NULL);
    $this->metadataResolver->buildForNodeTypeId('vanished_type')->willReturn(NULL);

    $nodes = [
      ['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'vanished_type']]],
      ['id' => 'n2', 'data' => ['metadata' => ['node_type_id' => 'vanished_type']]],
    ];
    $result = $this->validator()->validate($nodes, [], [], []);

    $this->assertFalse($result->isValid());
    $this->assertCount(2, $result->getErrors(), 'Each node gets its own error; the lookup is shared.');
  }

  /**
   * R5: a node with no identifier is an error located by position.
   *
   * Covers spec-registry: R5.c (missing node id, positional locator).
   */
  public function testR5NodeMissingId(): void {
    $result = $this->validator()->validate([['data' => ['metadata' => []]]], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_NODE_MISSING_ID, 'node.0');
  }

  /**
   * R5: exceeding the node limit is an error.
   *
   * Covers spec-registry: R5.a (>500 nodes rejected).
   */
  public function testR5TooManyNodes(): void {
    $nodes = [];
    for ($i = 0; $i <= WorkflowValidatorInterface::MAX_NODES; $i++) {
      $nodes[] = $this->node('n' . $i);
    }

    $result = $this->validator()->validate($nodes, [], [], []);

    $codes = array_map(static fn ($e) => $e->getCode(), $result->getErrors());
    $this->assertContains(WorkflowValidatorInterface::CODE_TOO_MANY_NODES, $codes);
  }

  /**
   * R5: exceeding the edge limit is an error.
   *
   * Covers spec-registry: R5.b (>1000 edges rejected).
   */
  public function testR5TooManyEdges(): void {
    $edges = [];
    for ($i = 0; $i <= WorkflowValidatorInterface::MAX_EDGES; $i++) {
      // Each edge carries a unique id and target port so only the count error
      // fires (R3 uniqueness and R13 parallel-duplicate stay quiet).
      $edges[] = [
        'id' => 'e' . $i,
        'source' => 'a',
        'target' => 'b',
        'targetHandle' => 'b-input-p' . $i,
      ];
    }

    // Provide the referenced endpoints so only the count error fires; without
    // them R8 would flag every edge as dangling.
    $result = $this->validator()->validate([$this->node('a'), $this->node('b')], $edges, [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_TOO_MANY_EDGES, 'workflow');
  }

  /**
   * R4: an exposed name outside [a-z0-9_-]+ is an error.
   *
   * Covers spec-registry: R4.a (exposure name format).
   */
  public function testR4NameFormat(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn(['properties' => ['result' => ['type' => 'string']]]);
    $this->pluginManager->createInstance('calc')->willReturn($processor->reveal());

    $result = $this->validator()->validate(
      [$this->node('n1', 'calc')],
      [],
      [$this->entry('Bad Name', 'n1', 'result')],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_NAME_FORMAT, 'schema.input.0');
  }

  /**
   * R4: a trailing newline on an otherwise-valid name is still rejected.
   *
   * `$` in the pattern used to also match just before a trailing "\n", so
   * "total\n" passed as if it were the valid name "total".
   *
   * Covers spec-registry: R4.a (exposure name format).
   */
  public function testR4NameFormatRejectsTrailingNewline(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn(['properties' => ['result' => ['type' => 'string']]]);
    $this->pluginManager->createInstance('calc')->willReturn($processor->reveal());

    $result = $this->validator()->validate(
      [$this->node('n1', 'calc')],
      [],
      [$this->entry("total\n", 'n1', 'result')],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_NAME_FORMAT, 'schema.input.0');
  }

  /**
   * R4: a bad name does not skip the entry's remaining checks.
   *
   * Unlike R4.c (a missing node, which has nothing left to check against), a
   * name-format failure leaves the entry fully checkable — so uniqueness, node
   * existence and port declaration all still run. Two name-less entries
   * therefore yield two format errors plus one duplicate on the empty name,
   * rather than one complaint that hides the second entry.
   *
   * Covers spec-registry: R4.a (the format failure does not skip the entry).
   */
  public function testR4NameFormatDoesNotSkipTheEntry(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn(['properties' => ['result' => ['type' => 'string']]]);
    $this->pluginManager->createInstance('calc')->willReturn($processor->reveal());

    $result = $this->validator()->validate(
      [$this->node('n1', 'calc')],
      [],
      [$this->entry('', 'n1', 'result'), $this->entry('', 'n1', 'result')],
      [],
    );

    $this->assertFalse($result->isValid());
    $codes = array_map(static fn ($e) => $e->getCode(), $result->getErrors());
    $this->assertSame(
      [
        WorkflowValidatorInterface::CODE_NAME_FORMAT,
        WorkflowValidatorInterface::CODE_NAME_FORMAT,
        WorkflowValidatorInterface::CODE_NAME_DUPLICATE,
      ],
      $codes,
    );
    $this->assertSame('schema.input.1', $result->getErrors()[2]->getParameter());
  }

  /**
   * R4: a duplicated exposed name on the same side is an error.
   *
   * Covers spec-registry: R4.b (exposure names unique per side).
   */
  public function testR4DuplicateName(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn(['properties' => ['a' => [], 'b' => []]]);
    $this->pluginManager->createInstance('calc')->willReturn($processor->reveal());

    $result = $this->validator()->validate(
      [$this->node('n1', 'calc')],
      [],
      [$this->entry('dup', 'n1', 'a'), $this->entry('dup', 'n1', 'b')],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_NAME_DUPLICATE, 'schema.input.1');
  }

  /**
   * R4: an exposed input name matching a runtime-reserved name is an error.
   *
   * `__interrupt_id__` (ReservedName::INTERRUPT_ID) passes R4.a's format
   * regex — the vulnerability this rule closes.
   *
   * Covers spec-registry: R4.e (reserved name refused on the input side).
   */
  public function testR4NameReservedOnInput(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn(['properties' => ['result' => ['type' => 'string']]]);
    $this->pluginManager->createInstance('calc')->willReturn($processor->reveal());

    $result = $this->validator()->validate(
      [$this->node('n1', 'calc')],
      [],
      [$this->entry(ReservedName::INTERRUPT_ID, 'n1', 'result')],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_NAME_RESERVED, 'schema.input.0');
  }

  /**
   * R4: an exposed output name matching a runtime-reserved name is an error.
   *
   * Covers spec-registry: R4.e (reserved name refused on the output side).
   */
  public function testR4NameReservedOnOutput(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getOutputSchema()->willReturn(['properties' => ['result' => []]]);
    $this->pluginManager->createInstance('calc')->willReturn($processor->reveal());

    $result = $this->validator()->validate(
      [$this->node('n1', 'calc')],
      [],
      [],
      [$this->entry(ReservedName::INTERRUPT_ID, 'n1', 'result')],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_NAME_RESERVED, 'schema.output.0');
  }

  /**
   * R4: a dunder-free name that is not reserved is accepted.
   *
   * Pins that R4.e only rejects the actual reserved set, not every name
   * carrying an underscore.
   *
   * Covers spec-registry: R4.e (non-reserved name still accepted).
   */
  public function testR4NonReservedDunderFreeNameIsAccepted(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn(['properties' => ['result' => ['type' => 'string']]]);
    $this->pluginManager->createInstance('calc')->willReturn($processor->reveal());

    $result = $this->validator()->validate(
      [$this->node('n1', 'calc')],
      [],
      [$this->entry('my_input', 'n1', 'result')],
      [],
    );

    $this->assertTrue($result->isValid());
    $this->assertCount(0, $result->getErrors());
  }

  /**
   * R4: an exposure referencing a missing node is an error.
   *
   * Covers spec-registry: R4.c (exposure node_id must exist).
   */
  public function testR4NodeMissing(): void {
    $result = $this->validator()->validate(
      [],
      [],
      [$this->entry('foo', 'gone', 'result')],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_NODE_MISSING, 'schema.input.0');
  }

  /**
   * R4: an exposure referencing an undeclared port is an error (output side).
   *
   * Covers spec-registry: R4.d (happy path; skip-hole unpinned).
   */
  public function testR4PortMissingOnOutput(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getOutputSchema()->willReturn(['properties' => ['result' => []]]);
    $this->pluginManager->createInstance('calc')->willReturn($processor->reveal());

    $result = $this->validator()->validate(
      [$this->node('n1', 'calc')],
      [],
      [],
      [$this->entry('out', 'n1', 'nonexistent')],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_PORT_MISSING, 'schema.output.0');
  }

  /**
   * R4: an output port the instance defines dynamically is exposable.
   *
   * The plugin schema does not declare `summary`; the node's own
   * `dynamicOutputs` does, and the node type opts in (DYN-7). A type that does
   * not opt in is refused, and so is a name the instance does not define.
   *
   * Covers spec-registry: DYN-6 (a dynamic port is exposable at the boundary);
   * R4.d (declared by the plugin, or by the instance on an opting-in type);
   * R10 (a dynamic port has no exposure default, so R10 has nothing to judge).
   */
  public function testR4DynamicOutputIsAcceptedOnlyOnAnOptingInType(): void {
    $this->pluginManager->hasDefinition('mapper')->willReturn(TRUE);
    $this->pluginManager->getDefinition('mapper', FALSE)
      ->willReturn(['class' => FlowDropNodeProcessorInterface::class]);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getOutputSchema()->willReturn(['properties' => ['result' => []]]);
    $processor->getParameterSchema()->willReturn(['properties' => ['data' => []]]);
    $this->pluginManager->createInstance('mapper')->willReturn($processor->reveal());
    $this->metadataResolver->nodeTypeExists('mapper')->willReturn(TRUE);
    $this->metadataResolver->resolveExecutorPlugin('mapper')->willReturn('mapper');
    $this->metadataResolver->buildForNodeTypeId('mapper')->willReturn(NodeMetadata::fromArray([
      'node_type_id' => 'mapper',
      'executor_plugin' => 'mapper',
      'configSchema' => ['properties' => ['dynamicOutputs' => ['type' => 'array']]],
    ]));
    $node = [
      'id' => 'n1',
      'data' => [
        'metadata' => ['node_type_id' => 'mapper'],
        'config' => ['dynamicOutputs' => [['name' => 'summary', 'label' => 'Summary', 'dataType' => 'string']]],
      ],
    ];

    $accepted = $this->validator()->validate([$node], [], [], [$this->entry('out', 'n1', 'summary')]);
    $this->assertTrue($accepted->isValid());

    $unknown = $this->validator()->validate([$node], [], [], [$this->entry('out', 'n1', 'other')]);
    $this->assertSingleError($unknown, WorkflowValidatorInterface::CODE_PORT_MISSING, 'schema.output.0');

    // The same definition on the input side is not an input port.
    $wrongSide = $this->validator()->validate([$node], [], [$this->entry('in', 'n1', 'summary')], []);
    $this->assertSingleError($wrongSide, WorkflowValidatorInterface::CODE_PORT_MISSING, 'schema.input.0');
  }

  /**
   * R4: a node type that does not opt in gets no dynamic exposure.
   *
   * Covers spec-registry: DYN-6, DYN-7 (opt-in gates dynamic exposure).
   */
  public function testR4DynamicOutputWithoutOptInIsRefused(): void {
    $this->pluginManager->hasDefinition('mapper')->willReturn(TRUE);
    $this->pluginManager->getDefinition('mapper', FALSE)
      ->willReturn(['class' => FlowDropNodeProcessorInterface::class]);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getOutputSchema()->willReturn(['properties' => ['result' => []]]);
    $this->pluginManager->createInstance('mapper')->willReturn($processor->reveal());
    $this->metadataResolver->nodeTypeExists('mapper')->willReturn(TRUE);
    $this->metadataResolver->resolveExecutorPlugin('mapper')->willReturn('mapper');
    $this->metadataResolver->buildForNodeTypeId('mapper')->willReturn(NodeMetadata::fromArray([
      'node_type_id' => 'mapper',
      'executor_plugin' => 'mapper',
    ]));
    $node = [
      'id' => 'n1',
      'data' => [
        'metadata' => ['node_type_id' => 'mapper'],
        'config' => ['dynamicOutputs' => [['name' => 'summary', 'label' => 'Summary', 'dataType' => 'string']]],
      ],
    ];

    $result = $this->validator()->validate([$node], [], [], [$this->entry('out', 'n1', 'summary')]);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_PORT_MISSING, 'schema.output.0');
  }

  /**
   * R4: an anchor-less node's exposure port is not checked at all.
   *
   * With no node-type anchor there is no executor plugin, hence no parameter
   * schema to check the port against — the entry is accepted rather than
   * flagged against a schema that does not exist. No plugin is constructed.
   *
   * Covers spec-registry: R4.d (skip when the node's plugin is unresolvable)
   */
  public function testR4PortCheckSkipsAnchorLessNode(): void {
    $this->pluginManager->createInstance(Argument::any())->shouldNotBeCalled();

    $result = $this->validator()->validate(
      [$this->node('n1', '')],
      [],
      [$this->entry('foo', 'n1', 'no_such_port')],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  /**
   * R4: the port check skips an unresolvable plugin; name checks still run.
   *
   * The skip is scoped to the port-declaration check (R4.d) and R10, both of
   * which need the plugin: R4.a's name format and R4.b's uniqueness are decided
   * from the entry alone and are still reported. So the author gets the R1
   * plugin-missing error plus any name complaint — never a confusing "port not
   * declared" verdict derived from an absent schema.
   *
   * Covers spec-registry: R4.d (skip is narrow — the entry's other checks run)
   */
  public function testR4PortCheckSkipIsNarrowerThanTheEntry(): void {
    $this->pluginManager->hasDefinition('ghost')->willReturn(FALSE);
    $this->pluginManager->createInstance('ghost')->willThrow(new PluginNotFoundException('ghost'));

    $result = $this->validator()->validate(
      [$this->node('n1', 'ghost')],
      [],
      [$this->entry('Bad Name', 'n1', 'no_such_port')],
      [],
    );

    $this->assertFalse($result->isValid());
    $codes = array_map(static fn ($e) => $e->getCode(), $result->getErrors());
    $this->assertContains(WorkflowValidatorInterface::CODE_PLUGIN_MISSING, $codes);
    $this->assertContains(WorkflowValidatorInterface::CODE_NAME_FORMAT, $codes);
    $this->assertNotContains(WorkflowValidatorInterface::CODE_PORT_MISSING, $codes);
    $this->assertCount(2, $codes);
  }

  /**
   * A missing plugin is reported once by R1, not again per exposed port.
   *
   * Covers spec-registry: R1.c (missing plugin reported once).
   */
  public function testMissingPluginIsNotDoubleReported(): void {
    $this->pluginManager->hasDefinition('ghost')->willReturn(FALSE);
    $this->pluginManager->createInstance('ghost')->willThrow(new PluginNotFoundException('ghost'));

    $result = $this->validator()->validate(
      [$this->node('n1', 'ghost')],
      [],
      [$this->entry('foo', 'n1', 'result')],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_PLUGIN_MISSING, 'node.n1');
  }

  /**
   * A plugin is constructed at most once across both exposure sides.
   *
   * Covers spec-registry: VAL-PERF (memoised per plugin id).
   */
  public function testPluginInstanceIsMemoised(): void {
    $this->pluginManager->hasDefinition('calc')->willReturn(TRUE);
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn(['properties' => ['in' => []]]);
    $processor->getOutputSchema()->willReturn(['properties' => ['out' => []]]);
    $this->pluginManager->createInstance('calc')->willReturn($processor->reveal())->shouldBeCalledOnce();

    $result = $this->validator()->validate(
      [$this->node('n1', 'calc')],
      [],
      [$this->entry('a', 'n1', 'in'), $this->entry('b', 'n1', 'in')],
      [$this->entry('c', 'n1', 'out')],
    );

    $this->assertTrue($result->isValid());
  }

  // --- R7: edge exposure -----------------------------------------------------

  /**
   * Builds a node whose type resolves to metadata with the given ports.
   *
   * @param string $id
   *   The node id.
   * @param string $typeId
   *   The node type id (doubles as executor plugin id).
   * @param array<int, array<string, mixed>> $inputs
   *   Input port definitions (NodePort::fromArray shape).
   * @param array<int, array<string, mixed>> $outputs
   *   Output port definitions.
   * @param array<string, mixed> $config
   *   The node's data.config (carries any `ports` exposure overrides).
   *
   * @return array<string, mixed>
   *   A node array.
   */
  private function portNode(string $id, string $typeId, array $inputs, array $outputs, array $config = []): array {
    $this->pluginManager->hasDefinition($typeId)->willReturn(TRUE);
    // Terminal-reachability reads the source node's definition class; these
    // port nodes are ordinary (non-terminal) processors.
    $this->pluginManager->getDefinition($typeId, FALSE)
      ->willReturn(['class' => FlowDropNodeProcessorInterface::class]);
    $this->metadataResolver->nodeTypeExists($typeId)->willReturn(TRUE);
    $this->metadataResolver->resolveExecutorPlugin($typeId)->willReturn($typeId);
    $this->metadataResolver->buildForNodeTypeId($typeId)->willReturn(
      NodeMetadata::fromArray([
        'node_type_id' => $typeId,
        'executor_plugin' => $typeId,
        'inputs' => $inputs,
        'outputs' => $outputs,
      ])
    );
    return [
      'id' => $id,
      'data' => ['metadata' => ['node_type_id' => $typeId], 'config' => $config],
    ];
  }

  /**
   * An edge into a not-exposed (overridden) input port is rejected.
   *
   * Covers spec-registry: R7.a (edge into hidden input rejected).
   */
  public function testEdgeIntoNotExposedInputPortIsRejected(): void {
    $target = $this->portNode('t', 'sink', [['id' => 'value']], [], [
      'ports' => ['inputs' => [['id' => 'value', 'exposed' => FALSE]]],
    ]);
    $source = $this->portNode('s', 'src', [], [['id' => 'result']]);

    $result = $this->validator()->validate(
      [$source, $target],
      [
        [
          'id' => 'e1',
          'source' => 's',
          'sourceHandle' => 's-output-result',
          'target' => 't',
          'targetHandle' => 't-input-value',
        ],
      ],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_TARGET_NOT_EXPOSED, 'edge.0');
  }

  /**
   * An edge from a default-not-exposed output port (error) is rejected.
   *
   * Covers spec-registry: R7.b (edge from hidden output rejected).
   */
  public function testEdgeFromNotExposedErrorPortIsRejected(): void {
    $source = $this->portNode('s', 'src', [], [
      ['id' => 'result'],
      ['id' => 'error', 'exposedByDefault' => FALSE],
    ]);
    $sink = $this->portNode('t', 'sink', [['id' => 'value']], []);

    $result = $this->validator()->validate(
      [$source, $sink],
      [
        [
          'id' => 'e1',
          'source' => 's',
          'sourceHandle' => 's-output-error',
          'target' => 't',
          'targetHandle' => 't-input-value',
        ],
      ],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_SOURCE_NOT_EXPOSED, 'edge.0');
  }

  /**
   * Exposing the error port via config.ports makes its edge valid.
   *
   * Covers spec-registry: R7.c (instance override legalizes edge).
   */
  public function testEdgeFromExposedErrorPortIsValid(): void {
    $source = $this->portNode('s', 'src', [], [
      ['id' => 'result'],
      ['id' => 'error', 'exposedByDefault' => FALSE],
    ], ['ports' => ['outputs' => [['id' => 'error', 'exposed' => TRUE]]]]);
    $sink = $this->portNode('t', 'sink', [['id' => 'value']], []);

    $result = $this->validator()->validate(
      [$source, $sink],
      [
        [
          'id' => 'e1',
          'source' => 's',
          'sourceHandle' => 's-output-error',
          'target' => 't',
          'targetHandle' => 't-input-value',
        ],
      ],
      [],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  /**
   * Exposed and dynamic/unknown port edges both pass.
   *
   * An edge to a default-exposed port is valid; a dynamic/unknown port is not
   * checked (no metadata default to enforce against).
   *
   * Covers spec-registry: R7.d (unknown port out of R7 scope).
   * Covers spec-registry: DYN-6 (a dynamic port carries no exposure default,
   * so R7 has nothing to enforce against and the edge passes).
   */
  public function testExposedAndUnknownPortEdgesAreValid(): void {
    $source = $this->portNode('s', 'src', [], [['id' => 'result']]);
    $target = $this->portNode('t', 'sink', [['id' => 'value']], []);

    $result = $this->validator()->validate(
      [$source, $target],
      [
        // Default-exposed input port: valid.
        [
          'id' => 'e1',
          'source' => 's',
          'sourceHandle' => 's-output-result',
          'target' => 't',
          'targetHandle' => 't-input-value',
        ],
        // Dynamic port not declared in metadata: out of scope, not flagged.
        [
          'id' => 'e2',
          'source' => 's',
          'sourceHandle' => 's-output-result',
          'target' => 't',
          'targetHandle' => 't-input-first_name',
        ],
      ],
      [],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  /**
   * R7: an unparseable handle carries no port, so that endpoint is skipped.
   *
   * The target port is hidden on the instance, but the handle does not encode a
   * port name at all — there is nothing to enforce against, so no R7 verdict is
   * produced (structural handle concerns are not R7's).
   *
   * Covers spec-registry: R7.e/f (unparseable handle skips R7)
   */
  public function testR7UnparseableHandleSkipsTheExposureCheck(): void {
    $target = $this->portNode('t', 'sink', [['id' => 'value']], [], [
      'ports' => ['inputs' => [['id' => 'value', 'exposed' => FALSE]]],
    ]);
    $source = $this->portNode('s', 'src', [], [['id' => 'result']]);

    $result = $this->validator()->validate(
      [$source, $target],
      [
        [
          'id' => 'e1',
          'source' => 's',
          'sourceHandle' => 's-output-result',
          'target' => 't',
          'targetHandle' => 'not-a-handle',
        ],
      ],
      [],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  /**
   * R7: the skip is per endpoint — the other end of the edge is still checked.
   *
   * One unusable handle does not buy the edge an exemption: the target endpoint
   * is skipped for want of a port name while the source endpoint still earns
   * its hidden-output error.
   *
   * Covers spec-registry: R7.e/f (skip is per endpoint, not per edge)
   */
  public function testR7UnparseableHandleDoesNotSkipTheOtherEndpoint(): void {
    $source = $this->portNode('s', 'src', [], [
      ['id' => 'result'],
      ['id' => 'error', 'exposedByDefault' => FALSE],
    ]);
    $target = $this->portNode('t', 'sink', [['id' => 'value']], []);

    $result = $this->validator()->validate(
      [$source, $target],
      [
        [
          'id' => 'e1',
          'source' => 's',
          'sourceHandle' => 's-output-error',
          'target' => 't',
          'targetHandle' => 'not-a-handle',
        ],
      ],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_SOURCE_NOT_EXPOSED, 'edge.0');
  }

  /**
   * R7: an empty or unknown endpoint node is left to R8's dangling-edge error.
   *
   * Both cases mean "this edge references no node", which R8 owns. The author
   * gets exactly that one error — never an additional R7 exposure complaint
   * about a node the validator could not even find.
   *
   * Covers spec-registry: R7.e/f (empty/unknown endpoint node skips R7; R8
   * owns it)
   */
  public function testR7MissingEndpointNodeIsLeftToR8(): void {
    $target = $this->portNode('t', 'sink', [['id' => 'value']], []);
    $edge = [
      'id' => 'e1',
      'sourceHandle' => 'ghost-output-error',
      'target' => 't',
      'targetHandle' => 't-input-value',
    ];

    // Empty source: no node referenced at all.
    $empty = $this->validator()->validate([$target], [$edge + ['source' => '']], [], []);
    $this->assertSingleError($empty, WorkflowValidatorInterface::CODE_EDGE_SOURCE_MISSING, 'edge.0');

    // Unknown source: a node id that does not exist in this workflow.
    $unknown = $this->validator()->validate([$target], [$edge + ['source' => 'ghost']], [], []);
    $this->assertSingleError($unknown, WorkflowValidatorInterface::CODE_EDGE_SOURCE_MISSING, 'edge.0');
  }

  /**
   * R7: a dangling source does not exempt the surviving target endpoint.
   *
   * Same narrowness as the unparseable-handle case, from the node side: the
   * author is told both that the source is gone (R8) and that the target port
   * is hidden (R7).
   *
   * Covers spec-registry: R7.e/f (endpoint-node skip does not cover the live
   * endpoint)
   */
  public function testR7MissingEndpointNodeStillChecksTheLiveEndpoint(): void {
    $target = $this->portNode('t', 'sink', [['id' => 'value']], [], [
      'ports' => ['inputs' => [['id' => 'value', 'exposed' => FALSE]]],
    ]);

    $result = $this->validator()->validate(
      [$target],
      [
        [
          'id' => 'e1',
          'source' => 'ghost',
          'sourceHandle' => 'ghost-output-result',
          'target' => 't',
          'targetHandle' => 't-input-value',
        ],
      ],
      [],
      [],
    );

    $this->assertFalse($result->isValid());
    $codes = array_map(static fn ($e) => $e->getCode(), $result->getErrors());
    $this->assertSame([
      WorkflowValidatorInterface::CODE_EDGE_SOURCE_MISSING,
      WorkflowValidatorInterface::CODE_EDGE_TARGET_NOT_EXPOSED,
    ], $codes);
  }

  /**
   * R7: an endpoint whose node type yields no metadata is skipped.
   *
   * Three shapes of "no metadata": an unknown node type (R9 owns it), a node
   * type whose executor plugin has no definition (R1 owns it), and a legitimate
   * anchor-less node (nothing owns it — it is simply accepted). In each case R7
   * has no exposure defaults to enforce and stays quiet, so the author reads
   * one error naming the real cause instead of a puzzling port verdict.
   *
   * Covers spec-registry: R7.e/f (unresolvable node type skips R7; R9/R1 own
   * the cause)
   */
  public function testR7UnresolvableNodeTypeSkipsTheExposureCheck(): void {
    $source = $this->portNode('s', 'src', [], [['id' => 'result']]);
    $edge = [
      'id' => 'e1',
      'source' => 's',
      'sourceHandle' => 's-output-result',
      'target' => 't',
      'targetHandle' => 't-input-value',
    ];

    // Unknown node type: R9 reports it, R7 adds nothing.
    $this->metadataResolver->nodeTypeExists('vanished_type')->willReturn(FALSE);
    $this->metadataResolver->resolveExecutorPlugin('vanished_type')->willReturn(NULL);
    $this->metadataResolver->buildForNodeTypeId('vanished_type')->willReturn(NULL);
    $unknownType = ['id' => 't', 'data' => ['metadata' => ['node_type_id' => 'vanished_type']]];
    $result = $this->validator()->validate([$source, $unknownType], [$edge], [], []);
    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_NODE_TYPE_UNKNOWN, 'node.t');

    // Node type present, executor plugin missing: R1 reports it, R7 adds
    // nothing.
    $this->pluginManager->hasDefinition('ghost')->willReturn(FALSE);
    $missingPlugin = $this->node('t', 'ghost');
    $result = $this->validator()->validate([$source, $missingPlugin], [$edge], [], []);
    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_PLUGIN_MISSING, 'node.t');

    // Anchor-less node (Notes and friends): accepted outright.
    $result = $this->validator()->validate([$source, $this->node('t', '')], [$edge], [], []);
    $this->assertTrue($result->isValid());
  }

  // --- R10: exposure entries target instance-exposed ports ------------------

  /**
   * Stubs the constructed plugin instance for a port node's type.
   *
   * R4.d checks the exposed port against the plugin schema before R10 checks
   * its instance exposure, so R10 tests need both the metadata (portNode) and
   * a constructible plugin declaring the port.
   *
   * @param string $typeId
   *   The node type / plugin id.
   * @param array<string, mixed> $paramProperties
   *   The parameter schema `properties` (input-side ports).
   * @param array<string, mixed> $outputProperties
   *   The output schema `properties` (output-side ports).
   */
  private function withPluginSchemas(string $typeId, array $paramProperties = [], array $outputProperties = []): void {
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn(['properties' => $paramProperties]);
    $processor->getOutputSchema()->willReturn(['properties' => $outputProperties]);
    $this->pluginManager->createInstance($typeId)->willReturn($processor->reveal());
  }

  /**
   * R10: an exposure targeting an instance-hidden input port is rejected.
   *
   * The error names the workflow port, the node and the node port, so the
   * author can act without re-deriving any of them.
   *
   * Covers spec-registry: R10 (exposure of a hidden port rejected; instance
   * override respected).
   */
  public function testR10ExposureOfHiddenInputPortIsRejected(): void {
    $this->withPluginSchemas('sink', ['value' => ['type' => 'string']]);
    $node = $this->portNode('t', 'sink', [['id' => 'value']], [], [
      'ports' => ['inputs' => [['id' => 'value', 'exposed' => FALSE]]],
    ]);

    $result = $this->validator()->validate(
      [$node],
      [],
      [$this->entry('val', 't', 'value')],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EXPOSURE_HIDDEN_PORT, 'schema.input.0');
    $message = $result->getErrors()[0]->getMessage();
    $this->assertStringContainsString('"val"', $message);
    $this->assertStringContainsString('"t"', $message);
    $this->assertStringContainsString('"value"', $message);
  }

  /**
   * R10: an exposure of a default-hidden output port (error) is rejected.
   *
   * Covers spec-registry: R10 (metadata default resolves exposure when the
   * instance carries no override — same chain as R7).
   */
  public function testR10ExposureOfDefaultHiddenOutputPortIsRejected(): void {
    $this->withPluginSchemas('src', [], ['error' => ['type' => 'object']]);
    $node = $this->portNode('s', 'src', [], [
      ['id' => 'result'],
      ['id' => 'error', 'exposedByDefault' => FALSE],
    ]);

    $result = $this->validator()->validate(
      [$node],
      [],
      [],
      [$this->entry('err', 's', 'error')],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EXPOSURE_HIDDEN_PORT, 'schema.output.0');
  }

  /**
   * R10: exposing the port on the instance legalizes the exposure entry.
   *
   * Covers spec-registry: R10 (instance `config.ports[].exposed` override
   * wins over the metadata default, exactly as in R7.c).
   */
  public function testR10InstanceOverrideLegalizesExposure(): void {
    $this->withPluginSchemas('src', [], ['error' => ['type' => 'object']]);
    $node = $this->portNode('s', 'src', [], [
      ['id' => 'result'],
      ['id' => 'error', 'exposedByDefault' => FALSE],
    ], ['ports' => ['outputs' => [['id' => 'error', 'exposed' => TRUE]]]]);

    $result = $this->validator()->validate(
      [$node],
      [],
      [],
      [$this->entry('err', 's', 'error')],
    );

    $this->assertTrue($result->isValid());
  }

  /**
   * R10: a port the metadata does not declare is out of scope.
   *
   * A plugin-declared param that surfaces as no metadata port carries no
   * exposure default to enforce against — the R4.d check owns declaration,
   * R10 stays quiet (mirrors R7.d for edges).
   *
   * Covers spec-registry: R10 (metadata-undeclared port out of scope).
   */
  public function testR10MetadataUndeclaredPortIsSkipped(): void {
    $this->withPluginSchemas('sink', ['custom' => ['type' => 'string']]);
    $node = $this->portNode('t', 'sink', [], []);

    $result = $this->validator()->validate(
      [$node],
      [],
      [$this->entry('cus', 't', 'custom')],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  // --- R8: edge endpoints exist ----------------------------------------------

  /**
   * An edge whose target node does not exist is rejected.
   *
   * Covers spec-registry: R8.b (dangling target rejected).
   */
  public function testR8DanglingTargetIsRejected(): void {
    $result = $this->validator()->validate(
      [$this->node('s')],
      [['id' => 'e1', 'source' => 's', 'target' => 'gone']],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_TARGET_MISSING, 'edge.0');
  }

  /**
   * An edge whose source node does not exist is rejected.
   *
   * Covers spec-registry: R8.a (dangling source rejected).
   */
  public function testR8DanglingSourceIsRejected(): void {
    $result = $this->validator()->validate(
      [$this->node('t')],
      [['id' => 'e1', 'source' => 'gone', 'target' => 't']],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_SOURCE_MISSING, 'edge.0');
  }

  /**
   * An edge missing both endpoints reports one error per side.
   *
   * Covers spec-registry: R8.c (both endpoints, two errors).
   */
  public function testR8BothEndpointsMissingYieldTwoErrors(): void {
    $result = $this->validator()->validate(
      [],
      [['id' => 'e1', 'source' => 'x', 'target' => 'y']],
      [],
      [],
    );

    $this->assertFalse($result->isValid());
    $codes = array_map(static fn ($e) => $e->getCode(), $result->getErrors());
    $this->assertEqualsCanonicalizing([
      WorkflowValidatorInterface::CODE_EDGE_SOURCE_MISSING,
      WorkflowValidatorInterface::CODE_EDGE_TARGET_MISSING,
    ], $codes);
  }

  /**
   * An edge carrying nothing but an id is an R8 report, not a structural error.
   *
   * The wire format requires no key: everything absent reads as '' (see the
   * transport Edge DTO), so an edge with no endpoints and no handles reaches
   * the rules intact and is reported as two missing endpoints. Nothing throws,
   * and no structural, self-edge or duplicate-pair error is invented from the
   * empty strings — R12 and R13 both step aside on an empty endpoint, or every
   * keyless edge would also read as a self-edge to node "".
   *
   * Covers spec-registry: EDGE-2 (absent keys surface as R8 missing endpoint,
   * not a structural error)
   */
  public function testEdge2KeylessEdgeIsReportedAsMissingEndpoints(): void {
    $result = $this->validator()->validate(
      [$this->node('s')],
      [['id' => 'e1'], ['id' => 'e2']],
      [],
      [],
    );

    $this->assertFalse($result->isValid());
    $codes = array_map(static fn ($e) => $e->getCode(), $result->getErrors());
    $this->assertEqualsCanonicalizing([
      WorkflowValidatorInterface::CODE_EDGE_SOURCE_MISSING,
      WorkflowValidatorInterface::CODE_EDGE_TARGET_MISSING,
      WorkflowValidatorInterface::CODE_EDGE_SOURCE_MISSING,
      WorkflowValidatorInterface::CODE_EDGE_TARGET_MISSING,
    ], $codes);
  }

  /**
   * An edge whose endpoints both exist passes R8.
   */
  public function testR8ValidEdgePasses(): void {
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t')],
      [['id' => 'e1', 'source' => 's', 'target' => 't']],
      [],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  // --- R14: declared edgeType must be a recognised type -------------------

  /**
   * An unrecognised, non-empty `data.edgeType` string is rejected at save.
   *
   * EDGE-5's classifier tolerates this value by falling through to the
   * handle, but that tolerance is exactly the hazard R14 closes at the save
   * boundary: a typo like `loopbak` would otherwise silently become an
   * ordering edge with no signal anything was wrong.
   *
   * Covers spec-registry: R14, EDGE-5 (OPEN-17 — save-time refusal).
   */
  public function testR14UnrecognisedEdgeTypeIsRejected(): void {
    $edge = [
      'id' => 'e1',
      'source' => 's',
      'target' => 't',
      'targetHandle' => 't-input-loop_back',
      'data' => ['edgeType' => 'loopbak'],
    ];
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t')],
      [$edge],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_TYPE_UNKNOWN, 'edge.0');
    $this->assertStringContainsString('loopbak', $result->getErrors()[0]->getMessage());
  }

  /**
   * An absent `data.edgeType` keeps the handle fallback — accepted at save.
   *
   * Covers spec-registry: R14 (absent declarations keep the handle
   * fallback, deliberately not an error).
   */
  public function testR14AbsentEdgeTypeIsAccepted(): void {
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t')],
      [['id' => 'e1', 'source' => 's', 'target' => 't']],
      [],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  /**
   * An empty-string `data.edgeType` keeps the handle fallback — accepted.
   *
   * Covers spec-registry: R14 (empty declarations keep the handle
   * fallback, deliberately not an error).
   */
  public function testR14EmptyEdgeTypeIsAccepted(): void {
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t')],
      [['id' => 'e1', 'source' => 's', 'target' => 't', 'data' => ['edgeType' => '']]],
      [],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  /**
   * A non-string `data.edgeType` (e.g. a stray boolean) keeps the fallback.
   *
   * Mirrors the classifier's own tolerance
   * (`EdgePortClassifierTest::testExplicitEdgeTypePrecedence`) — R14 only
   * ever judges a string, so a non-string declaration is left to the
   * classifier exactly as before.
   *
   * Covers spec-registry: R14 (non-string declarations are not R14's
   * concern).
   */
  public function testR14NonStringEdgeTypeIsAccepted(): void {
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t')],
      [['id' => 'e1', 'source' => 's', 'target' => 't', 'data' => ['edgeType' => TRUE]]],
      [],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  /**
   * Every recognised edge type string is accepted, individually.
   *
   * Covers spec-registry: R14 (a declaration naming a known type is never
   * rejected).
   */
  public function testR14EveryKnownEdgeTypeIsAccepted(): void {
    foreach (EdgeType::all() as $known) {
      $result = $this->validator()->validate(
        [$this->node('s'), $this->node('t')],
        [['id' => 'e1', 'source' => 's', 'target' => 't', 'data' => ['edgeType' => $known]]],
        [],
        [],
      );

      $this->assertTrue($result->isValid(), "'{$known}' must be accepted by R14.");
    }
  }

  /**
   * An associative $edges array does not collapse every locator onto edge 0.
   *
   * The validate() method re-indexes $edges to a 0-based list before any
   * edge check runs (see its own docblock), so a string-keyed input still
   * yields position-based `edge.{index}` locators. Without that normalisation,
   * `foreach ($edges as $index => $edge)` would carry the string keys
   * straight into the locator, and {@see
   * \Drupal\flowdrop_workflow\Diagnostic\ValidatorDiagnostic::edgeIndex()}'s
   * `(int) substr(...)` cast turns every non-numeric key into 0 downstream.
   *
   * The first (string-keyed) edge is valid; the second is the one that
   * declares the unrecognised type, so a collapse would misreport it as
   * `edge.0` instead of `edge.1`.
   *
   * Covers spec-registry: R14 (locator is positional, not key-dependent).
   */
  public function testAssociativeEdgesYieldPositionalLocators(): void {
    // Deliberately not a list: the stored shape is a documented claim, not a
    // checked guarantee (see FlowDropWorkflow::getEdges()), so validate()
    // must tolerate this at runtime even though its own phpdoc says
    // array<int, ...>.
    $edges = [
      'first' => ['id' => 'e1', 'source' => 's', 'target' => 't'],
      'second' => ['id' => 'e2', 'source' => 't', 'target' => 'u', 'data' => ['edgeType' => 'loopbak']],
    ];
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t'), $this->node('u')],
      // @phpstan-ignore-next-line argument.type — $edges is deliberately associative; that is exactly the shape this test exists to exercise.
      $edges,
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_TYPE_UNKNOWN, 'edge.1');
  }

  // --- R2/R3: node and edge identity -------------------------------------

  /**
   * R2: two nodes sharing an id are rejected, naming the id.
   *
   * Covers spec-registry: R2 (duplicate node ids rejected at save).
   */
  public function testR2DuplicateNodeIdIsRejected(): void {
    $result = $this->validator()->validate(
      [$this->node('n1'), $this->node('n1')],
      [],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_NODE_DUPLICATE_ID, 'node.n1');
    $this->assertStringContainsString('"n1"', $result->getErrors()[0]->getMessage());
  }

  /**
   * R3: an edge without an id is rejected, located by position.
   *
   * Covers spec-registry: R3 (edge id must be present at save; read-path
   * minting stays legacy read tolerance only).
   */
  public function testR3EdgeMissingIdIsRejected(): void {
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t')],
      [['source' => 's', 'target' => 't']],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_MISSING_ID, 'edge.0');
  }

  /**
   * R3: two edges sharing an id are rejected, naming the id.
   *
   * Covers spec-registry: R3 (edge ids unique at save).
   */
  public function testR3DuplicateEdgeIdIsRejected(): void {
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t')],
      [
        ['id' => 'e1', 'source' => 's', 'target' => 't', 'targetHandle' => 't-input-a'],
        ['id' => 'e1', 'source' => 's', 'target' => 't', 'targetHandle' => 't-input-b'],
      ],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_DUPLICATE_ID, 'edge.1');
    $this->assertStringContainsString('"e1"', $result->getErrors()[0]->getMessage());
  }

  // --- R12/R13: edge topology ---------------------------------------------

  /**
   * R12: an edge connecting a node to itself is rejected.
   *
   * Covers spec-registry: R12 (self-edges rejected at save).
   */
  public function testR12SelfEdgeIsRejected(): void {
    $result = $this->validator()->validate(
      [$this->node('n1')],
      [['id' => 'e1', 'source' => 'n1', 'target' => 'n1']],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_SELF, 'edge.0');
    $this->assertStringContainsString('"n1"', $result->getErrors()[0]->getMessage());
  }

  /**
   * R12: handles are not read — a self-edge over distinct ports is still one.
   *
   * Wiring a node's own output back into its own input looks legitimate on the
   * canvas but is still a cycle of one, so the rule compares node ids only and
   * never inspects the handles.
   *
   * Covers spec-registry: R12 (self-edge rejected regardless of handles).
   */
  public function testR12SelfEdgeWithDistinctHandlesIsStillRejected(): void {
    $result = $this->validator()->validate(
      [$this->node('n1')],
      [
        [
          'id' => 'e1',
          'source' => 'n1',
          'sourceHandle' => 'n1-output-result',
          'target' => 'n1',
          'targetHandle' => 'n1-input-value',
        ],
      ],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_SELF, 'edge.0');
  }

  /**
   * R13: a second edge over the identical port pair is rejected.
   *
   * Covers spec-registry: R13 (duplicate parallel edges rejected at save).
   */
  public function testR13DuplicateParallelEdgeIsRejected(): void {
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t')],
      [
        [
          'id' => 'e1',
          'source' => 's',
          'sourceHandle' => 's-output-result',
          'target' => 't',
          'targetHandle' => 't-input-value',
        ],
        [
          'id' => 'e2',
          'source' => 's',
          'sourceHandle' => 's-output-result',
          'target' => 't',
          'targetHandle' => 't-input-value',
        ],
      ],
      [],
      [],
    );

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EDGE_PARALLEL_DUPLICATE, 'edge.1');
  }

  /**
   * R13: two edges between the same nodes over different ports are valid.
   *
   * Covers spec-registry: R13 (only the identical source+target handle pair
   * is a duplicate).
   */
  public function testR13DistinctPortPairsBetweenSameNodesAreValid(): void {
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t')],
      [
        [
          'id' => 'e1',
          'source' => 's',
          'sourceHandle' => 's-output-result',
          'target' => 't',
          'targetHandle' => 't-input-a',
        ],
        [
          'id' => 'e2',
          'source' => 's',
          'sourceHandle' => 's-output-result',
          'target' => 't',
          'targetHandle' => 't-input-b',
        ],
      ],
      [],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  /**
   * R13: the duplicate key is the raw handle strings, not the logical port.
   *
   * One edge omits its handles (the transport's default-port spelling), the
   * other spells the same logical connection out explicitly. Nothing parses or
   * normalises the handles, so the two keys differ and both edges are accepted
   * — today's behaviour, pinned so the string-keying is a deliberate choice
   * rather than an accident.
   *
   * Covers spec-registry: R13 (raw-handle keying, no normalisation).
   */
  public function testR13OmittedAndExplicitHandlesAreNotDuplicates(): void {
    $result = $this->validator()->validate(
      [$this->node('s'), $this->node('t')],
      [
        ['id' => 'e1', 'source' => 's', 'target' => 't'],
        [
          'id' => 'e2',
          'source' => 's',
          'sourceHandle' => 's-output-result',
          'target' => 't',
          'targetHandle' => 't-input-value',
        ],
      ],
      [],
      [],
    );

    $this->assertTrue($result->isValid());
  }

  /**
   * A secret reference missing its `$` prefix is warned about at save time.
   *
   * `{{ secrets.X }}` is not a secret reference — it is PromptTemplate variable
   * syntax, so it silently resolves to nothing at runtime with no error on any
   * path. The save boundary is the only place this is catchable.
   *
   * Covers spec-registry: R6.l (malformed secret reference warns, walked
   * through array-valued config).
   */
  public function testMalformedSecretReferenceWarns(): void {
    $node = $this->portNode('n', 'http', [], [], [
      'headers' => ['Authorization' => 'Bearer {{ secrets.stripe }}'],
    ]);

    $result = $this->validator()->validate([$node], [], [], []);

    $messages = array_map(
      static fn ($w): string => $w->getMessage(),
      $result->getWarnings(),
    );
    $matching = array_filter(
      $messages,
      static fn (string $m): bool => str_contains($m, 'missing the leading "$"'),
    );

    $this->assertCount(1, $matching, implode(' | ', $messages));
    // A warning, never an error — a save must not be blocked by it.
    $this->assertTrue($result->isValid());
  }

  /**
   * A correctly written reference draws no warning.
   *
   * Covers spec-registry: R6.l (a well-formed `${{ secrets.X }}` is silent).
   */
  public function testWellFormedSecretReferenceIsSilent(): void {
    $node = $this->portNode('n', 'http', [], [], [
      'headers' => ['Authorization' => 'Bearer ${{ secrets.stripe }}'],
    ]);

    $result = $this->validator()->validate([$node], [], [], []);

    foreach ($result->getWarnings() as $warning) {
      $this->assertStringNotContainsString('missing the leading', $warning->getMessage());
    }
  }

  // --- R6: config against the derived config schema -------------------------

  /**
   * Builds a node whose type resolves to metadata carrying a config schema.
   *
   * R6 validates `data.config` against the node type's derived `configSchema`,
   * so these tests need metadata that declares one — unlike portNode(), which
   * leaves the schema empty.
   *
   * @param string $id
   *   The node id.
   * @param string $typeId
   *   The node type id (doubles as executor plugin id).
   * @param array<string, mixed> $configSchema
   *   The derived config schema (`properties` / `required`).
   * @param mixed $config
   *   The node's `data.config`. Deliberately typed loose so the non-array
   *   rejection can be exercised.
   *
   * @return array<string, mixed>
   *   A node array.
   */
  private function configNode(string $id, string $typeId, array $configSchema, mixed $config = []): array {
    $this->pluginManager->hasDefinition($typeId)->willReturn(TRUE);
    $this->pluginManager->getDefinition($typeId, FALSE)
      ->willReturn(['class' => FlowDropNodeProcessorInterface::class]);
    $this->metadataResolver->nodeTypeExists($typeId)->willReturn(TRUE);
    $this->metadataResolver->resolveExecutorPlugin($typeId)->willReturn($typeId);
    $this->metadataResolver->buildForNodeTypeId($typeId)->willReturn(
      NodeMetadata::fromArray([
        'node_type_id' => $typeId,
        'executor_plugin' => $typeId,
        'configSchema' => $configSchema,
      ])
    );
    return [
      'id' => $id,
      'data' => ['metadata' => ['node_type_id' => $typeId], 'config' => $config],
    ];
  }

  /**
   * R6: a `data.config` that is not an array is rejected.
   *
   * Covers spec-registry: R6.a (non-array config rejected).
   */
  public function testR6NonArrayConfigIsRejected(): void {
    $node = $this->configNode('n1', 'calc', ['properties' => ['a' => ['type' => 'string']]], 'not-an-object');

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.n1.config');
    $this->assertStringContainsString('n1', $result->getErrors()[0]->getMessage());
  }

  /**
   * R6: the non-array guard applies to every node, anchor or not.
   *
   * R6.a is a requirement on config's shape rather than on its contents, so
   * it applies to every node, including a node that records no node type. A
   * Note-style node whose `data.config` is a scalar must still be rejected;
   * only the schema-driven checks (R6.b–R6.j) require a resolvable node type.
   *
   * Covers spec-registry: R6.a (non-array config rejected on an anchor-less
   * node).
   */
  public function testR6AnchorLessNodeStillGetsTheNonArrayConfigGuard(): void {
    $node = ['id' => 'note1', 'data' => ['config' => 7]];

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.note1.config');
  }

  /**
   * R6: a required config key that is absent is rejected.
   *
   * Covers spec-registry: R6.b (required key must be present).
   */
  public function testR6MissingRequiredConfigKeyIsRejected(): void {
    $node = $this->configNode('n1', 'calc', [
      'properties' => ['url' => ['type' => 'string']],
      'required' => ['url'],
    ], []);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_REQUIRED, 'node.n1.config.url');
    $message = $result->getErrors()[0]->getMessage();
    $this->assertStringContainsString('"url"', $message);
    $this->assertStringContainsString('n1', $message);
  }

  /**
   * R6: presence is `array_key_exists`, so an explicit NULL satisfies required.
   *
   * The same NULL is then never type-checked: NULL means "unset", so a
   * `type: string` property holding NULL must not be reported either.
   *
   * Covers spec-registry: R6.b (explicit NULL satisfies required).
   * Covers spec-registry: R6.i (NULL config value is never validated).
   */
  public function testR6ExplicitNullSatisfiesRequiredAndIsNotValidated(): void {
    $node = $this->configNode('n1', 'calc', [
      'properties' => ['url' => ['type' => 'string', 'minLength' => 5, 'pattern' => '^https']],
      'required' => ['url'],
    ], ['url' => NULL]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertTrue($result->isValid());
  }

  /**
   * R6: a value of the wrong JSON-schema type is rejected.
   *
   * Covers spec-registry: R6.d (wrong declared type rejected).
   */
  public function testR6WrongTypeIsRejected(): void {
    $node = $this->configNode('n1', 'calc', [
      'properties' => ['retries' => ['type' => 'integer']],
    ], ['retries' => 'three']);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.n1.config.retries');
    $this->assertStringContainsString('"integer"', $result->getErrors()[0]->getMessage());
  }

  /**
   * R6.d–h: one key never yields more than one error.
   *
   * The constraint checks share a code and run in a fixed order (type → enum →
   * bounds → length → pattern), returning after the first violation. So a value
   * that breaks two constraints at once reports the earlier one only, and the
   * author is never handed a pile of derived complaints about one value.
   *
   * Covers spec-registry: R6.d (shared code, fixed short-circuit order).
   */
  public function testR6OnlyTheFirstConstraintViolationIsReported(): void {
    // Outside the enum AND over maxLength: the enum failure is reported.
    $node = $this->configNode('n1', 'calc', [
      'properties' => ['mode' => ['type' => 'string', 'enum' => ['a', 'b'], 'maxLength' => 2]],
    ], ['mode' => 'zzzzz']);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.n1.config.mode');
    $message = $result->getErrors()[0]->getMessage();
    $this->assertStringContainsString('outside its allowed set', $message);
    $this->assertStringNotContainsString('maximum length', $message);

    // Wrong type AND outside the enum: the type failure comes first.
    $other = $this->configNode('n2', 'calc2', [
      'properties' => ['mode' => ['type' => 'string', 'enum' => ['a', 'b']]],
    ], ['mode' => 5]);

    $result = $this->validator()->validate([$other], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.n2.config.mode');
    $this->assertStringContainsString('"string"', $result->getErrors()[0]->getMessage());
  }

  /**
   * R6: a type name the checker does not know passes any value.
   *
   * The type match is deliberately lenient — an unrecognised JSON-schema type
   * name (or a schema with no `type` at all) must never block a save.
   *
   * Covers spec-registry: R6.d (unknown type names pass).
   */
  public function testR6UnknownTypeNamePasses(): void {
    $node = $this->configNode('n1', 'calc', [
      'properties' => [
        'weird' => ['type' => 'uuid'],
        'untyped' => [],
      ],
    ], ['weird' => 42, 'untyped' => ['anything']]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertTrue($result->isValid());
  }

  /**
   * R6: a number below `minimum` is rejected.
   *
   * Covers spec-registry: R6.f (minimum violation rejected).
   */
  public function testR6BelowMinimumIsRejected(): void {
    $node = $this->configNode('n1', 'calc', [
      'properties' => ['temperature' => ['type' => 'number', 'minimum' => 0, 'maximum' => 2]],
    ], ['temperature' => -1]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.n1.config.temperature');
    $this->assertStringContainsString('minimum', $result->getErrors()[0]->getMessage());
  }

  /**
   * R6: a number above `maximum` is rejected; a value inside the range is not.
   *
   * Covers spec-registry: R6.f (maximum violation rejected, in-range accepted).
   */
  public function testR6AboveMaximumIsRejectedButInRangeAccepted(): void {
    $schema = [
      'properties' => ['temperature' => ['type' => 'number', 'minimum' => 0, 'maximum' => 2]],
    ];
    $over = $this->configNode('n1', 'calc', $schema, ['temperature' => 2.5]);

    $result = $this->validator()->validate([$over], [], [], []);
    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.n1.config.temperature');
    $this->assertStringContainsString('maximum', $result->getErrors()[0]->getMessage());

    $inRange = $this->configNode('n2', 'calc2', $schema, ['temperature' => 1.5]);
    $this->assertTrue($this->validator()->validate([$inRange], [], [], [])->isValid());
  }

  /**
   * R6: `minLength`/`maxLength` are counted in characters, not bytes.
   *
   * A four-character multi-byte string is eight bytes; with `maxLength: 4` only
   * an mb_strlen()-based count accepts it, and `minLength: 5` then rejects it.
   *
   * Covers spec-registry: R6.g (minLength/maxLength counted with mb_strlen).
   */
  public function testR6LengthBoundsUseCharacterCount(): void {
    $fourChars = 'äöüß';
    $this->assertSame(8, strlen($fourChars), 'The fixture must be multi-byte.');

    $withinMax = $this->configNode('n1', 'calc', [
      'properties' => ['label' => ['type' => 'string', 'maxLength' => 4]],
    ], ['label' => $fourChars]);
    $this->assertTrue(
      $this->validator()->validate([$withinMax], [], [], [])->isValid(),
      'Four characters must satisfy maxLength 4 even at eight bytes.',
    );

    $belowMin = $this->configNode('n2', 'calc2', [
      'properties' => ['label' => ['type' => 'string', 'minLength' => 5]],
    ], ['label' => $fourChars]);
    $result = $this->validator()->validate([$belowMin], [], [], []);
    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.n2.config.label');
    $this->assertStringContainsString('minimum length', $result->getErrors()[0]->getMessage());

    $overMax = $this->configNode('n3', 'calc3', [
      'properties' => ['label' => ['type' => 'string', 'maxLength' => 3]],
    ], ['label' => $fourChars]);
    $result = $this->validator()->validate([$overMax], [], [], []);
    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.n3.config.label');
    $this->assertStringContainsString('maximum length', $result->getErrors()[0]->getMessage());
  }

  /**
   * R6: a value not matching `pattern` is rejected.
   *
   * Covers spec-registry: R6.h (pattern mismatch rejected).
   */
  public function testR6PatternMismatchIsRejected(): void {
    $schema = ['properties' => ['url' => ['type' => 'string', 'pattern' => '^https://']]];

    $bad = $this->configNode('n1', 'calc', $schema, ['url' => 'ftp://example.com']);
    $result = $this->validator()->validate([$bad], [], [], []);
    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.n1.config.url');
    $this->assertStringContainsString('pattern', $result->getErrors()[0]->getMessage());

    $good = $this->configNode('n2', 'calc2', $schema, ['url' => 'https://example.com']);
    $this->assertTrue($this->validator()->validate([$good], [], [], [])->isValid());
  }

  /**
   * R6: a schema whose own `pattern` is not a valid regex blocks nobody.
   *
   * The broken pattern is the node type's defect, not the author's, so the
   * check must stay silent rather than make the workflow unsavable.
   *
   * Covers spec-registry: R6.h (invalid schema pattern does not block).
   */
  public function testR6InvalidSchemaPatternDoesNotBlockTheAuthor(): void {
    $node = $this->configNode('n1', 'calc', [
      'properties' => ['url' => ['type' => 'string', 'pattern' => '[unterminated']],
    ], ['url' => 'anything at all']);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertTrue($result->isValid());
  }

  /**
   * R6: an unresolvable node type skips the schema-driven config checks.
   *
   * With no metadata there is no derived schema, so nothing can be judged:
   * required keys, type/bounds/pattern and even the unknown-key warning are all
   * skipped, leaving R9 (unknown node type) as the single report.
   *
   * The one part of R6 that still runs is R6.a: the non-array guard is applied
   * before the schema lookup, so a scalar config is rejected even here — see
   * the annotation on R6.j in the registry.
   *
   * Covers spec-registry: R6.j (unresolvable node type skips schema checks).
   */
  public function testR6UnresolvableNodeTypeSkipsSchemaChecks(): void {
    $this->pluginManager->hasDefinition('ghosttype')->willReturn(TRUE);
    $this->pluginManager->getDefinition('ghosttype', FALSE)
      ->willReturn(['class' => FlowDropNodeProcessorInterface::class]);
    $this->metadataResolver->nodeTypeExists('ghosttype')->willReturn(TRUE);
    $this->metadataResolver->resolveExecutorPlugin('ghosttype')->willReturn('ghosttype');
    $this->metadataResolver->buildForNodeTypeId('ghosttype')->willReturn(NULL);

    $node = [
      'id' => 'n1',
      'data' => [
        'metadata' => ['node_type_id' => 'ghosttype'],
        'config' => ['undeclared' => 'value'],
      ],
    ];

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertTrue($result->isValid());
    $this->assertSame([], $result->getWarnings(), 'No schema means no unknown-key warning either.');
  }

  /**
   * R6.a fires even when the node type cannot be resolved.
   *
   * Documents the ordering: the non-array config guard precedes the schema
   * lookup, so R6.j's skip covers the schema-driven checks only.
   *
   * Covers spec-registry: R6.j (skip does not extend to the R6.a guard).
   */
  public function testR6NonArrayConfigIsRejectedWithoutResolvableType(): void {
    $this->pluginManager->hasDefinition('ghosttype')->willReturn(TRUE);
    $this->pluginManager->getDefinition('ghosttype', FALSE)
      ->willReturn(['class' => FlowDropNodeProcessorInterface::class]);
    $this->metadataResolver->nodeTypeExists('ghosttype')->willReturn(TRUE);
    $this->metadataResolver->resolveExecutorPlugin('ghosttype')->willReturn('ghosttype');
    $this->metadataResolver->buildForNodeTypeId('ghosttype')->willReturn(NULL);

    $node = [
      'id' => 'n1',
      'data' => ['metadata' => ['node_type_id' => 'ghosttype'], 'config' => 7],
    ];

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_CONFIG_INVALID, 'node.n1.config');
  }

  /**
   * Stubs the evaluator manager to hand out a real evaluator instance.
   */
  private function withEngine(string $engineId, ExpressionEvaluatorInterface $evaluator): void {
    $this->evaluatorManager->createInstance($engineId)->willReturn($evaluator);
  }

  /**
   * R11: a syntactically valid expression saves without an error.
   *
   * Covers spec-registry: R11 (valid expression passes save-time validation).
   */
  public function testR11ValidExpressionPasses(): void {
    $this->withEngine('property_path', new PropertyPathEvaluator([], 'property_path', []));
    $node = $this->portNode('n', 'data_extractor', [], [], [
      'engine' => 'property_path',
      'path' => '[user][name]',
    ]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertTrue($result->isValid());
  }

  /**
   * R11: a property path the engine cannot parse is rejected at save.
   *
   * The error names the node, the config key, the engine and the expression,
   * so the author can fix it without re-deriving any of them.
   *
   * Covers spec-registry: R11 (invalid property_path expression rejected).
   */
  public function testR11InvalidPropertyPathExpressionIsRejected(): void {
    $this->withEngine('property_path', new PropertyPathEvaluator([], 'property_path', []));
    $node = $this->portNode('n', 'data_extractor', [], [], [
      'engine' => 'property_path',
      'path' => '[unclosed',
    ]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EXPRESSION_INVALID, 'node.n.config.path');
    $message = $result->getErrors()[0]->getMessage();
    $this->assertStringContainsString('"path"', $message);
    $this->assertStringContainsString('n ', $message);
    $this->assertStringContainsString('"[unclosed"', $message);
    $this->assertStringContainsString('property_path', $message);
  }

  /**
   * R11: a broken expression_language dynamic output value is rejected.
   *
   * Covers spec-registry: R11 (invalid expression_language expression
   * rejected on a Data Mapper dynamic output).
   */
  public function testR11InvalidExpressionLanguageExpressionIsRejected(): void {
    $this->withEngine('expression_language', new ExpressionLanguageEvaluator([], 'expression_language', []));
    $node = $this->portNode('n', 'data_mapper', [], [], [
      'dynamicOutputs' => [
        ['name' => 'ok', 'value' => 'first_name ~ " " ~ last_name'],
        ['name' => 'broken', 'value' => 'first_name ~ ~'],
      ],
    ]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EXPRESSION_INVALID, 'node.n.config.dynamicOutputs');
    $message = $result->getErrors()[0]->getMessage();
    $this->assertStringContainsString('"first_name ~ ~"', $message);
    $this->assertStringContainsString('expression_language', $message);
  }

  /**
   * R11: an empty expression is valid and consults no engine.
   *
   * Every engine short-circuits an empty expression at evaluation and
   * accepts it from validate(), so an unconfigured expression key must
   * never block a save.
   *
   * Covers spec-registry: R11 (empty expression accepted).
   */
  public function testR11EmptyExpressionIsAccepted(): void {
    $this->evaluatorManager->createInstance(Argument::any())->shouldNotBeCalled();
    $node = $this->portNode('n', 'data_extractor', [], [], [
      'engine' => 'property_path',
      'path' => '',
    ]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertTrue($result->isValid());
  }

  /**
   * R11: an unresolvable engine id raises no expression error.
   *
   * The engine config key's schema enum (R6) already rejects an unknown
   * engine; R11 skips instead of reporting the same mistake once per
   * expression.
   *
   * Covers spec-registry: R11 (unknown engine left to R6's enum check).
   */
  public function testR11UnknownEngineIsLeftToConfigValidation(): void {
    $this->evaluatorManager->createInstance('nope')
      ->willThrow(new PluginNotFoundException('nope'));
    $node = $this->portNode('n', 'data_extractor', [], [], [
      'engine' => 'nope',
      'path' => '[unclosed',
    ]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertTrue($result->isValid());
  }

  /**
   * R11: Data Shaper special values are skipped; real sources are checked.
   *
   * `_LITERAL:`/`_NOW_`-style values never reach the evaluator at run time,
   * so they must not be syntax-checked; expressions nested in `_source`
   * iteration mappings are, because the runtime evaluates them.
   *
   * Covers spec-registry: R11 (Data Shaper mapping walk skips special
   * values, checks nested `_source` expressions).
   */
  public function testR11ShaperSpecialValuesAreSkippedButSourcesAreChecked(): void {
    $this->withEngine('property_path', new PropertyPathEvaluator([], 'property_path', []));
    $node = $this->portNode('n', 'data_shaper', [], [], [
      'mapping' => [
        'literal' => '_LITERAL:not [a path',
        'stamp' => '_NOW_',
        'items' => [
          '_source' => '[unclosed',
          '_each' => ['name' => '[title]'],
        ],
      ],
    ]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EXPRESSION_INVALID, 'node.n.config.mapping');
    $this->assertStringContainsString('"[unclosed"', $result->getErrors()[0]->getMessage());
  }

  /**
   * R11: a Prompt Template's template is checked against the twig engine.
   *
   * Covers spec-registry: R11 (prompt_template template wired to the twig
   * engine's validate()).
   */
  public function testR11PromptTemplateIsCheckedAgainstTwig(): void {
    $twig = $this->prophesize(ExpressionEvaluatorInterface::class);
    $twig->validate('{% broken')->willReturn(FALSE);
    $this->withEngine('twig', $twig->reveal());
    $node = $this->portNode('n', 'prompt_template', [], [], [
      'template' => '{% broken',
    ]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EXPRESSION_INVALID, 'node.n.config.template');
    $this->assertStringContainsString('twig', $result->getErrors()[0]->getMessage());
  }

  /**
   * R11: an engine that throws from validate() is a rejection, not a 500.
   *
   * The evaluator contract is a boolean verdict, so a throw is a misbehaving
   * engine. The author gets the ordinary per-expression 422 error instead of
   * having a broken plugin take the whole save path down.
   *
   * Covers spec-registry: R11 (a throwing engine is treated as a rejection).
   */
  public function testR11ThrowingEngineIsTreatedAsRejection(): void {
    $engine = $this->prophesize(ExpressionEvaluatorInterface::class);
    $engine->validate('[unclosed')->willThrow(new \LogicException('engine exploded'));
    $this->withEngine('property_path', $engine->reveal());
    $node = $this->portNode('n', 'data_extractor', [], [], [
      'engine' => 'property_path',
      'path' => '[unclosed',
    ]);

    $result = $this->validator()->validate([$node], [], [], []);

    $this->assertSingleError($result, WorkflowValidatorInterface::CODE_EXPRESSION_INVALID, 'node.n.config.path');
  }

}
