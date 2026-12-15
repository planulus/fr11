<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Diagnostic;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\DTO\NodeMetadata\NodeMetadataBuilder;
use Drupal\flowdrop\DTO\ValidationError;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\DTO\ValidationWarning;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\Diagnostic\DiagnosticContext;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveEdge;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveExposureEntry;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveNodeConfigKey;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\ReplaceNodeType;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetNodeConfig;
use Drupal\flowdrop_workflow\Diagnostic\Severity;
use Drupal\flowdrop_workflow\Diagnostic\ValidatorDiagnostic;
use Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the ValidatorDiagnostic adapter.
 *
 * Covers the validator-code → finding → remedy → mutation translation.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[CoversClass(ValidatorDiagnostic::class)]
class ValidatorDiagnosticTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The mocked validator.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<WorkflowValidatorInterface>
   */
  private $validator;

  /**
   * The mocked node metadata resolver.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<NodeMetadataResolver>
   */
  private $metadataResolver;

  /**
   * The mocked node-type storage.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<EntityStorageInterface>
   */
  private $nodeTypeStorage;

  /**
   * The mocked plugin manager.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<FlowDropNodeProcessorPluginManager>
   */
  private $pluginManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->validator = $this->prophesize(WorkflowValidatorInterface::class);
    $this->metadataResolver = $this->prophesize(NodeMetadataResolver::class);
    $this->nodeTypeStorage = $this->prophesize(EntityStorageInterface::class);
    $this->pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);

    // Default: no other node types available (overridden per test).
    $this->nodeTypeStorage->loadMultiple()->willReturn([]);
  }

  /**
   * Builds the diagnostic under test.
   */
  private function diagnostic(): ValidatorDiagnostic {
    $etm = $this->prophesize(EntityTypeManagerInterface::class);
    $etm->getStorage('flowdrop_node_type')->willReturn($this->nodeTypeStorage->reveal());
    $diagnostic = new ValidatorDiagnostic(
      $this->validator->reveal(),
      $this->metadataResolver->reveal(),
      $etm->reveal(),
      $this->pluginManager->reveal(),
    );
    $diagnostic->setStringTranslation($this->getStringTranslationStub());
    return $diagnostic;
  }

  /**
   * Wraps nodes/edges in a DiagnosticContext, with the validator stubbed.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges.
   * @param \Drupal\flowdrop\DTO\ValidationResult $result
   *   The result the validator returns for this workflow.
   * @param array<int, array<string, mixed>> $inputPorts
   *   The workflow's input exposure map.
   * @param array<int, array<string, mixed>> $outputPorts
   *   The workflow's output exposure map.
   */
  private function context(array $nodes, array $edges, ValidationResult $result, array $inputPorts = [], array $outputPorts = []): DiagnosticContext {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->getNodes()->willReturn($nodes);
    $workflow->getEdges()->willReturn($edges);
    $workflow->getInputPorts()->willReturn($inputPorts);
    $workflow->getOutputPorts()->willReturn($outputPorts);
    $this->validator->validate($nodes, $edges, $inputPorts, $outputPorts)->willReturn($result);
    return new DiagnosticContext($workflow->reveal());
  }

  /**
   * A node array with a node-type anchor.
   *
   * @param string $id
   *   The node id.
   * @param array<string, mixed> $config
   *   The user config.
   * @param string $typeId
   *   The node-type anchor.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function node(string $id, array $config = [], string $typeId = 'calc'): array {
    return [
      'id' => $id,
      'data' => ['config' => $config, 'metadata' => ['node_type_id' => $typeId]],
    ];
  }

  /**
   * R8 (dangling edge) → a remove-edge finding keyed by the edge's id.
   */
  public function testEdgeMissingProducesRemoveEdge(): void {
    $edges = [['id' => 'e1', 'source' => 'ghost', 'target' => 'a']];
    $result = ValidationResult::failure([
      new ValidationError('edge.0', 'Edge references source node "ghost".', WorkflowValidatorInterface::CODE_EDGE_SOURCE_MISSING),
    ]);
    $context = $this->context([$this->node('a')], $edges, $result);

    $findings = $this->diagnostic()->diagnose($context);
    $this->assertCount(1, $findings);
    $finding = $findings[0];
    $this->assertSame(WorkflowValidatorInterface::CODE_EDGE_SOURCE_MISSING, $finding->code);
    // Stable locator: the edge's id, not its array index.
    $this->assertSame('edge.e1', $finding->locator);
    $this->assertSame(Severity::Error, $finding->severity);
    $this->assertNotNull($finding->remedy('remove_edge'));

    $mutations = $this->diagnostic()->buildMutations($finding, 'remove_edge', [], $context);
    $this->assertCount(1, $mutations);
    $this->assertInstanceOf(RemoveEdge::class, $mutations[0]);
    $this->assertSame('e1', $mutations[0]->edgeId);
  }

  /**
   * An associative/sparse edge list still resolves its locator correctly.
   *
   * WorkflowValidator::validate() re-indexes $edges to a 0-based list before
   * assigning any `edge.{index}` locator (see its own docblock), and
   * DiagnosticContext::edges() re-indexes the same raw stored edges the same
   * way — so `edge.{index}` names a *position*, and both sides agree on what
   * that position is, even though `WorkflowDefinitionInterface::getEdges()`
   * documents its shape as a claim, not a checked guarantee. Before that
   * normalisation, a string-keyed (associative) $edges array made
   * ValidatorDiagnostic::edgeIndex()'s `(int) substr(...)` cast every
   * non-numeric key to 0, collapsing every locator onto the first edge.
   *
   * The second, id-less edge here — keyed 'second', not 1 — is where a
   * collapse would surface: its locator falls back to the index (edgeRef()),
   * so a wrong index reads back the first edge's data instead.
   */
  public function testAssociativeEdgeListResolvesLocatorToTheRightEdge(): void {
    // Deliberately not a list: the stored shape is a documented claim, not a
    // checked guarantee (see FlowDropWorkflow::getEdges()).
    $edges = [
      'first' => ['id' => 'e1', 'source' => 'a', 'target' => 'b'],
      'second' => ['source' => 'ghost', 'target' => 'a'],
    ];
    // Position 1 (0-based) is the id-less second edge — exactly what
    // WorkflowValidator::validate() would emit after normalising $edges.
    $result = ValidationResult::failure([
      new ValidationError('edge.1', 'Edge references source node "ghost".', WorkflowValidatorInterface::CODE_EDGE_SOURCE_MISSING),
    ]);
    // @phpstan-ignore-next-line argument.type — $edges is deliberately associative; that is exactly the shape this test exists to exercise.
    $context = $this->context([$this->node('a'), $this->node('b')], $edges, $result);

    $findings = $this->diagnostic()->diagnose($context);
    $this->assertCount(1, $findings);
    $finding = $findings[0];
    // The id-less edge has no id, so its stable ref falls back to its
    // (re-indexed) position: '1', naming the second edge, not the first.
    $this->assertSame('edge.1', $finding->locator);
    $this->assertSame(['edge_id' => '1'], $finding->context);

    $mutations = $this->diagnostic()->buildMutations($finding, 'remove_edge', [], $context);
    $this->assertCount(1, $mutations);
    $this->assertInstanceOf(RemoveEdge::class, $mutations[0]);
    // Removing by the fallback ref '1' must remove the second edge, not the
    // first ('e1') — proving the locator did not collapse onto edge 0.
    $this->assertSame('1', $mutations[0]->edgeId);
  }

  /**
   * R14 (unrecognised `edgeType`) → an informational finding, no remedy.
   *
   * Doctor awareness for OPEN-17/R14: a stored workflow carrying a bad
   * `data.edgeType` value will now fail its next save, so the doctor must
   * surface it. No remedy is offered yet — R14 joins R4/R5 as
   * informational-only until a fix (e.g. clearing the declaration) is
   * designed.
   */
  public function testEdgeTypeUnknownIsInformationalWithStableLocator(): void {
    $edges = [['id' => 'e1', 'source' => 'a', 'target' => 'b', 'data' => ['edgeType' => 'loopbak']]];
    $result = ValidationResult::failure([
      new ValidationError('edge.0', 'Edge at position 0 declares edgeType "loopbak", which is not a recognised edge type.', WorkflowValidatorInterface::CODE_EDGE_TYPE_UNKNOWN),
    ]);
    $context = $this->context([$this->node('a'), $this->node('b')], $edges, $result);

    $findings = $this->diagnostic()->diagnose($context);
    $this->assertCount(1, $findings);
    $finding = $findings[0];
    $this->assertSame(WorkflowValidatorInterface::CODE_EDGE_TYPE_UNKNOWN, $finding->code);
    // Stable locator: the edge's id, not its array index (stableLocator()).
    $this->assertSame('edge.e1', $finding->locator);
    $this->assertSame(Severity::Error, $finding->severity);
    $this->assertSame([], $finding->remedies);
  }

  /**
   * R7 (edge to a not-exposed port) → an expose-port mutation on the endpoint.
   */
  public function testEdgeExposureProducesExposePort(): void {
    $edges = [[
      'id' => 'e1',
      'source' => 'a',
      'target' => 'b',
      'targetHandle' => 'b-input-threshold',
    ],
    ];
    $result = ValidationResult::failure([
      new ValidationError('edge.0', 'Edge lands on a not-exposed input port.', WorkflowValidatorInterface::CODE_EDGE_TARGET_NOT_EXPOSED),
    ]);
    $context = $this->context([$this->node('a'), $this->node('b')], $edges, $result);

    $finding = $this->diagnostic()->diagnose($context)[0];
    $this->assertSame('edge.e1', $finding->locator);
    $this->assertNotNull($finding->remedy('expose_port'));
    $this->assertNotNull($finding->remedy('remove_edge'));

    $mutations = $this->diagnostic()->buildMutations($finding, 'expose_port', [], $context);
    $this->assertInstanceOf(SetNodeConfig::class, $mutations[0]);
    $this->assertSame('b', $mutations[0]->nodeId);
    $this->assertSame('ports', $mutations[0]->key);
    $this->assertSame(
      ['inputs' => [['id' => 'threshold', 'exposed' => TRUE]], 'outputs' => []],
      $mutations[0]->value,
    );
  }

  /**
   * R6 invalid config → reset-to-default sets the node-type's default value.
   */
  public function testConfigInvalidResetsToDefault(): void {
    $result = ValidationResult::failure([
      new ValidationError('node.a.config.threshold', 'Config "threshold" must be of type "integer".', WorkflowValidatorInterface::CODE_CONFIG_INVALID),
    ]);
    $context = $this->context([$this->node('a', ['threshold' => 'oops'])], [], $result);
    $this->metadataResolver->buildForNodeTypeId('calc')
      ->willReturn(NodeMetadataBuilder::create()->setConfig(['threshold' => 5])->build());

    $finding = $this->diagnostic()->diagnose($context)[0];
    $this->assertSame(WorkflowValidatorInterface::CODE_CONFIG_INVALID, $finding->code);
    $this->assertNotNull($finding->remedy('reset_config'));
    $this->assertNotNull($finding->remedy('remove_node'));

    $mutations = $this->diagnostic()->buildMutations($finding, 'reset_config', [], $context);
    $this->assertInstanceOf(SetNodeConfig::class, $mutations[0]);
    $this->assertSame('threshold', $mutations[0]->key);
    $this->assertSame(5, $mutations[0]->value);
  }

  /**
   * R6 invalid config with no declared default → reset removes the bad key.
   */
  public function testConfigInvalidWithoutDefaultRemovesKey(): void {
    $result = ValidationResult::failure([
      new ValidationError('node.a.config.threshold', 'Config "threshold" must be of type "integer".', WorkflowValidatorInterface::CODE_CONFIG_INVALID),
    ]);
    $context = $this->context([$this->node('a', ['threshold' => 'oops'])], [], $result);
    $this->metadataResolver->buildForNodeTypeId('calc')
      ->willReturn(NodeMetadataBuilder::create()->setConfig([])->build());

    $finding = $this->diagnostic()->diagnose($context)[0];
    $mutations = $this->diagnostic()->buildMutations($finding, 'reset_config', [], $context);
    $this->assertInstanceOf(RemoveNodeConfigKey::class, $mutations[0]);
    $this->assertSame('threshold', $mutations[0]->key);
  }

  /**
   * R1 (missing plugin) offers a guarded replace-node-type remedy.
   *
   * It lists only installed types, and the apply path rejects a type id that
   * was never offered.
   */
  public function testPluginMissingReplaceNodeTypeIsGuarded(): void {
    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->id()->willReturn('other');
    $nodeType->label()->willReturn('Other');
    $nodeType->getExecutorPlugin()->willReturn('flowdrop:other');
    $this->nodeTypeStorage->loadMultiple()->willReturn([$nodeType->reveal()]);
    $this->pluginManager->hasDefinition('flowdrop:other')->willReturn(TRUE);

    $result = ValidationResult::failure([
      new ValidationError('node.a', 'Node a references a missing processor.', WorkflowValidatorInterface::CODE_PLUGIN_MISSING),
    ]);
    $context = $this->context([$this->node('a', [], 'broken')], [], $result);

    $finding = $this->diagnostic()->diagnose($context)[0];
    $replace = $finding->remedy('replace_node_type');
    $this->assertNotNull($replace);
    $this->assertSame(['other' => 'Other'], $replace->params['choices']);

    // A valid choice builds the mutation.
    $ok = $this->diagnostic()->buildMutations($finding, 'replace_node_type', ['node_type_id' => 'other'], $context);
    $this->assertInstanceOf(ReplaceNodeType::class, $ok[0]);
    $this->assertSame('other', $ok[0]->newNodeTypeId);

    // A type id that was never offered is rejected server-side.
    $evil = $this->diagnostic()->buildMutations($finding, 'replace_node_type', ['node_type_id' => 'evil'], $context);
    $this->assertSame([], $evil);
  }

  /**
   * R9 (unknown node type) reuses R1's remedy pair unchanged.
   *
   * Replace node type / Remove node fix an unresolvable node identically
   * whether the type entity vanished (R9) or its plugin did (R1).
   *
   * Covers spec-registry: R9 (doctor remedies: replace node type / remove
   * node).
   */
  public function testNodeTypeUnknownOffersReplaceAndRemove(): void {
    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->id()->willReturn('other');
    $nodeType->label()->willReturn('Other');
    $nodeType->getExecutorPlugin()->willReturn('flowdrop:other');
    $this->nodeTypeStorage->loadMultiple()->willReturn([$nodeType->reveal()]);
    $this->pluginManager->hasDefinition('flowdrop:other')->willReturn(TRUE);

    $result = ValidationResult::failure([
      new ValidationError('node.a', 'Node a references node type vanished, which does not exist.', WorkflowValidatorInterface::CODE_NODE_TYPE_UNKNOWN),
    ]);
    $context = $this->context([$this->node('a', [], 'vanished')], [], $result);

    $finding = $this->diagnostic()->diagnose($context)[0];
    $this->assertSame(WorkflowValidatorInterface::CODE_NODE_TYPE_UNKNOWN, $finding->code);
    $this->assertSame('node.a', $finding->locator);
    $replace = $finding->remedy('replace_node_type');
    $this->assertNotNull($replace);
    $this->assertSame(['other' => 'Other'], $replace->params['choices']);
    $this->assertNotNull($finding->remedy('remove_node'));

    $mutations = $this->diagnostic()->buildMutations($finding, 'replace_node_type', ['node_type_id' => 'other'], $context);
    $this->assertInstanceOf(ReplaceNodeType::class, $mutations[0]);
    $this->assertSame('other', $mutations[0]->newNodeTypeId);
  }

  /**
   * R10 (exposure of a hidden port) offers expose-on-instance and remove.
   *
   * The finding's locator is stable (exposure side + name, never the array
   * index); the expose remedy reuses the R7 expose-port mutation on the
   * targeted node, and the remove remedy deletes only the exposure entry.
   *
   * Covers spec-registry: R10 (doctor remedies: expose the port on the
   * instance / remove the exposure entry).
   */
  public function testExposureHiddenPortOffersExposeAndRemove(): void {
    $inputPorts = [['name' => 'values', 'node_id' => 'b', 'port' => 'threshold']];
    $result = ValidationResult::failure([
      new ValidationError('schema.input.0', 'Workflow input "values" targets the not-exposed input port "threshold" of node "b".', WorkflowValidatorInterface::CODE_EXPOSURE_HIDDEN_PORT),
    ]);
    $context = $this->context([$this->node('a'), $this->node('b')], [], $result, $inputPorts);

    $finding = $this->diagnostic()->diagnose($context)[0];
    $this->assertSame(WorkflowValidatorInterface::CODE_EXPOSURE_HIDDEN_PORT, $finding->code);
    $this->assertSame('exposure.input.values', $finding->locator);
    $this->assertNotNull($finding->remedy('expose_port'));
    $this->assertNotNull($finding->remedy('remove_exposure'));

    $expose = $this->diagnostic()->buildMutations($finding, 'expose_port', [], $context);
    $this->assertCount(1, $expose);
    $this->assertInstanceOf(SetNodeConfig::class, $expose[0]);
    $this->assertSame('b', $expose[0]->nodeId);
    $this->assertSame('ports', $expose[0]->key);
    $this->assertSame(
      ['inputs' => [['id' => 'threshold', 'exposed' => TRUE]], 'outputs' => []],
      $expose[0]->value,
    );

    $remove = $this->diagnostic()->buildMutations($finding, 'remove_exposure', [], $context);
    $this->assertCount(1, $remove);
    $this->assertInstanceOf(RemoveExposureEntry::class, $remove[0]);
    $this->assertSame('input', $remove[0]->side);
    $this->assertSame('values', $remove[0]->name);
  }

  /**
   * An unknown-config-key warning becomes a removable warning finding.
   */
  public function testUnknownConfigKeyWarning(): void {
    $result = ValidationResult::success([
      new ValidationWarning('node.a.config.legacy', 'Config key "legacy" is not declared.'),
    ]);
    $context = $this->context([$this->node('a', ['legacy' => 1])], [], $result);

    $findings = $this->diagnostic()->diagnose($context);
    $this->assertCount(1, $findings);
    $this->assertSame(Severity::Warning, $findings[0]->severity);

    $mutations = $this->diagnostic()->buildMutations($findings[0], 'remove_config_key', [], $context);
    $this->assertInstanceOf(RemoveNodeConfigKey::class, $mutations[0]);
    $this->assertSame('legacy', $mutations[0]->key);
  }

}
