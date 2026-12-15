<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\DTO\ParameterProvenanceInterface;
use Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface;
use Drupal\flowdrop_runtime\Service\ParameterResolver;
use Drupal\flowdrop_runtime\Service\Secret\SecretReferenceResolver;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\DTO\WorkflowExecutionResult;
use Drupal\flowdrop_workflow_executor\Plugin\FlowDropNodeProcessor\WorkflowNode;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;

/**
 * Pins the provenance gate on WorkflowNode's named-input forwarding loop.
 *
 * WorkflowNode translates the parent's named parameters into the
 * sub-workflow's node-keyed initialData, but only for parameters the parent
 * actually SUPPLIED — every declared parameter is present on a resolved
 * ParameterBag whether anything fed it or not (CFG-14), so key existence
 * alone cannot tell a manufactured default from a wired/configured value. A
 * forwarded default lands in the sub-workflow's Priority-1 slot and
 * outranks the inner node's own config — the silent shadowing that shipped
 * issue #3592438. These tests pin the forwarding rule directly (a plain
 * bag stamped with each SOURCE_* constant) and, in the final test, prove
 * the composite (WorkflowNode + inner resolve) is behaviourally equivalent
 * to an outer resolve feeding a plain node directly, across the whole
 * cascade.
 *
 * spec-registry: MAN-22
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[CoversClass(WorkflowNode::class)]
class WorkflowNodeInputForwardingTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The execution service double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface>
   */
  private ObjectProphecy $executionService;

  /**
   * The schema resolver double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface>
   */
  private ObjectProphecy $schemaResolver;

  /**
   * The interrupt message bus double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface>
   */
  private ObjectProphecy $messageBus;

  /**
   * The interrupt manager double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_interrupt\Service\InterruptManagerInterface>
   */
  private ObjectProphecy $interruptManager;

  /**
   * The workflow-storage double the entity type manager hands out.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private ObjectProphecy $workflowStorage;

  /**
   * The pipeline-storage double the entity type manager hands out.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private ObjectProphecy $pipelineStorage;

  /**
   * The entity type manager double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityTypeManagerInterface>
   */
  private ObjectProphecy $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->executionService = $this->prophesize(WorkflowExecutionServiceInterface::class);
    $this->schemaResolver = $this->prophesize(WorkflowSchemaResolverInterface::class);
    $this->messageBus = $this->prophesize(InterruptMessageBusInterface::class);
    $this->interruptManager = $this->prophesize(InterruptManagerInterface::class);
    $this->interruptManager->getPendingInterruptsForPipeline(Argument::any())->willReturn([]);

    $this->workflowStorage = $this->prophesize(EntityStorageInterface::class);
    $this->workflowStorage->load(Argument::any())->willReturn(NULL);
    $this->pipelineStorage = $this->prophesize(EntityStorageInterface::class);
    $this->pipelineStorage->load(Argument::any())->willReturn(NULL);

    $this->entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $this->entityTypeManager->getStorage('flowdrop_workflow')
      ->willReturn($this->workflowStorage->reveal());
    $this->entityTypeManager->getStorage('flowdrop_pipeline')
      ->willReturn($this->pipelineStorage->reveal());
  }

  /**
   * Builds the node under test.
   *
   * @param array<string, mixed> $definition
   *   The derivative plugin definition.
   */
  private function makeNode(array $definition = ['workflow_id' => 'sub_flow']): WorkflowNode {
    return new WorkflowNode(
      [],
      'flowdrop_workflow:sub_flow',
      $definition,
      $this->entityTypeManager->reveal(),
      $this->executionService->reveal(),
      $this->schemaResolver->reveal(),
      $this->interruptManager->reveal(),
      $this->messageBus->reveal(),
    );
  }

  /**
   * Registers a target sub-workflow on the workflow storage double.
   *
   * @param array<int, mixed> $inputPorts
   *   The workflow's declared input ports.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_workflow\WorkflowDefinitionInterface>
   *   The workflow double.
   */
  private function registerWorkflow(array $inputPorts = []): ObjectProphecy {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->id()->willReturn('sub_flow');
    $workflow->getInputPorts()->willReturn($inputPorts);
    $workflow->getParameterSchema()->willReturn(NULL);
    $workflow->getOutputSchema()->willReturn(NULL);
    $this->workflowStorage->load('sub_flow')->willReturn($workflow->reveal());
    return $workflow;
  }

  /**
   * Stubs the execution + output-mapping calls a synchronous run makes.
   */
  private function stubSuccessfulRun(): void {
    $this->executionService->execute(Argument::cetera())
      ->willReturn(WorkflowExecutionResult::success('sess_1'));
    $this->schemaResolver->extractOutputs(Argument::cetera())->willReturn([]);
  }

  /**
   * Builds a real ParameterResolver, exactly as the provenance test does.
   *
   * @param \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>|null $logger
   *   An optional logger double to reuse; a fresh one is prophesized when
   *   omitted.
   */
  private function realResolver(?ObjectProphecy $logger = NULL): ParameterResolver {
    $logger ??= $this->prophesize(LoggerInterface::class);
    $secretResolver = new SecretReferenceResolver(
      $this->prophesize(ConfigFactoryInterface::class)->reveal(),
      new ResolvedSecretRegistry(),
      NULL,
    );
    return new ParameterResolver($logger->reveal(), $secretResolver);
  }

  /**
   * An unconnected, exposed input at its manufactured default forwards no key.
   *
   * The #3592438 repro: the schema default landed in a bag with no wire and
   * no config behind it, and the old key-existence check forwarded it
   * anyway.
   */
  public function testUnconnectedExposedInputForwardsNoKey(): void {
    $this->registerWorkflow([
      ['name' => 'system_prompt', 'node_id' => 'reason.1', 'port' => 'systemPrompt'],
    ]);
    $this->schemaResolver->resolveInputs(Argument::type(WorkflowDefinitionInterface::class), [])
      ->willReturn([])
      ->shouldBeCalled();
    $this->stubSuccessfulRun();

    $bag = new ParameterBag(
      ['system_prompt' => NULL],
      [],
      ['system_prompt' => ParameterProvenanceInterface::SOURCE_DEFAULT],
    );

    $this->makeNode()->process($bag);
  }

  /**
   * A NULL value wired in from the runtime still forwards (CFG-7).
   */
  public function testWireDeliveredNullForwards(): void {
    $this->registerWorkflow([
      ['name' => 'system_prompt', 'node_id' => 'reason.1', 'port' => 'systemPrompt'],
    ]);
    $this->schemaResolver->resolveInputs(Argument::type(WorkflowDefinitionInterface::class), ['system_prompt' => NULL])
      ->willReturn([])
      ->shouldBeCalled();
    $this->stubSuccessfulRun();

    $bag = new ParameterBag(
      ['system_prompt' => NULL],
      [],
      ['system_prompt' => ParameterProvenanceInterface::SOURCE_RUNTIME],
    );

    $this->makeNode()->process($bag);
  }

  /**
   * A value the outer author configured forwards.
   */
  public function testOuterConfigValueForwards(): void {
    $this->registerWorkflow([
      ['name' => 'system_prompt', 'node_id' => 'reason.1', 'port' => 'systemPrompt'],
    ]);
    $this->schemaResolver->resolveInputs(
      Argument::type(WorkflowDefinitionInterface::class),
      ['system_prompt' => 'from outer config'],
    )->willReturn([])->shouldBeCalled();
    $this->stubSuccessfulRun();

    $bag = new ParameterBag(
      ['system_prompt' => 'from outer config'],
      [],
      ['system_prompt' => ParameterProvenanceInterface::SOURCE_CONFIG],
    );

    $this->makeNode()->process($bag);
  }

  /**
   * A manifest default is not forwarded even when its value is non-NULL.
   *
   * NULL-ness is deliberately not the test — a non-empty manufactured
   * default must be withheld exactly like a NULL one.
   */
  public function testManifestDefaultIsNotForwardedEvenWhenNonNull(): void {
    $this->registerWorkflow([
      ['name' => 'system_prompt', 'node_id' => 'reason.1', 'port' => 'systemPrompt'],
    ]);
    $this->schemaResolver->resolveInputs(Argument::type(WorkflowDefinitionInterface::class), [])
      ->willReturn([])
      ->shouldBeCalled();
    $this->stubSuccessfulRun();

    $bag = new ParameterBag(
      ['system_prompt' => 'snapshot default text'],
      [],
      ['system_prompt' => ParameterProvenanceInterface::SOURCE_DEFAULT],
    );

    $this->makeNode()->process($bag);
  }

  /**
   * A bag with no provenance falls back to legacy key-existence forwarding.
   *
   * A hand-built bag (no third constructor argument) cannot answer
   * sourceOf(), so the loop falls back to has() — the pre-fix behaviour,
   * preserved for callers that never went through ParameterResolver.
   */
  public function testBagWithoutProvenanceFallsBackToKeyExistence(): void {
    $this->registerWorkflow([
      ['name' => 'system_prompt', 'node_id' => 'reason.1', 'port' => 'systemPrompt'],
    ]);
    $this->schemaResolver->resolveInputs(Argument::type(WorkflowDefinitionInterface::class), ['system_prompt' => NULL])
      ->willReturn([])
      ->shouldBeCalled();
    $this->stubSuccessfulRun();

    $bag = new ParameterBag(['system_prompt' => NULL]);

    $this->makeNode()->process($bag);
  }

  /**
   * The composite matches an equivalent plain node.
   *
   * Drives a real ParameterResolver on both sides of the boundary: an outer
   * resolve produces the bag WorkflowNode forwards from, a second (inner)
   * resolve stands in for the sub-workflow's own node consuming the
   * forwarded value, and a third, single resolve stands in for the
   * equivalent PLAIN node — the same inner author config, but wired
   * directly rather than composed through a sub-workflow boundary. For
   * every scenario the composite and plain-node results must agree.
   *
   * spec-registry: MAN-22
   * spec-registry: CFG-19
   */
  public function testCompositeMatchesEquivalentPlainNode(): void {
    $outerSchema = [
      'type' => 'object',
      'properties' => ['system_prompt' => ['type' => 'string']],
    ];
    $outerEntityConfig = [
      'system_prompt' => ['connectable' => TRUE, 'configurable' => TRUE],
    ];

    $innerSchema = [
      'type' => 'object',
      'properties' => ['systemPrompt' => ['type' => 'string', 'default' => 'schema fallback']],
    ];
    $innerEntityConfig = [
      'systemPrompt' => ['connectable' => TRUE, 'configurable' => TRUE],
    ];
    $plainEntityConfig = [
      'systemPrompt' => ['connectable' => TRUE, 'configurable' => TRUE, 'default' => 'BANANA'],
    ];

    /** @var array<string, array{outerWorkflowValues: array<string, mixed>, outerRuntimeInputs: array<string, mixed>, plainRuntimeInputs: array<string, mixed>, expected: mixed}> $scenarios */
    $scenarios = [
      'wired' => [
        'outerWorkflowValues' => [],
        'outerRuntimeInputs' => ['system_prompt' => 'override'],
        'plainRuntimeInputs' => ['systemPrompt' => 'override'],
        'expected' => 'override',
      ],
      'wired explicit null' => [
        'outerWorkflowValues' => [],
        'outerRuntimeInputs' => ['system_prompt' => NULL],
        'plainRuntimeInputs' => ['systemPrompt' => NULL],
        'expected' => NULL,
      ],
      'outer-configured' => [
        'outerWorkflowValues' => ['system_prompt' => 'outer says'],
        'outerRuntimeInputs' => [],
        'plainRuntimeInputs' => ['systemPrompt' => 'outer says'],
        'expected' => 'outer says',
      ],
      'caller empty string' => [
        'outerWorkflowValues' => [],
        'outerRuntimeInputs' => ['system_prompt' => ''],
        'plainRuntimeInputs' => ['systemPrompt' => ''],
        'expected' => '',
      ],
      'unsupplied' => [
        'outerWorkflowValues' => [],
        'outerRuntimeInputs' => [],
        'plainRuntimeInputs' => [],
        'expected' => 'BANANA',
      ],
    ];

    foreach ($scenarios as $label => $scenario) {
      $outerResolver = $this->realResolver();
      $outerBag = $outerResolver->resolve(
        $outerSchema,
        $outerEntityConfig,
        $scenario['outerWorkflowValues'],
        $scenario['outerRuntimeInputs'],
      );

      // COMPOSITE PATH: feed the outer bag into WorkflowNode, capture what
      // it forwards, then run the inner resolve with the captured value
      // re-keyed under the inner port name.
      $this->workflowStorage = $this->prophesize(EntityStorageInterface::class);
      $this->workflowStorage->load(Argument::any())->willReturn(NULL);
      $this->pipelineStorage = $this->prophesize(EntityStorageInterface::class);
      $this->pipelineStorage->load(Argument::any())->willReturn(NULL);
      $this->entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
      $this->entityTypeManager->getStorage('flowdrop_workflow')->willReturn($this->workflowStorage->reveal());
      $this->entityTypeManager->getStorage('flowdrop_pipeline')->willReturn($this->pipelineStorage->reveal());
      $this->executionService = $this->prophesize(WorkflowExecutionServiceInterface::class);
      $this->schemaResolver = $this->prophesize(WorkflowSchemaResolverInterface::class);
      $this->messageBus = $this->prophesize(InterruptMessageBusInterface::class);
      $this->interruptManager = $this->prophesize(InterruptManagerInterface::class);
      $this->interruptManager->getPendingInterruptsForPipeline(Argument::any())->willReturn([]);

      $this->registerWorkflow([
        ['name' => 'system_prompt', 'node_id' => 'reason.1', 'port' => 'systemPrompt'],
      ]);

      $captured = NULL;
      $this->schemaResolver->resolveInputs(Argument::type(WorkflowDefinitionInterface::class), Argument::type('array'))
        ->will(function (array $args) use (&$captured): array {
          $captured = $args[1];
          return [];
        });
      $this->stubSuccessfulRun();

      $this->makeNode()->process($outerBag);

      $this->assertIsArray($captured, "[$label] resolveInputs must have been called with an array.");
      $innerRuntimeInputs = array_key_exists('system_prompt', $captured)
        ? ['systemPrompt' => $captured['system_prompt']]
        : [];

      $innerResolver = $this->realResolver();
      $innerBag = $innerResolver->resolve(
        $innerSchema,
        $innerEntityConfig,
        ['systemPrompt' => 'BANANA'],
        $innerRuntimeInputs,
      );
      $compositeResult = $innerBag->get('systemPrompt');

      // PLAIN-NODE PATH: one resolve, entity default plays the inner
      // author's config tier.
      $plainResolver = $this->realResolver();
      $plainBag = $plainResolver->resolve(
        $innerSchema,
        $plainEntityConfig,
        [],
        $scenario['plainRuntimeInputs'],
      );
      $plainResult = $plainBag->get('systemPrompt');

      $this->assertSame(
        $scenario['expected'],
        $plainResult,
        "[$label] sanity: plain-node result did not match the expected value.",
      );
      $this->assertSame(
        $plainResult,
        $compositeResult,
        "[$label] composite (WorkflowNode + inner resolve) diverged from the equivalent plain node.",
      );
    }
  }

}
