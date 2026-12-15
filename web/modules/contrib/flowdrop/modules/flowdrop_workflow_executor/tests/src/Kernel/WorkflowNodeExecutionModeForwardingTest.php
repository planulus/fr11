<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_runtime\Exception\ParameterValidationException;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins that a declared `executionMode` survives parameter resolution.
 *
 * This is the integration half of a gap that unit tests structurally could
 * not see. `WorkflowNode::process()` reads `executionMode` to choose
 * between synchronous execution and queue dispatch, and the module's README
 * documents passing `job_async` to get the latter. But ParameterResolver
 * forwards only DECLARED properties, and `executionMode` was never added
 * to `getParameterSchema()` — unlike `__interrupt_id__`, which was declared
 * in the same file, in the plugin's very first commit, for exactly this
 * reason. So the key was stripped on every real invocation, the read always
 * returned the default, and the JobAsync branch was unreachable in
 * production for roughly three months.
 *
 * The existing unit tests could not catch it: they hand a
 * `new ParameterBag(['executionMode' => 'job_async'])` straight to
 * process(), which is a bag the resolver would never have produced. They
 * proved the branch works IF the value arrives; nothing proved it arrives.
 * That is what this test covers, by driving the real resolver service.
 *
 * NOT covered here, and deliberately so: the full async lifecycle — queue
 * dispatch, the parent raising a linked interrupt, the cascade subscriber
 * resuming it on the child pipeline's completion. Only the resume half of
 * that machinery is exercised today (through the synchronous paused path in
 * `WorkflowNode::process()`), and the dispatch half needs its own test.
 *
 * @group flowdrop_workflow_executor
 *
 * @phpstan-import-type ProcessorSchema from \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface
 */
#[Group('flowdrop_workflow_executor')]
class WorkflowNodeExecutionModeForwardingTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   *
   * The resolver is a private service, so it is inlined away at compile time
   * and cannot be pulled from the container. These tests drive the real one
   * on purpose — a hand-rolled instance would not prove that the service the
   * runtime actually uses forwards the parameter.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);

    if ($container->hasDefinition("flowdrop_runtime.parameter_resolver")) {
      $container->getDefinition("flowdrop_runtime.parameter_resolver")->setPublic(TRUE);
    }
  }

  /**
   * Resolves runtime inputs against a schema using the real resolver service.
   *
   * @param ProcessorSchema $schema
   *   The parameter schema to resolve against.
   * @param array<string, mixed> $runtimeInputs
   *   The runtime inputs arriving at the node.
   * @param array<string, array<string, mixed>>|null $entityConfig
   *   The node type's per-parameter gate flags. Defaults to both gates open,
   *   modelling an author who has ticked connectable + configurable on the
   *   node type and so opted the child in to a caller-chosen mode. Pass [] to
   *   model a node type where nobody opted in — see
   *   testWithoutNodeTypeConfigTheModeStaysSynchronous().
   *
   * @return \Drupal\flowdrop\DTO\ParameterBagInterface
   *   The resolved parameter bag.
   */
  protected function resolveWith(array $schema, array $runtimeInputs, ?array $entityConfig = NULL): ParameterBagInterface {
    $entityConfig ??= [
      ReservedName::EXECUTION_MODE => ["connectable" => TRUE, "configurable" => TRUE],
    ];

    return $this->container
      ->get("flowdrop_runtime.parameter_resolver")
      ->resolve($schema, $entityConfig, [], $runtimeInputs);
  }

  /**
   * The declared schema for the reserved execution-mode parameter.
   *
   * Mirrors WorkflowNode::getParameterSchema(); the unit test
   * WorkflowNodeProcessTest::testExecutionModeIsDeclaredSoTheResolverForwardsIt
   * is what binds this shape to the plugin itself.
   *
   * @return ProcessorSchema
   *   The parameter schema to resolve against.
   */
  protected function schema(): array {
    return [
      "type" => "object",
      "properties" => [
        ReservedName::EXECUTION_MODE => [
          "type" => "string",
          "description" => "How to run the sub-workflow",
          "enum" => array_map(
            static fn(WorkflowExecutionMode $mode): string => $mode->value,
            WorkflowExecutionMode::cases(),
          ),
          "default" => WorkflowExecutionMode::Job->value,
          "connectable" => TRUE,
          "configurable" => TRUE,
        ],
      ],
    ];
  }

  /**
   * A declared, granted param is forwarded from runtime inputs.
   *
   * The regression proper: before the declaration existed the resolver
   * stripped the key on every real invocation. The flags carried in the
   * schema array below are inert — CFG-1 reads them from the node type, which
   * resolveWith() supplies with both gates open.
   */
  public function testDeclaredExecutionModeReachesTheProcessor(): void {
    $bag = $this->resolveWith(
      $this->schema(),
      [ReservedName::EXECUTION_MODE => WorkflowExecutionMode::JobAsync->value],
    );

    $this->assertSame(
      WorkflowExecutionMode::JobAsync->value,
      $bag->getString(ReservedName::EXECUTION_MODE, ""),
      'A declared executionMode must survive resolution, or JobAsync is unreachable.',
    );
  }

  /**
   * Without node-type config the sub-workflow still runs synchronously.
   *
   * This is the grandfather guarantee, not a defect. `connectable` and
   * `configurable` are read from the NODE TYPE (ParameterResolver:125-131,
   * "Plugins no longer declare these - entity has full control"), so a
   * `workflow:<id>` node type that carries no entry for the reserved name
   * falls back to CFG-1's fail-closed FALSE. Both gates shut means Priorities
   * 1 and 2 are skipped and resolution falls through to Priority 3, which is
   * ungated — the schema default, WorkflowExecutionMode::Job, "create job and
   * wait for completion".
   *
   * So async is opt-in twice over: an author opens the gate on the node type,
   * and then someone supplies a value. Absent either, the parent waits for
   * the child exactly as it did before this parameter existed. That is why
   * the capability needs no migration to be safe on existing sites — an
   * ungranted node type is not broken, it is simply not opted in.
   *
   * spec-registry: CFG-1, CFG-6
   */
  public function testWithoutNodeTypeConfigTheModeStaysSynchronous(): void {
    $bag = $this->resolveWith(
      $this->schema(),
      [ReservedName::EXECUTION_MODE => WorkflowExecutionMode::JobAsync->value],
      [],
    );

    $this->assertSame(
      WorkflowExecutionMode::Job->value,
      $bag->getString(ReservedName::EXECUTION_MODE, ""),
      'An ungranted node type must fall through to the synchronous default.',
    );
  }

  /**
   * An UNdeclared execution mode is stripped — the bug, pinned.
   *
   * Resolving the same runtime input against a schema that does not declare
   * the property reproduces the old behaviour exactly: the value vanishes and
   * the processor silently sees the synchronous default. This is what makes
   * the test above meaningful rather than tautological.
   */
  public function testUndeclaredExecutionModeIsStripped(): void {
    $bag = $this->resolveWith(
      ["type" => "object", "properties" => []],
      [ReservedName::EXECUTION_MODE => WorkflowExecutionMode::JobAsync->value],
    );

    $this->assertSame(
      WorkflowExecutionMode::Job->value,
      $bag->getString(ReservedName::EXECUTION_MODE, WorkflowExecutionMode::Job->value),
      'An undeclared param must be stripped — this is the behaviour the fix removes.',
    );
  }

  /**
   * The default applies when nothing supplies a mode.
   */
  public function testAbsentExecutionModeResolvesToTheSynchronousDefault(): void {
    $bag = $this->resolveWith($this->schema(), []);

    $this->assertSame(
      WorkflowExecutionMode::Job->value,
      $bag->getString(ReservedName::EXECUTION_MODE, ""),
    );
  }

  /**
   * An unknown mode is rejected during resolution, before the node runs.
   *
   * The constraint is declared as `enum` rather than `oneOf` precisely so
   * this happens: ParameterResolver's validator enforces enum and ignores
   * oneOf. ParameterValidationException extends \RuntimeException, so the
   * rejection takes the node's error edge per spec-registry ERR-1 instead of
   * failing the run outright.
   *
   * spec-registry: ERR-1
   */
  public function testUnknownExecutionModeIsRejectedByTheResolver(): void {
    $this->expectException(ParameterValidationException::class);

    $this->resolveWith($this->schema(), [ReservedName::EXECUTION_MODE => "not_a_mode"]);
  }

  /**
   * Every enum member the processor can act on is accepted.
   */
  public function testEveryDeclaredModeResolves(): void {
    foreach (WorkflowExecutionMode::cases() as $mode) {
      $bag = $this->resolveWith(
        $this->schema(),
        [ReservedName::EXECUTION_MODE => $mode->value],
      );

      $this->assertSame($mode->value, $bag->getString(ReservedName::EXECUTION_MODE, ""));
    }
  }

}
