<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Diagnostic;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop_workflow\Diagnostic\DiagnosticContext;
use Drupal\flowdrop_workflow\Diagnostic\LoopDiagnostic;
use Drupal\flowdrop_workflow\Diagnostic\Severity;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the loop-topology diagnostic.
 *
 * The first two topologies here are the ones the engine deliberately tolerates
 * by degrading rather than refusing to run (SG-16, SG-18). The third is the one
 * it now fails on: a data port inside a loop whose every in-loop source sits
 * behind a gateway, which the per-iteration staleness barrier can no longer
 * fill from a previous round. All three are invisible on the canvas, so the
 * doctor is the only place an author can learn about them before a run —
 * job generation logs the first two at debug level and nowhere else.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[CoversClass(LoopDiagnostic::class)]
class LoopDiagnosticTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The diagnostic under test.
   */
  private LoopDiagnostic $diagnostic;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->diagnostic = new LoopDiagnostic();
    $this->diagnostic->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * An ordinary loop is not a finding.
   */
  public function testWellFormedLoopIsSilent(): void {
    $findings = $this->diagnostic->diagnose($this->context([
      $this->edge('e1', 'head', 'body'),
      $this->edge('e2', 'body', 'tail'),
      $this->edge('e3', 'tail', 'head', 'loop_back'),
    ]));

    $this->assertSame([], $findings,
      'A loop whose tail can reach its head is exactly what the language describes.');
  }

  /**
   * A workflow with no loopback edges is not inspected at all.
   */
  public function testLoopFreeWorkflowIsSilent(): void {
    $this->assertSame([], $this->diagnostic->diagnose($this->context([
      $this->edge('e1', 'a', 'b'),
      $this->edge('e2', 'b', 'c'),
    ])));
  }

  /**
   * A loopback edge whose tail cannot reach its head is reported on the EDGE.
   *
   * The body degenerates to the head alone, so nothing lies between the two to
   * re-run and the edge can never carry execution around. It is drawn exactly
   * like a working loopback edge, which is why it needs saying out loud.
   */
  public function testLoopbackEdgeThatClosesNoCycleIsReported(): void {
    // 'stray' is upstream of nothing: head does not reach it, so the loopback
    // edge from it into head closes no cycle.
    $findings = $this->diagnostic->diagnose($this->context([
      $this->edge('e1', 'head', 'body'),
      $this->edge('e2', 'stray', 'head', 'loop_back'),
    ]));

    $this->assertCount(1, $findings);
    $this->assertSame(LoopDiagnostic::CODE_NO_CYCLE, $findings[0]->code);
    $this->assertSame(Severity::Warning, $findings[0]->severity);
    $this->assertSame('edge.e2', $findings[0]->locator,
      'The finding must point at the edge the author drew, not at the node it lands on.');
  }

  /**
   * Two loops that overlap without nesting are reported as merged.
   *
   * SG-18 merges them into one coarser loop with a single round counter rather
   * than failing a workflow that runs today. Sound, but the author's two
   * iteration budgets have silently become one.
   */
  public function testTangledLoopsAreReported(): void {
    // Chain a -> b -> c -> d, with loopbacks c->a and d->b: the bodies overlap
    // ({a,b,c} and {b,c,d}) and neither contains the other.
    $findings = $this->diagnostic->diagnose($this->context([
      $this->edge('e1', 'a', 'b'),
      $this->edge('e2', 'b', 'c'),
      $this->edge('e3', 'c', 'd'),
      $this->edge('e4', 'c', 'a', 'loop_back'),
      $this->edge('e5', 'd', 'b', 'loop_back'),
    ]));

    $this->assertCount(1, $findings);
    $this->assertSame(LoopDiagnostic::CODE_TANGLED, $findings[0]->code);
    $this->assertSame(Severity::Warning, $findings[0]->severity);
    $this->assertStringStartsWith('node.', $findings[0]->locator);
  }

  /**
   * Nested loops are legal and must not be reported as tangled.
   */
  public function testNestedLoopsAreNotReported(): void {
    $findings = $this->diagnostic->diagnose($this->context([
      $this->edge('e1', 'outer_head', 'inner_head'),
      $this->edge('e2', 'inner_head', 'inner_tail'),
      $this->edge('e3', 'inner_tail', 'outer_tail'),
      $this->edge('e4', 'inner_tail', 'inner_head', 'loop_back'),
      $this->edge('e5', 'outer_tail', 'outer_head', 'loop_back'),
    ]));

    $this->assertSame([], $findings,
      'Containment is nesting: two loops, two round counters, no degradation.');
  }

  /**
   * Findings carry no remedies, so nothing is rebuildable.
   */
  public function testThereAreNoRemedies(): void {
    $findings = $this->diagnostic->diagnose($this->context([
      $this->edge('e1', 'head', 'body'),
      $this->edge('e2', 'stray', 'head', 'loop_back'),
    ]));

    $this->assertSame([], $findings[0]->remedies,
      'Untangling a loop is an intent decision, not a mechanical one.');
    $this->assertSame([], $this->diagnostic->buildMutations(
      $findings[0], 'anything', [], $this->context([])
    ));
  }

  /**
   * A gated port on a consumer that another input still starts is reported.
   *
   * The shape the per-iteration staleness barrier fails: on a round where the
   * gateway routes the other way nothing produces a value for the port, yet
   * `writer` still completes and starts the consumer. Nothing on the canvas
   * says so, which is why the doctor has to.
   *
   * Covers spec-registry: SG-18 (the port-behind-gateway case).
   */
  public function testPortFedOnlyFromBehindOneGatewayIsReported(): void {
    $findings = $this->diagnostic->diagnose($this->context(
      $this->assemblerLoop(),
      [$this->gateway('needs_sources', ['yes', 'no'])],
    ));

    $this->assertCount(1, $findings, 'The draft port has an ungated source and must stay silent.');
    $this->assertSame(LoopDiagnostic::CODE_PORT_BEHIND_GATEWAY, $findings[0]->code);
    $this->assertSame(Severity::Warning, $findings[0]->severity);
    $this->assertSame('node.assembler.port.citations', $findings[0]->locator,
      'The locator must carry the port, or two unfillable ports on one node collapse into one finding.');
    $this->assertStringContainsString("Port 'citations'", $findings[0]->summary);
    $this->assertStringContainsString("gateway 'needs_sources'", $findings[0]->summary);
    $this->assertSame(['fact_check'], $findings[0]->context['sources']);
    $this->assertSame(['needs_sources'], $findings[0]->context['gateways']);
    $this->assertSame(['writer'], $findings[0]->context['starters']);
    $this->assertStringContainsString('still gets started that round by its other input from writer', $findings[0]->summary);
    $this->assertSame([], $findings[0]->remedies,
      'Whether the port wants a fallback or wants its consumer skipped is intent, not mechanism.');
  }

  /**
   * A consumer with nothing but the gated port is skipped, not failed.
   *
   * The reported shape of #3592479: a save step that only ever reads what the
   * approval branch produced. On a round the gateway routes away nothing
   * completes with an edge to it, so it gets no job for that round and the
   * re-entry sweep retires it (SG-21). There is no failure to warn about.
   *
   * Covers spec-registry: SG-18 (a consumer nothing else starts is skipped).
   */
  public function testConsumerWithOnlyTheGatedPortIsNotReported(): void {
    $findings = $this->diagnostic->diagnose($this->context([
      $this->edge('e1', 'planner', 'needs_sources'),
      $this->edge('e2', 'needs_sources', 'fact_check', 'input', 'yes'),
      $this->edge('e3', 'fact_check', 'saver', 'values'),
      $this->edge('e4', 'saver', 'planner', 'loop_back'),
    ], [$this->gateway('needs_sources', ['yes', 'no'])]));

    $this->assertSame([], $findings);
  }

  /**
   * A second port behind the same branch is skipped together with the first.
   *
   * Both inputs vanish on the same round, so nothing starts the consumer.
   *
   * Covers spec-registry: SG-18 (the starter must not share the gated branch).
   */
  public function testSecondPortBehindTheSameBranchIsNotReported(): void {
    $findings = $this->diagnostic->diagnose($this->context([
      $this->edge('e1', 'planner', 'needs_sources'),
      $this->edge('e2', 'needs_sources', 'fact_check', 'input', 'yes'),
      $this->edge('e3', 'fact_check', 'drafter'),
      $this->edge('e4', 'drafter', 'assembler', 'draft'),
      $this->edge('e5', 'fact_check', 'assembler', 'citations'),
      $this->edge('e6', 'assembler', 'planner', 'loop_back'),
    ], [$this->gateway('needs_sources', ['yes', 'no'])]));

    $this->assertSame([], $findings);
  }

  /**
   * A second port behind the gateway's OTHER branch starts the consumer.
   *
   * It runs exactly when the gated source does not, so the consumer is started
   * with the gated port empty.
   *
   * Covers spec-registry: SG-18 (the other branch's source is a starter).
   */
  public function testSecondPortBehindTheOtherBranchIsReported(): void {
    $findings = $this->diagnostic->diagnose($this->context([
      $this->edge('e1', 'planner', 'needs_sources'),
      $this->edge('e2', 'needs_sources', 'fact_check', 'input', 'yes'),
      $this->edge('e3', 'needs_sources', 'skipper', 'input', 'no'),
      $this->edge('e4', 'skipper', 'assembler', 'draft'),
      $this->edge('e5', 'fact_check', 'assembler', 'citations'),
      $this->edge('e6', 'assembler', 'planner', 'loop_back'),
    ], [$this->gateway('needs_sources', ['yes', 'no'])]));

    // Each port is the other's starter: one branch runs, the other port is
    // left empty, whichever way the gateway goes.
    $starters = [];
    foreach ($findings as $finding) {
      $starters[$finding->locator] = $finding->context['starters'];
    }
    ksort($starters);
    $this->assertSame([
      'node.assembler.port.citations' => ['skipper'],
      'node.assembler.port.draft' => ['fact_check'],
    ], $starters);
  }

  /**
   * A second in-loop source on the same port keeps it fillable.
   *
   * Sources on one port are an OR, so one that can always be dispatched is
   * enough — which is exactly the remedy the finding names.
   *
   * Covers spec-registry: SG-18 (one reachable source rescues the port).
   */
  public function testSecondUngatedSourceOnThePortIsNotReported(): void {
    $findings = $this->diagnostic->diagnose($this->context(
      [...$this->assemblerLoop(), $this->edge('e7', 'writer', 'assembler', 'citations')],
      [$this->gateway('needs_sources', ['yes', 'no'])],
    ));

    $this->assertSame([], $findings);
  }

  /**
   * An out-of-loop source on the same port keeps it fillable.
   *
   * The barrier never gates a source that shares no loop with its consumer —
   * it has no later round to be behind — so its value keeps satisfying the port
   * on every round, and there is no failure to warn about.
   *
   * Covers spec-registry: SG-18 (an out-of-loop source is never gated).
   */
  public function testAnOutOfLoopSourceOnThePortIsNotReported(): void {
    $findings = $this->diagnostic->diagnose($this->context(
      [...$this->assemblerLoop(), $this->edge('e7', 'corpus', 'assembler', 'citations')],
      [$this->gateway('needs_sources', ['yes', 'no'])],
    ));

    $this->assertSame([], $findings);
  }

  /**
   * A trigger-driven consumer's data ports are out of scope.
   *
   * They are never evaluated at readiness at all (DATA-4), so the barrier
   * cannot fire for them and a finding would name a failure that never comes.
   *
   * Covers spec-registry: SG-18 (trigger-driven consumers are out of scope).
   */
  public function testTriggerDrivenConsumerIsNotReported(): void {
    $findings = $this->diagnostic->diagnose($this->context(
      [...$this->assemblerLoop(), $this->edge('e7', 'writer', 'assembler', 'trigger')],
      [$this->gateway('needs_sources', ['yes', 'no'])],
    ));

    $this->assertSame([], $findings);
  }

  /**
   * A gateway outside the loop decides once, so it is not reported.
   *
   * Its branch is taken before the loop is entered and cannot change from one
   * round to the next, so no round loses the source.
   *
   * Covers spec-registry: SG-18 (the gateway must be inside the loop).
   */
  public function testGatewayOutsideTheLoopIsNotReported(): void {
    $findings = $this->diagnostic->diagnose($this->context([
      // The gateway sits ahead of the loop head, so everything in the body is
      // downstream of one of its branches — but only once, for the whole run.
      $this->edge('e1', 'gate', 'planner', 'input', 'yes'),
      $this->edge('e2', 'planner', 'writer'),
      $this->edge('e3', 'writer', 'assembler', 'draft'),
      $this->edge('e4', 'planner', 'fact_check'),
      $this->edge('e5', 'fact_check', 'assembler', 'citations'),
      $this->edge('e6', 'assembler', 'planner', 'loop_back'),
    ], [$this->gateway('gate', ['yes', 'no'])]));

    $this->assertSame([], $findings);
  }

  /**
   * A named source port that is not a configured branch carries a value.
   *
   * Dual-mode nodes have both, and the configured `branches` are the authority
   * — the same rule the engine's branch gating applies.
   *
   * Covers spec-registry: SG-18 (configured branches are the authority).
   */
  public function testValuePortOnGatewayIsNotBranchGated(): void {
    $findings = $this->diagnostic->diagnose($this->context(
      // 'needs_sources' emits 'fact_check' from a port that is not one of its
      // branches, so nothing downstream of it is gated by the decision.
      [...$this->assemblerLoop('confirmed')],
      [$this->gateway('needs_sources', ['yes', 'no'])],
    ));

    $this->assertSame([], $findings);
  }

  /**
   * The loop this file's port cases are drawn on.
   *
   * A hand-rolled Merge inside a loop: `assembler` joins `draft` from `writer`
   * with `citations` from `fact_check`, and only `fact_check` sits behind the
   * gateway.
   *
   * @param string $branch
   *   The gateway source port the fact_check edge leaves from.
   *
   * @return array<int, array<string, mixed>>
   *   The workflow edges.
   */
  private function assemblerLoop(string $branch = 'yes'): array {
    return [
      $this->edge('e1', 'planner', 'writer'),
      $this->edge('e2', 'writer', 'assembler', 'draft'),
      $this->edge('e3', 'planner', 'needs_sources'),
      $this->edge('e4', 'needs_sources', 'fact_check', 'input', $branch),
      $this->edge('e5', 'fact_check', 'assembler', 'citations'),
      $this->edge('e6', 'assembler', 'planner', 'loop_back'),
    ];
  }

  /**
   * A diagnostic context over the given edges.
   *
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges, in the raw stored shape.
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes, in the raw stored shape.
   *
   * @return \Drupal\flowdrop_workflow\Diagnostic\DiagnosticContext
   *   The context.
   */
  private function context(array $edges, array $nodes = []): DiagnosticContext {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->getNodes()->willReturn($nodes);
    $workflow->getEdges()->willReturn($edges);
    return new DiagnosticContext($workflow->reveal());
  }

  /**
   * One stored gateway node, with its branches configured.
   *
   * @param string $id
   *   The node id.
   * @param array<int, string> $branches
   *   The configured branch names, which are the node's branch output ports.
   *
   * @return array<string, mixed>
   *   The node in the raw stored shape.
   */
  private function gateway(string $id, array $branches): array {
    return [
      'id' => $id,
      'data' => [
        'config' => [
          'branches' => array_map(
            static fn(string $name): array => ['name' => $name, 'value' => $name],
            $branches,
          ),
        ],
      ],
    ];
  }

  /**
   * One stored edge.
   *
   * @param string $id
   *   The edge id.
   * @param string $source
   *   The source node id.
   * @param string $target
   *   The target node id.
   * @param string $port
   *   The target port, 'loop_back' for a loopback edge.
   * @param string $sourcePort
   *   The source port, a branch name for an edge leaving a gateway branch.
   *
   * @return array<string, mixed>
   *   The edge in the raw stored shape.
   */
  private function edge(string $id, string $source, string $target, string $port = 'input', string $sourcePort = 'output'): array {
    return [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => $source . '-output-' . $sourcePort,
      'target' => $target,
      'targetHandle' => $target . '-input-' . $port,
    ];
  }

}
